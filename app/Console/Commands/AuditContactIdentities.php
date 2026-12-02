<?php

namespace App\Console\Commands;

use App\Services\ContactIdentityAuditService;
use Illuminate\Console\Command;

class AuditContactIdentities extends Command
{
    protected $signature = 'contacts:audit-identities
        {--business-id= : Batasi audit ke satu business_id}
        {--json : Cetak laporan lengkap dalam format JSON}';

    protected $description = 'Audit read-only grup identitas Contact aktif yang duplikat.';

    public function handle(ContactIdentityAuditService $service): int
    {
        $businessId = $this->option('business-id');
        if ($businessId !== null && $businessId !== '') {
            if (! ctype_digit((string) $businessId) || (int) $businessId < 1) {
                $this->error('business-id harus berupa bilangan bulat positif.');

                return self::FAILURE;
            }
            $businessId = (int) $businessId;
        } else {
            $businessId = null;
        }

        $summary = $service->audit($businessId);
        if ($this->option('json')) {
            $this->output->writeln(json_encode(
                $summary,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ));

            return $summary['schema_discovery_errors'] === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->info('Contact identity audit (read-only)');
        $this->line('Mode: DRY-RUN');
        $this->line('Business filter: '.($businessId === null ? 'all' : $businessId));
        $this->line('Duplicate identity groups: '.$summary['duplicate_group_count']);
        $this->line('Contact rows in duplicate groups: '.$summary['contact_row_count_in_duplicate_groups']);
        $this->line('Losing Contact rows: '.$summary['losing_contact_count']);
        $this->line('Schema discovery errors: '.count($summary['schema_discovery_errors']));
        $this->line('Unclassified reference columns: '.count($summary['unclassified_reference_columns']));

        foreach ($summary['schema_discovery_errors'] as $error) {
            $this->error('  '.$error);
        }

        foreach ($summary['unclassified_reference_columns'] as $column) {
            $this->warn('  Review manually: '.$column);
        }

        foreach ($summary['groups'] as $group) {
            $this->newLine();
            $this->line(sprintf(
                'Business #%d | %s | canonical #%d | duplicates: %s',
                $group['business_id'],
                $group['normalized_identity'],
                $group['canonical_id'],
                implode(', ', $group['duplicate_ids'])
            ));
            $this->line('  Profile conflicts: '.($group['profile_conflicts'] === []
                ? 'none'
                : implode(', ', array_column($group['profile_conflicts'], 'field'))));

            foreach ($group['reference_counts'] as $column => $count) {
                $this->line('  '.$column.': '.$count);
            }
        }

        $this->comment('Dry-run tidak mengubah database.');

        return $summary['schema_discovery_errors'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
