<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CONTACT_INDEX = 'contacts_business_active_name_hash_unique';

    private const ACCESS_INDEX = 'user_contact_access_user_contact_unique';

    private const LEAD_ACCESS_INDEX = 'crm_lead_users_contact_user_unique';

    public function up(): void
    {
        if (Schema::hasTable('contacts')) {
            if (! Schema::hasColumn('contacts', 'active_name_hash')) {
                $this->assertNoDuplicateContactNames();

                DB::statement("ALTER TABLE `contacts` ADD COLUMN `active_name_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin GENERATED ALWAYS AS (CASE WHEN `deleted_at` IS NULL AND `name` IS NOT NULL AND `name` REGEXP '[^[:space:]]' THEN SHA2(HEX(`name`), 256) ELSE NULL END) STORED");
            }

            if (! $this->hasIndex('contacts', self::CONTACT_INDEX)) {
                $this->assertNoDuplicateContactNames();
                DB::statement('ALTER TABLE `contacts` ADD UNIQUE INDEX `'.self::CONTACT_INDEX.'` (`business_id`, `active_name_hash`)');
            }
        }

        if (Schema::hasTable('user_contact_access') && ! $this->hasIndex('user_contact_access', self::ACCESS_INDEX)) {
            $duplicatePairs = DB::selectOne('SELECT COUNT(*) AS aggregate FROM (SELECT `user_id`, `contact_id` FROM `user_contact_access` GROUP BY `user_id`, `contact_id` HAVING COUNT(*) > 1) AS duplicate_pairs');
            if ((int) $duplicatePairs->aggregate > 0) {
                throw new RuntimeException('Cannot add unique contact access index: duplicate (user_id, contact_id) pairs need review first.');
            }

            DB::statement('ALTER TABLE `user_contact_access` ADD UNIQUE INDEX `'.self::ACCESS_INDEX.'` (`user_id`, `contact_id`)');
        }

        if (Schema::hasTable('crm_lead_users') && ! $this->hasIndex('crm_lead_users', self::LEAD_ACCESS_INDEX)) {
            $duplicatePairs = DB::selectOne('SELECT COUNT(*) AS aggregate FROM (SELECT `contact_id`, `user_id` FROM `crm_lead_users` GROUP BY `contact_id`, `user_id` HAVING COUNT(*) > 1) AS duplicate_pairs');
            if ((int) $duplicatePairs->aggregate > 0) {
                throw new RuntimeException('Cannot add unique CRM lead assignment index: duplicate (contact_id, user_id) pairs need review first.');
            }

            DB::statement('ALTER TABLE `crm_lead_users` ADD UNIQUE INDEX `'.self::LEAD_ACCESS_INDEX.'` (`contact_id`, `user_id`)');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('crm_lead_users') && $this->hasIndex('crm_lead_users', self::LEAD_ACCESS_INDEX)) {
            DB::statement('ALTER TABLE `crm_lead_users` DROP INDEX `'.self::LEAD_ACCESS_INDEX.'`');
        }

        if (Schema::hasTable('user_contact_access') && $this->hasIndex('user_contact_access', self::ACCESS_INDEX)) {
            DB::statement('ALTER TABLE `user_contact_access` DROP INDEX `'.self::ACCESS_INDEX.'`');
        }

        if (Schema::hasTable('contacts')) {
            if ($this->hasIndex('contacts', self::CONTACT_INDEX)) {
                DB::statement('ALTER TABLE `contacts` DROP INDEX `'.self::CONTACT_INDEX.'`');
            }

            if (Schema::hasColumn('contacts', 'active_name_hash')) {
                DB::statement('ALTER TABLE `contacts` DROP COLUMN `active_name_hash`');
            }
        }
    }

    private function assertNoDuplicateContactNames(): void
    {
        $duplicates = DB::selectOne("SELECT COUNT(*) AS aggregate FROM (SELECT `business_id`, BINARY `name` AS `exact_name` FROM `contacts` WHERE `deleted_at` IS NULL AND `name` IS NOT NULL AND `name` REGEXP '[^[:space:]]' GROUP BY `business_id`, BINARY `name` HAVING COUNT(*) > 1) AS duplicate_names");
        if ((int) $duplicates->aggregate > 0) {
            throw new RuntimeException('Cannot add exact-name Contact uniqueness: reconcile duplicate non-deleted Contact names within each business first.');
        }
    }

    private function hasIndex(string $table, string $index): bool
    {
        $result = DB::selectOne('SELECT COUNT(*) AS aggregate FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$table, $index]);

        return (int) $result->aggregate > 0;
    }
};
