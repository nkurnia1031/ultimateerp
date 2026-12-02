<?php

namespace App\Services;

use App\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ContactIdentityAuditService
{
    private array $schemaDiscoveryErrors = [];

    public const EXPLICIT_REFERENCE_COLUMNS = [
        ['bookings', 'contact_id'],
        ['crm_proposals', 'contact_id'],
        ['crm_lead_users', 'contact_id'],
        ['crm_schedules', 'contact_id'],
        ['surat_kontrak', 'contact_id'],
        ['pjt_projects', 'contact_id'],
        ['journal_entries', 'contact_id'],
        ['user_contact_access', 'contact_id'],
        ['users', 'crm_contact_id'],
        ['heavy_equipment_trips', 'customer_id'],
        ['heavy_equipment_vendor_loadings', 'supplier_id'],
        ['heavy_equipment_vendor_loadings', 'customer_id'],
        ['heavy_equipment_vendor_loading_documents', 'supplier_id'],
        ['heavy_equipment_vendor_loading_documents', 'customer_id'],
        ['transactions', 'contact_id'],
        ['transaction_payments', 'payment_for'],
        ['crm_call_logs', 'contact_id'],
        ['solar_mess', 'customer_id'],
        ['solar_pool', 'customer_id'],
    ];

    public const LIST_REFERENCE_COLUMNS = [
        ['crm_campaigns', 'contact_ids'],
    ];

    public const POLYMORPHIC_REFERENCE_COLUMNS = [
        ['document_and_notes', 'notable_type', 'notable_id'],
        ['activity_log', 'subject_type', 'subject_id'],
        ['activity_log', 'causer_type', 'causer_id'],
    ];

    private const PROFILE_FIELDS = [
        'name', 'supplier_business_name', 'prefix', 'first_name', 'middle_name', 'last_name',
        'type', 'contact_type', 'contact_id', 'contact_status', 'tax_number', 'email',
        'mobile', 'landline', 'alternate_number', 'address_line_1', 'address_line_2',
        'land_mark', 'street_name', 'building_number', 'additional_number', 'city',
        'state', 'country', 'zip_code', 'shipping_address', 'shipping_custom_field_details',
        'dob', 'position', 'customer_group_id', 'pay_term_number', 'pay_term_type',
        'credit_limit', 'balance', 'is_default', 'is_export', 'crm_source', 'crm_life_stage',
        'converted_by', 'converted_on',
        'custom_field1', 'custom_field2', 'custom_field3', 'custom_field4', 'custom_field5',
        'custom_field6', 'custom_field7', 'custom_field8', 'custom_field9', 'custom_field10',
        'export_custom_field_1', 'export_custom_field_2', 'export_custom_field_3',
        'export_custom_field_4', 'export_custom_field_5', 'export_custom_field_6',
    ];

    /**
     * Build a read-only audit of active duplicate Contact identities.
     */
    public function audit(?int $businessId = null): array
    {
        $this->schemaDiscoveryErrors = [];
        $groups = $this->duplicateGroups($businessId);
        $allContactIds = [];
        foreach ($groups as $group) {
            foreach ($group['contacts'] as $contact) {
                $allContactIds[] = (int) $contact->id;
            }
        }
        $allContactIds = array_values(array_unique($allContactIds));

        $referenceMap = $this->referenceMap();
        $directColumns = $referenceMap['direct'];
        $candidateColumns = $this->candidateReferenceColumns();
        $classifiedColumns = $this->columnKeys(array_merge($directColumns, $referenceMap['list']));
        $classifiedColumns = array_merge($classifiedColumns, array_map(
            fn (array $column) => $column[0].'.'.$column[2],
            $referenceMap['polymorphic']
        ));

        $unclassifiedColumns = array_values(array_diff(
            $candidateColumns,
            array_unique($classifiedColumns)
        ));
        sort($unclassifiedColumns);

        $referenceCounts = $allContactIds === []
            ? []
            : $this->countDirectReferences($directColumns, $allContactIds);

        if ($allContactIds !== []) {
            $this->countListReferences($allContactIds, $referenceCounts, $referenceMap['list']);
            $this->countPolymorphicReferences($allContactIds, $referenceCounts, $referenceMap['polymorphic']);
        }

        $formattedGroups = [];
        $duplicateContactCount = 0;
        $losingContactCount = 0;

        foreach ($groups as $group) {
            $contacts = $group['contacts'];
            usort($contacts, fn ($left, $right) => (int) $left->id <=> (int) $right->id);
            $contactIds = array_map(fn ($contact) => (int) $contact->id, $contacts);
            $canonicalId = $contactIds[0];
            $duplicateIds = array_slice($contactIds, 1);
            $duplicateContactCount += count($contactIds);
            $losingContactCount += count($duplicateIds);

            $countsByContact = [];
            $groupCounts = [];
            foreach ($contactIds as $contactId) {
                $countsByContact[$contactId] = $referenceCounts[$contactId] ?? [];
                foreach ($countsByContact[$contactId] as $column => $count) {
                    $groupCounts[$column] = ($groupCounts[$column] ?? 0) + $count;
                }
            }
            ksort($groupCounts);

            $balances = [];
            foreach ($contacts as $contact) {
                $balances[(int) $contact->id] = (float) ($contact->balance ?? 0);
            }

            $formattedGroups[] = [
                'business_id' => (int) $group['business_id'],
                'identity' => $group['identity'],
                'normalized_identity' => $group['normalized_identity'],
                'contact_ids' => $contactIds,
                'canonical_id' => $canonicalId,
                'duplicate_ids' => $duplicateIds,
                'reference_counts' => $groupCounts,
                'reference_counts_by_contact_id' => $countsByContact,
                'advance_balance_by_contact_id' => $balances,
                'advance_balance_total' => array_sum($balances),
                'profile_conflicts' => $this->profileConflicts($contacts),
            ];
        }

        usort($formattedGroups, function (array $left, array $right) {
            return [$left['business_id'], $left['canonical_id']] <=> [$right['business_id'], $right['canonical_id']];
        });

        return [
            'generated_at' => now()->toIso8601String(),
            'mode' => 'DRY-RUN',
            'business_id_filter' => $businessId,
            'duplicate_group_count' => count($formattedGroups),
            'contact_row_count_in_duplicate_groups' => $duplicateContactCount,
            'losing_contact_count' => $losingContactCount,
            'schema_discovery_errors' => $this->schemaDiscoveryErrors,
            'unclassified_reference_columns' => $unclassifiedColumns,
            'groups' => $formattedGroups,
        ];
    }

    /**
     * Return the schema-supported Contact reference columns used by both audit and merge.
     */
    public function referenceMap(): array
    {
        $this->schemaDiscoveryErrors = [];
        $listColumns = [];
        foreach (self::LIST_REFERENCE_COLUMNS as [$table, $column]) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                $listColumns[] = [$table, $column];
            }
        }

        $polymorphicColumns = [];
        foreach (self::POLYMORPHIC_REFERENCE_COLUMNS as $reference) {
            [$table, $typeColumn, $idColumn] = $reference;
            if (Schema::hasTable($table)
                && Schema::hasColumn($table, $typeColumn)
                && Schema::hasColumn($table, $idColumn)) {
                $polymorphicColumns[] = $reference;
            }
        }

        return [
            'direct' => $this->uniqueColumns(array_merge(self::EXPLICIT_REFERENCE_COLUMNS, $this->foreignKeyColumns())),
            'list' => $listColumns,
            'polymorphic' => $polymorphicColumns,
        ];
    }

    public function schemaDiscoveryErrors(): array
    {
        return $this->schemaDiscoveryErrors;
    }

    private function duplicateGroups(?int $businessId): array
    {
        $groups = [];
        $columns = ['id', 'business_id', 'name', 'supplier_business_name', 'type', 'balance'];
        foreach (self::PROFILE_FIELDS as $field) {
            if (Schema::hasColumn('contacts', $field)) {
                $columns[] = $field;
            }
        }

        $query = DB::table('contacts')
            ->whereNull('deleted_at')
            ->where('contact_status', 'active')
            ->when($businessId !== null, fn ($query) => $query->where('business_id', $businessId))
            ->select(array_values(array_unique($columns)));

        $query->chunkById(1000, function ($contacts) use (&$groups) {
            foreach ($contacts as $contact) {
                $identity = Contact::businessIdentityName(
                    isset($contact->name) ? (string) $contact->name : null,
                    isset($contact->supplier_business_name) ? (string) $contact->supplier_business_name : null
                );
                $normalizedIdentity = Contact::normalizedBusinessIdentityName(
                    isset($contact->name) ? (string) $contact->name : null,
                    isset($contact->supplier_business_name) ? (string) $contact->supplier_business_name : null
                );

                if ($normalizedIdentity === '') {
                    continue;
                }

                $key = (int) $contact->business_id."\0".$normalizedIdentity;
                if (! isset($groups[$key])) {
                    $groups[$key] = [
                        'business_id' => (int) $contact->business_id,
                        'identity' => $identity,
                        'normalized_identity' => $normalizedIdentity,
                        'contacts' => [],
                    ];
                }
                $groups[$key]['contacts'][] = $contact;
            }
        }, 'id');

        return array_filter($groups, fn (array $group) => count($group['contacts']) > 1);
    }

    private function foreignKeyColumns(): array
    {
        try {
            $rows = DB::select(
                'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name
                 FROM information_schema.KEY_COLUMN_USAGE
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND REFERENCED_TABLE_NAME = ?
                   AND REFERENCED_COLUMN_NAME = ?',
                ['contacts', 'id']
            );
        } catch (Throwable $exception) {
            $this->schemaDiscoveryErrors[] = 'Could not inspect Contact foreign keys in information_schema.';

            return [];
        }

        return array_map(fn ($row) => [$row->table_name, $row->column_name], $rows);
    }

    private function candidateReferenceColumns(): array
    {
        try {
            $rows = DB::select(
                "SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name
                 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME <> 'contacts'
                   AND TABLE_NAME NOT IN ('contact_identity_merges', 'contact_identity_merge_before_images')
                   AND COLUMN_NAME REGEXP '(contact|customer|supplier)_ids?$'"
            );
        } catch (Throwable $exception) {
            $this->schemaDiscoveryErrors[] = 'Could not inspect Contact-like columns in information_schema.';

            return [];
        }

        $columns = array_map(fn ($row) => $row->table_name.'.'.$row->column_name, $rows);
        sort($columns);

        return array_values(array_unique($columns));
    }

    private function uniqueColumns(array $columns): array
    {
        $unique = [];
        foreach ($columns as [$table, $column]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }
            $unique[$table.'.'.$column] = [$table, $column];
        }

        return array_values($unique);
    }

    private function columnKeys(array $columns): array
    {
        return array_map(fn ($column) => $column[0].'.'.$column[1], $columns);
    }

    private function countDirectReferences(array $columns, array $contactIds): array
    {
        $counts = [];
        foreach ($columns as [$table, $column]) {
            foreach (array_chunk($contactIds, 500) as $chunk) {
                $rows = DB::table($table)
                    ->whereIn($column, $chunk)
                    ->select([$column, DB::raw('COUNT(*) AS aggregate')])
                    ->groupBy($column)
                    ->get();

                foreach ($rows as $row) {
                    $contactId = (int) $row->{$column};
                    $counts[$contactId][$table.'.'.$column] = (int) $row->aggregate;
                }
            }
        }

        return $counts;
    }

    private function countListReferences(array $contactIds, array &$counts, array $columns): void
    {
        foreach ($columns as [$table, $column]) {
            $wantedIds = array_fill_keys(array_map('strval', $contactIds), true);
            foreach (DB::table($table)->whereNotNull($column)->select([$column])->cursor() as $row) {
                foreach ($this->parseContactIdList((string) $row->{$column}) as $contactId) {
                    if (isset($wantedIds[$contactId])) {
                        $counts[(int) $contactId][$table.'.'.$column] = ($counts[(int) $contactId][$table.'.'.$column] ?? 0) + 1;
                    }
                }
            }
        }
    }

    private function countPolymorphicReferences(array $contactIds, array &$counts, array $columns): void
    {
        $morphTypes = array_values(array_unique([
            Contact::class,
            \Modules\Crm\Entities\CrmContact::class,
            'contact',
        ]));

        foreach ($columns as [$table, $typeColumn, $idColumn]) {
            foreach (array_chunk($contactIds, 500) as $chunk) {
                $rows = DB::table($table)
                    ->whereIn($typeColumn, $morphTypes)
                    ->whereIn($idColumn, $chunk)
                    ->select([$idColumn, DB::raw('COUNT(*) AS aggregate')])
                    ->groupBy($idColumn)
                    ->get();

                foreach ($rows as $row) {
                    $contactId = (int) $row->{$idColumn};
                    $counts[$contactId][$table.'.'.$idColumn] = (int) $row->aggregate;
                }
            }
        }
    }

    public function parseContactIdList(string $value): array
    {
        $decoded = json_decode($value, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            $ids = [];
            array_walk_recursive($decoded, function ($candidate) use (&$ids) {
                if (is_int($candidate) || (is_string($candidate) && ctype_digit($candidate))) {
                    $ids[] = (string) $candidate;
                }
            });

            return array_values(array_unique($ids));
        }

        preg_match_all('/(?<!\d)\d+(?!\d)/', $value, $matches);

        return array_values(array_unique($matches[0] ?? []));
    }

    public function profileConflicts(array $contacts): array
    {
        $conflicts = [];
        foreach (self::PROFILE_FIELDS as $field) {
            $values = [];
            $valuesByContactId = [];
            foreach ($contacts as $contact) {
                $value = trim((string) ($contact->{$field} ?? ''));
                if ($value === '') {
                    continue;
                }

                $comparison = in_array($field, ['name', 'supplier_business_name'], true)
                    ? mb_strtolower($value, 'UTF-8')
                    : $value;
                $values[$comparison] = true;
                $valuesByContactId[(int) $contact->id] = $value;
            }

            if (count($values) > 1) {
                $conflicts[] = [
                    'field' => $field,
                    'values_by_contact_id' => $valuesByContactId,
                ];
            }
        }

        return $conflicts;
    }
}
