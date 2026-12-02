<?php

namespace App\Console\Commands;

use App\Services\ContactIdentityMergeService;
use Illuminate\Console\Command;
use Throwable;

class MergeContactIdentities extends Command
{
    protected $signature = 'contacts:merge-identities
        {--business-id= : Batasi operasi ke satu business_id}
        {--all-businesses : Secara eksplisit izinkan apply lintas semua business}
        {--apply : Terapkan merge yang dilaporkan}
        {--backup-confirmed : Konfirmasi bahwa backup produksi sudah dibuat dan diverifikasi}
        {--backup-reference= : Lokasi atau ID backup yang disimpan dalam audit}
        {--rollback= : ID audit merge yang akan dipulihkan}
        {--verify : Verifikasi duplicate aktif dan referensi ke Contact yang sudah digabung}';

    protected $description = 'Audit, terapkan, rollback, atau verifikasi merge identitas Contact.';

    public function handle(ContactIdentityMergeService $service): int
    {
        $businessId = $this->businessId();
        if ($businessId === false) {
            return self::FAILURE;
        }

        $rollbackId = $this->option('rollback');
        $mutating = (bool) $this->option('apply') || ($rollbackId !== null && $rollbackId !== '');
        if ($this->option('apply') && $rollbackId !== null && $rollbackId !== '') {
            $this->error('Pilih --apply atau --rollback, jangan keduanya.');

            return self::FAILURE;
        }
        if ($this->option('apply') && $businessId === null && ! $this->option('all-businesses')) {
            $this->error('Tentukan --business-id atau gunakan --all-businesses untuk apply lintas business.');

            return self::FAILURE;
        }
        if ($this->option('apply') && $businessId !== null && $this->option('all-businesses')) {
            $this->error('--business-id dan --all-businesses tidak dapat digunakan bersamaan.');

            return self::FAILURE;
        }
        if ($mutating && ! $this->option('backup-confirmed')) {
            $this->error('Operasi dibatalkan. Konfirmasikan backup dengan --backup-confirmed.');

            return self::FAILURE;
        }

        $backupReference = trim((string) $this->option('backup-reference'));
        if ($mutating && $backupReference === '') {
            $this->error('Isi --backup-reference dengan lokasi atau ID backup yang telah diverifikasi.');

            return self::FAILURE;
        }

        try {
            if ($rollbackId !== null && $rollbackId !== '') {
                if (! ctype_digit((string) $rollbackId) || (int) $rollbackId < 1) {
                    $this->error('--rollback harus berisi ID audit positif.');

                    return self::FAILURE;
                }

                $result = $service->rollback((int) $rollbackId, $backupReference, $businessId);
                $this->info('Status rollback: '.$result['status'].' | merge #'.$result['merge_id']);

                return self::SUCCESS;
            }

            if ($this->option('verify')) {
                $result = $service->verify($businessId);
                $this->printVerification($result);

                return $result['success'] ? self::SUCCESS : self::FAILURE;
            }

            if ($this->option('apply')) {
                $result = $service->apply($businessId, $backupReference, (bool) $this->option('all-businesses'));
                $this->info('Mode: APPLY');
                $this->line('Merge berhasil: '.count($result['applied_groups']));
                $this->line('Grup dilewati: '.count($result['skipped_groups']));
                $this->line('Grup gagal: '.count($result['failed_groups']));
                foreach ($result['applied_groups'] as $group) {
                    $this->line(sprintf(
                        '  Audit #%d | business #%d | canonical #%d | duplikat: %s | referensi: %d',
                        $group['merge_id'],
                        $group['business_id'],
                        $group['canonical_id'],
                        implode(', ', $group['duplicate_ids']),
                        $group['reference_change_count']
                    ));
                }
                foreach ($result['failed_groups'] as $failure) {
                    $this->error(sprintf(
                        '  Business #%d | canonical #%d: %s',
                        $failure['business_id'],
                        $failure['canonical_id'],
                        $failure['error']
                    ));
                }
                $this->printVerification($result['verification']);

                return $result['success'] ? self::SUCCESS : self::FAILURE;
            }

            $report = $service->preview($businessId);
            $this->info('Contact identity merge (DRY-RUN)');
            $this->line('Business filter: '.($businessId === null ? 'all' : $businessId));
            $this->line('Duplicate identity groups: '.$report['duplicate_group_count']);
            $this->line('Contact rows: '.$report['contact_row_count_in_duplicate_groups']);
            $this->line('Rows to soft-delete after references move: '.$report['losing_contact_count']);
            $this->line('Schema discovery errors: '.count($report['schema_discovery_errors']));
            $this->line('Unclassified reference columns: '.count($report['unclassified_reference_columns']));

            foreach ($report['schema_discovery_errors'] as $error) {
                $this->error('  '.$error);
            }
            foreach ($report['unclassified_reference_columns'] as $column) {
                $this->warn('  Review manually: '.$column);
            }
            foreach ($report['groups'] as $group) {
                $this->newLine();
                $this->line(sprintf(
                    'Business #%d | %s | canonical #%d | duplikat: %s',
                    $group['business_id'],
                    $group['normalized_identity'],
                    $group['canonical_id'],
                    implode(', ', $group['duplicate_ids'])
                ));
                $this->line('  Konflik profil: '.($group['profile_conflicts'] === []
                    ? 'tidak ada'
                    : implode(', ', array_column($group['profile_conflicts'], 'field'))));
                foreach ($group['reference_counts'] as $column => $count) {
                    $this->line('  '.$column.': '.$count);
                }
            }
            $this->comment('Dry-run tidak mengubah database.');

            return $report['schema_discovery_errors'] === [] ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Operasi gagal: '.$exception->getMessage());

            return self::FAILURE;
        }
    }

    private function businessId()
    {
        $businessId = $this->option('business-id');
        if ($businessId === null || $businessId === '') {
            return null;
        }
        if (! ctype_digit((string) $businessId) || (int) $businessId < 1) {
            $this->error('business-id harus berupa bilangan bulat positif.');

            return false;
        }

        return (int) $businessId;
    }

    private function printVerification(array $result): void
    {
        $this->line('Active duplicate groups: '.$result['active_duplicate_group_count']);
        $this->line('Losing Contact IDs checked: '.count($result['losing_contact_ids']));
        $this->line('Remaining reference columns: '.count($result['remaining_reference_counts']));
        $this->line('Unclassified reference columns: '.count($result['unclassified_reference_columns']));
        foreach ($result['remaining_reference_counts'] as $column => $count) {
            $this->warn('  '.$column.': '.$count);
        }
        foreach ($result['unclassified_reference_columns'] as $column) {
            $this->warn('  Review manually: '.$column);
        }
    }
}
