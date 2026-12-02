<?php

namespace App\Services;

use App\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class ContactIdentityMergeService
{
    private const PIVOT_REFERENCE_COLUMNS = [
        ['user_contact_access', 'contact_id', 'user_id'],
        ['crm_lead_users', 'contact_id', 'user_id'],
    ];

    private const CONTACT_MORPH_TYPES = [
        Contact::class,
        \Modules\Crm\Entities\CrmContact::class,
        'contact',
    ];

    private array $primaryKeyCache = [];

    public function __construct(
        private ContactIdentityAuditService $auditService,
        private ContactIdentityService $identityService
    ) {
    }

    public function preview(?int $businessId = null): array
    {
        return $this->auditService->audit($businessId);
    }

    /**
     * Apply every currently reportable duplicate group, one transaction per identity.
     */
    public function apply(?int $businessId, string $backupReference, bool $allBusinessesConfirmed = false): array
    {
        $backupReference = trim($backupReference);
        if ($backupReference === '') {
            throw new RuntimeException('Referensi backup wajib disimpan bersama audit merge.');
        }
        if ($businessId === null && ! $allBusinessesConfirmed) {
            throw new RuntimeException('Pilih --business-id atau konfirmasi seluruh bisnis dengan --all-businesses.');
        }
        if ($businessId !== null && $allBusinessesConfirmed) {
            throw new RuntimeException('--business-id dan --all-businesses tidak dapat digunakan bersamaan.');
        }

        $report = $this->auditService->audit($businessId);
        $this->assertSchemaIsSafe($report);
        $applied = [];
        $failed = [];

        foreach ($report['groups'] as $group) {
            try {
                $applied[] = $this->mergeGroup($group, $backupReference);
            } catch (Throwable $exception) {
                $failed[] = [
                    'business_id' => $group['business_id'],
                    'canonical_id' => $group['canonical_id'],
                    'duplicate_ids' => $group['duplicate_ids'],
                    'error' => $exception->getMessage(),
                ];
            }
        }

        $verification = $this->verify($businessId);

        return [
            'mode' => 'APPLY',
            'business_id_filter' => $businessId,
            'applied_groups' => array_values(array_filter($applied, fn (array $item) => $item['status'] === 'applied')),
            'skipped_groups' => array_values(array_filter($applied, fn (array $item) => $item['status'] !== 'applied')),
            'failed_groups' => $failed,
            'verification' => $verification,
            'success' => $failed === [] && $verification['success'],
        ];
    }

    /**
     * Reverse one applied identity merge without overwriting data changed afterward.
     */
    public function rollback(int $mergeId, string $backupReference, ?int $businessId = null): array
    {
        $backupReference = trim($backupReference);
        if ($backupReference === '') {
            throw new RuntimeException('Referensi backup wajib diisi untuk rollback.');
        }

        return DB::transaction(function () use ($mergeId, $backupReference, $businessId) {
            $merge = DB::table('contact_identity_merges')->where('id', $mergeId)->lockForUpdate()->first();
            if (! $merge) {
                throw new RuntimeException('Audit merge tidak ditemukan.');
            }
            if ($businessId !== null && (int) $merge->business_id !== $businessId) {
                throw new RuntimeException('Audit merge bukan milik business yang dipilih.');
            }
            if ($merge->status === 'reverted') {
                return [
                    'status' => 'already_reverted',
                    'merge_id' => (int) $merge->id,
                    'success' => true,
                ];
            }
            if ($merge->status !== 'applied') {
                throw new RuntimeException('Status audit merge tidak dapat di-rollback.');
            }

            $images = DB::table('contact_identity_merge_before_images')
                ->where('merge_id', $mergeId)
                ->orderByDesc('id')
                ->get();

            foreach ($images as $image) {
                $rowKey = $this->decodeJson($image->row_key, 'row key');
                $before = $this->decodeJson($image->before_data, 'before image');
                $after = $image->after_data === null
                    ? null
                    : $this->decodeJson($image->after_data, 'after image');

                if ($image->record_type === 'contact') {
                    $this->restoreContact($rowKey, $before, $after);
                } else {
                    $this->restoreReference($image->record_type, $image->table_name, $rowKey, $before, $after);
                }
            }

            DB::table('contact_identity_merges')->where('id', $mergeId)->update([
                'status' => 'reverted',
                'reverted_at' => now(),
                'rollback_backup_reference' => $backupReference,
                'updated_at' => now(),
            ]);

            return [
                'status' => 'reverted',
                'merge_id' => (int) $merge->id,
                'success' => true,
            ];
        }, 3);
    }

    /**
     * Verify that active identities and references to Contacts from applied merges are clear.
     */
    public function verify(?int $businessId = null): array
    {
        $report = $this->auditService->audit($businessId);
        $this->assertSchemaIsSafe($report);
        $query = DB::table('contact_identity_merges')->where('status', 'applied');
        if ($businessId !== null) {
            $query->where('business_id', $businessId);
        }

        $loserIds = [];
        foreach ($query->get(['canonical_contact_id', 'contact_ids']) as $merge) {
            $ids = $this->decodeJson($merge->contact_ids, 'merged Contact IDs');
            foreach ($ids as $id) {
                if ((int) $id !== (int) $merge->canonical_contact_id) {
                    $loserIds[] = (int) $id;
                }
            }
        }

        $remaining = $loserIds === [] ? [] : $this->countReferences(array_values(array_unique($loserIds)));
        $remaining = array_filter($remaining, fn (int $count) => $count > 0);
        $duplicateGroupCount = (int) $report['duplicate_group_count'];
        $schemaErrors = $report['schema_discovery_errors'];
        $unclassified = $report['unclassified_reference_columns'];

        return [
            'success' => $duplicateGroupCount === 0 && $remaining === [] && $schemaErrors === [] && $unclassified === [],
            'active_duplicate_group_count' => $duplicateGroupCount,
            'losing_contact_ids' => array_values(array_unique($loserIds)),
            'remaining_reference_counts' => $remaining,
            'schema_discovery_errors' => $schemaErrors,
            'unclassified_reference_columns' => $unclassified,
        ];
    }

    private function mergeGroup(array $group, string $backupReference): array
    {
        return DB::transaction(function () use ($group, $backupReference) {
            $businessId = (int) $group['business_id'];
            $identity = (string) $group['normalized_identity'];
            $this->identityService->lockIdentity($businessId, $identity);

            $contacts = $this->identityService->matchingContacts($businessId, $identity)
                ->active()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($contacts->count() < 2) {
                return [
                    'status' => 'already_reconciled',
                    'business_id' => $businessId,
                    'canonical_id' => $contacts->first()->id ?? $group['canonical_id'],
                    'duplicate_ids' => [],
                    'merge_id' => null,
                    'reference_change_count' => 0,
                ];
            }

            $contactIds = $contacts->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $canonicalId = $contactIds[0];
            $loserIds = array_slice($contactIds, 1);
            $contactRows = DB::table('contacts')->whereIn('id', $contactIds)->get()->keyBy('id');
            if ($contactRows->count() !== count($contactIds)) {
                throw new RuntimeException('Contact berubah saat merge; tidak semua baris tersedia.');
            }

            $mergeId = DB::table('contact_identity_merges')->insertGetId([
                'business_id' => $businessId,
                'normalized_identity' => $identity,
                'identity_hash' => hash('sha256', $identity),
                'canonical_contact_id' => $canonicalId,
                'contact_ids' => json_encode($contactIds, JSON_THROW_ON_ERROR),
                'profile_conflicts' => json_encode(
                    $this->auditService->profileConflicts($contactRows->values()->all()),
                    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                ),
                'status' => 'applying',
                'backup_reference' => $backupReference,
                'before_canonical_balance' => $this->normalizeBalance($contactRows[$canonicalId]->balance ?? null),
                'reference_change_count' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $contactImageIds = [];
            foreach ($contactIds as $contactId) {
                $contactImageIds[$contactId] = $this->saveImage(
                    $mergeId,
                    'contact',
                    'contacts',
                    ['id' => $contactId],
                    (array) $contactRows[$contactId]
                );
            }

            $referenceMap = $this->auditService->referenceMap();
            if ($this->auditService->schemaDiscoveryErrors() !== []) {
                throw new RuntimeException('Merge dibatalkan karena FK tidak dapat diperiksa ulang.');
            }
            $referenceChangeCount = 0;
            $referenceChangeCount += $this->movePivotReferences($mergeId, $canonicalId, $loserIds);
            $referenceChangeCount += $this->moveDirectReferences($mergeId, $canonicalId, $loserIds, $referenceMap['direct']);
            $referenceChangeCount += $this->moveListReferences($mergeId, $canonicalId, $loserIds, $referenceMap['list']);
            $referenceChangeCount += $this->movePolymorphicReferences($mergeId, $canonicalId, $loserIds, $referenceMap['polymorphic']);

            $canonicalBeforeBalance = $this->normalizeBalance($contactRows[$canonicalId]->balance ?? null);
            foreach ($loserIds as $loserId) {
                $loserBalance = $this->normalizeBalance($contactRows[$loserId]->balance ?? null);
                DB::update(
                    'UPDATE `contacts` SET `balance` = COALESCE(`balance`, 0) + ?, `updated_at` = ? WHERE `id` = ?',
                    [$loserBalance, now()->toDateTimeString(), $canonicalId]
                );
            }

            $deletedAt = now()->toDateTimeString();
            foreach ($loserIds as $loserId) {
                $updated = DB::table('contacts')->where('id', $loserId)->whereNull('deleted_at')->update([
                    'balance' => 0,
                    'deleted_at' => $deletedAt,
                    'updated_at' => $deletedAt,
                ]);
                if ($updated !== 1) {
                    throw new RuntimeException('Contact duplikat tidak dapat di-soft-delete setelah referensi dipindah.');
                }
            }

            $afterCanonicalBalance = $this->normalizeBalance(DB::table('contacts')->where('id', $canonicalId)->value('balance'));
            $this->updateContactImageAfter($contactImageIds[$canonicalId], ['balance' => $afterCanonicalBalance]);
            foreach ($loserIds as $loserId) {
                $this->updateContactImageAfter($contactImageIds[$loserId], [
                    'balance' => $this->normalizeBalance(DB::table('contacts')->where('id', $loserId)->value('balance')),
                    'deleted_at' => DB::table('contacts')->where('id', $loserId)->value('deleted_at'),
                ]);
            }

            $remaining = $this->countReferences($loserIds);
            if ($remaining !== []) {
                throw new RuntimeException('Verifikasi gagal: masih ada referensi yang menunjuk ke Contact duplikat.');
            }

            $activeIdentityCount = $this->identityService->matchingContacts($businessId, $identity)
                ->active()
                ->count();
            if ($activeIdentityCount !== 1) {
                throw new RuntimeException('Verifikasi gagal: identitas aktif belum menyisakan tepat satu Contact.');
            }

            DB::table('contact_identity_merges')->where('id', $mergeId)->update([
                'status' => 'applied',
                'after_canonical_balance' => $afterCanonicalBalance,
                'reference_change_count' => $referenceChangeCount,
                'applied_at' => now(),
                'updated_at' => now(),
            ]);

            return [
                'status' => 'applied',
                'business_id' => $businessId,
                'canonical_id' => $canonicalId,
                'duplicate_ids' => $loserIds,
                'merge_id' => (int) $mergeId,
                'reference_change_count' => $referenceChangeCount,
                'before_canonical_balance' => $canonicalBeforeBalance,
                'after_canonical_balance' => $afterCanonicalBalance,
            ];
        }, 3);
    }

    private function movePivotReferences(int $mergeId, int $canonicalId, array $loserIds): int
    {
        $changes = 0;
        foreach (self::PIVOT_REFERENCE_COLUMNS as [$table, $contactColumn, $uniqueColumn]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $contactColumn) || ! Schema::hasColumn($table, $uniqueColumn)) {
                continue;
            }

            $rows = DB::table($table)
                ->whereIn($contactColumn, $loserIds)
                ->orderBy($contactColumn)
                ->lockForUpdate()
                ->get();
            if ($rows->isEmpty()) {
                continue;
            }
            $primaryKey = $this->primaryKeyColumns($table);
            foreach ($rows as $row) {
                $before = (array) $row;
                $rowKey = $this->rowKey($before, $primaryKey);
                $canonicalPair = DB::table($table)
                    ->where($uniqueColumn, $row->{$uniqueColumn})
                    ->where($contactColumn, $canonicalId)
                    ->lockForUpdate()
                    ->first();
                $collision = $canonicalPair !== null;

                if ($collision) {
                    $imageId = $this->saveImage($mergeId, 'pivot_deleted', $table, $rowKey, $before);
                    $deleted = $this->queryForKey($table, $rowKey)
                        ->where($contactColumn, $row->{$contactColumn})
                        ->where($uniqueColumn, $row->{$uniqueColumn})
                        ->delete();
                    if ($deleted !== 1) {
                        throw new RuntimeException('Baris pivot bertabrakan dan tidak dapat dipindah dengan aman.');
                    }
                    $this->updateImageAfter($imageId, ['deleted' => true]);
                } else {
                    $beforeData = [
                        $contactColumn => (int) $row->{$contactColumn},
                        $uniqueColumn => $row->{$uniqueColumn},
                    ];
                    $afterData = [
                        $contactColumn => $canonicalId,
                        $uniqueColumn => $row->{$uniqueColumn},
                    ];
                    $imageId = $this->saveImage($mergeId, 'pivot_updated', $table, $rowKey, $beforeData);
                    $updated = $this->queryForKey($table, $rowKey)
                        ->where($contactColumn, $row->{$contactColumn})
                        ->where($uniqueColumn, $row->{$uniqueColumn})
                        ->update([$contactColumn => $canonicalId]);
                    if ($updated !== 1) {
                        throw new RuntimeException('Baris pivot berubah saat merge dan tidak dapat dipindah.');
                    }
                    $this->updateImageAfter($imageId, $afterData);
                }
                $changes++;
            }
        }

        return $changes;
    }

    private function moveDirectReferences(int $mergeId, int $canonicalId, array $loserIds, array $columns): int
    {
        $pivotTables = array_column(self::PIVOT_REFERENCE_COLUMNS, 0);
        $changes = 0;
        foreach ($columns as [$table, $column]) {
            if (in_array($table, $pivotTables, true)) {
                continue;
            }

            if (! DB::table($table)->whereIn($column, $loserIds)->exists()) {
                continue;
            }
            $primaryKey = $this->primaryKeyColumns($table);
            $rows = DB::table($table)
                ->whereIn($column, $loserIds)
                ->select(array_values(array_unique(array_merge($primaryKey, [$column]))))
                ->get();
            foreach ($rows as $row) {
                $oldValue = $row->{$column};
                $rowKey = $this->rowKey((array) $row, $primaryKey);
                $imageId = $this->saveImage(
                    $mergeId,
                    'direct_reference',
                    $table,
                    $rowKey,
                    [$column => $oldValue]
                );
                $updated = $this->queryForKey($table, $rowKey)->where($column, $oldValue)->update([$column => $canonicalId]);
                if ($updated !== 1) {
                    throw new RuntimeException('Referensi '.$table.'.'.$column.' berubah saat merge.');
                }
                $this->updateImageAfter($imageId, [$column => $canonicalId]);
                $changes++;
            }
        }

        return $changes;
    }

    private function moveListReferences(int $mergeId, int $canonicalId, array $loserIds, array $columns): int
    {
        $changes = 0;
        $loserSet = array_fill_keys(array_map('strval', $loserIds), true);
        foreach ($columns as [$table, $column]) {
            $primaryKey = $this->primaryKeyColumns($table);
            $select = array_values(array_unique(array_merge($primaryKey, [$column])));
            $rows = DB::table($table)->whereNotNull($column)->select($select)->get();
            if ($rows->isEmpty()) {
                continue;
            }
            foreach ($rows as $row) {
                $raw = (string) $row->{$column};
                $list = $this->decodeContactIdList($raw, $loserSet);
                if ($list === null) {
                    continue;
                }

                $mapped = [];
                $seen = [];
                foreach ($list as $id) {
                    if (isset($loserSet[(string) $id])) {
                        $id = is_string($id) ? (string) $canonicalId : $canonicalId;
                    }
                    $key = (string) $id;
                    if (! isset($seen[$key])) {
                        $mapped[] = $id;
                        $seen[$key] = true;
                    }
                }
                $encoded = json_encode($mapped, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                if ($encoded === $raw) {
                    continue;
                }

                $rowKey = $this->rowKey((array) $row, $primaryKey);
                $imageId = $this->saveImage($mergeId, 'list_reference', $table, $rowKey, [$column => $raw]);
                $updated = $this->queryForKey($table, $rowKey)->where($column, $raw)->update([$column => $encoded]);
                if ($updated !== 1) {
                    throw new RuntimeException('Daftar Contact pada '.$table.'.'.$column.' berubah saat merge.');
                }
                $this->updateImageAfter($imageId, [$column => $encoded]);
                $changes++;
            }
        }

        return $changes;
    }

    private function movePolymorphicReferences(int $mergeId, int $canonicalId, array $loserIds, array $columns): int
    {
        $changes = 0;
        foreach ($columns as [$table, $typeColumn, $idColumn]) {
            $primaryKey = $this->primaryKeyColumns($table);
            $select = array_values(array_unique(array_merge($primaryKey, [$typeColumn, $idColumn])));
            $rows = DB::table($table)
                ->whereIn($typeColumn, self::CONTACT_MORPH_TYPES)
                ->whereIn($idColumn, $loserIds)
                ->select($select)
                ->get();
            if ($rows->isEmpty()) {
                continue;
            }
            foreach ($rows as $row) {
                $rowKey = $this->rowKey((array) $row, $primaryKey);
                $oldValue = (int) $row->{$idColumn};
                $beforeData = [$typeColumn => $row->{$typeColumn}, $idColumn => $oldValue];
                $afterData = [$typeColumn => $row->{$typeColumn}, $idColumn => $canonicalId];
                $imageId = $this->saveImage($mergeId, 'polymorphic_reference', $table, $rowKey, $beforeData);
                $updated = $this->queryForKey($table, $rowKey)
                    ->where($typeColumn, $row->{$typeColumn})
                    ->where($idColumn, $oldValue)
                    ->update([$idColumn => $canonicalId]);
                if ($updated !== 1) {
                    throw new RuntimeException('Referensi polymorphic pada '.$table.'.'.$idColumn.' berubah saat merge.');
                }
                $this->updateImageAfter($imageId, $afterData);
                $changes++;
            }
        }

        return $changes;
    }

    private function countReferences(array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }

        $referenceMap = $this->auditService->referenceMap();
        if ($this->auditService->schemaDiscoveryErrors() !== []) {
            throw new RuntimeException('Verifikasi referensi tidak dapat memastikan seluruh FK.');
        }
        $counts = [];
        foreach ($referenceMap['direct'] as [$table, $column]) {
            $count = DB::table($table)->whereIn($column, $contactIds)->count();
            if ($count > 0) {
                $counts[$table.'.'.$column] = (int) $count;
            }
        }

        $wanted = array_fill_keys(array_map('strval', $contactIds), true);
        foreach ($referenceMap['list'] as [$table, $column]) {
            foreach (DB::table($table)->whereNotNull($column)->pluck($column) as $raw) {
                $ids = $this->auditService->parseContactIdList((string) $raw);
                foreach ($ids as $id) {
                    if (isset($wanted[$id])) {
                        $counts[$table.'.'.$column] = ($counts[$table.'.'.$column] ?? 0) + 1;
                    }
                }
            }
        }

        foreach ($referenceMap['polymorphic'] as [$table, $typeColumn, $idColumn]) {
            $count = DB::table($table)
                ->whereIn($typeColumn, self::CONTACT_MORPH_TYPES)
                ->whereIn($idColumn, $contactIds)
                ->count();
            if ($count > 0) {
                $counts[$table.'.'.$idColumn] = (int) $count;
            }
        }

        return $counts;
    }

    private function restoreContact(array $rowKey, array $before, ?array $after): void
    {
        if ($after === null || ! isset($rowKey['id'])) {
            throw new RuntimeException('Before-image Contact tidak lengkap.');
        }
        $contact = DB::table('contacts')->where('id', $rowKey['id'])->lockForUpdate()->first();
        if (! $contact) {
            throw new RuntimeException('Contact yang diperlukan untuk rollback sudah tidak ada.');
        }

        foreach ($after as $column => $expected) {
            if (! Schema::hasColumn('contacts', $column) || (string) ($contact->{$column} ?? '') !== (string) ($expected ?? '')) {
                throw new RuntimeException('Contact berubah setelah merge; rollback dihentikan agar perubahan baru tidak tertimpa.');
            }
        }

        $restore = [];
        foreach (array_keys($after) as $column) {
            if (! array_key_exists($column, $before)) {
                throw new RuntimeException('Before-image Contact kehilangan kolom '.$column.'.');
            }
            $restore[$column] = $before[$column];
        }
        if ($restore !== []) {
            $restore['updated_at'] = now();
            DB::table('contacts')->where('id', $rowKey['id'])->update($restore);
        }
    }

    private function restoreReference(string $recordType, string $table, array $rowKey, array $before, ?array $after): void
    {
        if ($recordType === 'pivot_deleted' && ($after['deleted'] ?? false) !== true) {
            throw new RuntimeException('Before-image pivot yang dihapus tidak lengkap.');
        }
        if (! Schema::hasTable($table)) {
            throw new RuntimeException('Tabel '.$table.' hilang; rollback tidak dapat dipastikan.');
        }
        $columnsToCheck = array_keys($before);
        if ($recordType !== 'pivot_deleted') {
            $columnsToCheck = array_merge($columnsToCheck, array_keys($after ?? []));
        }
        foreach (array_unique($columnsToCheck) as $column) {
            if (! Schema::hasColumn($table, $column)) {
                throw new RuntimeException('Kolom '.$table.'.'.$column.' hilang; rollback tidak dapat dipastikan.');
            }
        }

        $query = $this->queryForKey($table, $rowKey)->lockForUpdate();
        $row = $query->first();
        if ($recordType === 'pivot_deleted') {
            if ($row) {
                if ($this->rowsMatch((array) $row, $before)) {
                    return;
                }
                throw new RuntimeException('Pivot yang perlu dipulihkan sudah diganti oleh data baru.');
            }
            DB::table($table)->insert($before);

            return;
        }

        if (! $row) {
            return;
        }
        if ($after === null || ! $this->rowsMatch((array) $row, $after)) {
            throw new RuntimeException('Referensi berubah setelah merge; rollback dihentikan agar perubahan baru tidak tertimpa.');
        }

        $restore = [];
        foreach (array_keys($after) as $column) {
            if (! array_key_exists($column, $before)) {
                throw new RuntimeException('Before-image referensi kehilangan kolom '.$column.'.');
            }
            $restore[$column] = $before[$column];
        }
        $updated = $this->queryForKey($table, $rowKey)->update($restore);
        if ($updated !== 1) {
            throw new RuntimeException('Referensi '.$table.' tidak dapat dipulihkan.');
        }
    }

    private function rowsMatch(array $row, array $expected): bool
    {
        foreach ($expected as $column => $value) {
            if (! array_key_exists($column, $row) || (string) ($row[$column] ?? '') !== (string) ($value ?? '')) {
                return false;
            }
        }

        return true;
    }

    private function decodeContactIdList(string $raw, array $loserSet): ?array
    {
        $decoded = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            $isFlatIdList = true;
            foreach ($decoded as $item) {
                if (! is_int($item) && ! (is_string($item) && ctype_digit($item))) {
                    $isFlatIdList = false;
                    break;
                }
            }
            if (! $isFlatIdList) {
                if (array_intersect(array_keys($loserSet), $this->auditService->parseContactIdList($raw)) !== []) {
                    throw new RuntimeException('Campaign contact_ids berisi struktur yang tidak didukung; tidak ada perubahan diterapkan.');
                }

                return null;
            }

            $ids = $decoded;
        } else {
            if (preg_match('/^[\s\[\]"\',0-9]+$/', $raw) !== 1) {
                if (array_intersect(array_keys($loserSet), $this->auditService->parseContactIdList($raw)) !== []) {
                    throw new RuntimeException('Campaign contact_ids tidak dapat dibaca aman; tidak ada perubahan diterapkan.');
                }

                return null;
            }
            preg_match_all('/\d+/', $raw, $matches);
            $ids = array_map('strval', $matches[0] ?? []);
        }

        if (array_intersect(array_keys($loserSet), $ids) === []) {
            return null;
        }

        return $ids;
    }

    private function saveImage(int $mergeId, string $recordType, string $table, array $rowKey, array $before): int
    {
        return (int) DB::table('contact_identity_merge_before_images')->insertGetId([
            'merge_id' => $mergeId,
            'record_type' => $recordType,
            'table_name' => $table,
            'row_key' => json_encode($rowKey, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'before_data' => json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function updateImageAfter(int $imageId, array $after): void
    {
        DB::table('contact_identity_merge_before_images')->where('id', $imageId)->update([
            'after_data' => json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
    }

    private function updateContactImageAfter(int $imageId, array $after): void
    {
        $this->updateImageAfter($imageId, $after);
    }

    private function decodeJson(string $json, string $label): array
    {
        $decoded = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            throw new RuntimeException('Before-image '.$label.' tidak valid.');
        }

        return $decoded;
    }

    private function assertSchemaIsSafe(array $report): void
    {
        if ($report['schema_discovery_errors'] !== []) {
            throw new RuntimeException('Merge dibatalkan karena referensi schema tidak dapat diperiksa.');
        }
        if ($report['unclassified_reference_columns'] !== []) {
            throw new RuntimeException('Merge dibatalkan. Kolom Contact-like belum diklasifikasikan: '.implode(', ', $report['unclassified_reference_columns']));
        }
    }

    private function primaryKeyColumns(string $table): array
    {
        if (isset($this->primaryKeyCache[$table])) {
            return $this->primaryKeyCache[$table];
        }

        $rows = DB::select(
            'SELECT COLUMN_NAME AS column_name FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? ORDER BY ORDINAL_POSITION',
            [$table, 'PRIMARY']
        );
        $columns = array_map(fn ($row) => $row->column_name, $rows);
        if ($columns === []) {
            throw new RuntimeException('Tabel '.$table.' tidak memiliki primary key; perubahan tidak aman.');
        }

        return $this->primaryKeyCache[$table] = $columns;
    }

    private function rowKey(array $row, array $primaryKey): array
    {
        $key = [];
        foreach ($primaryKey as $column) {
            if (! array_key_exists($column, $row)) {
                throw new RuntimeException('Primary key '.$column.' tidak ada pada hasil query.');
            }
            $key[$column] = $row[$column];
        }

        return $key;
    }

    private function queryForKey(string $table, array $rowKey)
    {
        $query = DB::table($table);
        foreach ($rowKey as $column => $value) {
            $query->where($column, $value);
        }

        return $query;
    }

    private function normalizeBalance($value): string
    {
        if ($value === null || $value === '') {
            return '0.0000';
        }
        $value = trim((string) $value);
        if (preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $value, $matches) !== 1) {
            throw new RuntimeException('Saldo Contact bukan nilai desimal yang valid.');
        }

        $integer = ltrim($matches[2], '0');
        $integer = $integer === '' ? '0' : $integer;
        $fraction = substr(str_pad($matches[3] ?? '', 4, '0'), 0, 4);
        $sign = ($matches[1] ?? '') === '-' && ($integer !== '0' || trim($fraction, '0') !== '') ? '-' : '';

        return $sign.$integer.'.'.$fraction;
    }
}
