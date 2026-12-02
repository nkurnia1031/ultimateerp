<?php

namespace Tests\Feature;

use App\Contact;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Tests\TestCase;

class ContactIdentityMergeCommandTest extends TestCase
{
    private int $businessId;

    private int $userId;

    private int $secondUserId;

    private int $bookingId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createBusinessFixture();
    }

    public function test_apply_moves_supported_references_transfers_balance_and_is_idempotent(): void
    {
        [$canonical, $duplicate] = $this->duplicateContacts();
        $this->addReferences($canonical, $duplicate);

        $exitCode = Artisan::call('contacts:merge-identities', [
            '--business-id' => $this->businessId,
            '--apply' => true,
            '--backup-confirmed' => true,
            '--backup-reference' => 'backup://contact-identity-test-apply',
        ]);

        $this->assertSame(0, $exitCode, Artisan::output());
        $merge = DB::table('contact_identity_merges')->where('business_id', $this->businessId)->where('status', 'applied')->first();
        $this->assertNotNull($merge);
        $this->assertSame('backup://contact-identity-test-apply', $merge->backup_reference);
        $this->assertSame($canonical->id, (int) $merge->canonical_contact_id);
        $this->assertSame('10.2500', $merge->before_canonical_balance);
        $this->assertSame('14.0000', $merge->after_canonical_balance);

        $this->assertSame('14.0000', DB::table('contacts')->where('id', $canonical->id)->value('balance'));
        $this->assertSame('0.0000', DB::table('contacts')->where('id', $duplicate->id)->value('balance'));
        $this->assertNotNull(DB::table('contacts')->where('id', $duplicate->id)->value('deleted_at'));
        $this->assertSame($canonical->id, (int) DB::table('users')->where('id', $this->userId)->value('crm_contact_id'));
        $this->assertSame($canonical->id, (int) DB::table('bookings')->where('id', $this->bookingId)->value('contact_id'));

        $this->assertSame(1, DB::table('user_contact_access')->where('contact_id', $canonical->id)->where('user_id', $this->userId)->count());
        $this->assertSame(0, DB::table('user_contact_access')->where('contact_id', $duplicate->id)->count());
        $this->assertSame(1, DB::table('user_contact_access')->where('contact_id', $canonical->id)->where('user_id', $this->secondUserId)->count());
        $this->assertSame(1, DB::table('crm_lead_users')->where('contact_id', $canonical->id)->where('user_id', $this->userId)->count());
        $this->assertSame(0, DB::table('crm_lead_users')->where('contact_id', $duplicate->id)->count());
        $this->assertSame(json_encode([$canonical->id]), DB::table('crm_campaigns')->where('business_id', $this->businessId)->where('name', 'Merge test campaign')->value('contact_ids'));
        $this->assertSame(1, DB::table('document_and_notes')->where('notable_type', Contact::class)->where('notable_id', $canonical->id)->count());
        $activity = DB::table('activity_log')->where('description', 'Merge test activity')->where('subject_id', $canonical->id)->first();
        $this->assertSame($canonical->id, (int) $activity->subject_id);
        $this->assertSame($canonical->id, (int) $activity->causer_id);
        $this->assertNotNull(json_decode($merge->profile_conflicts, true));

        $verification = app(\App\Services\ContactIdentityMergeService::class)->verify($this->businessId);
        $this->assertTrue($verification['success']);

        $retryExitCode = Artisan::call('contacts:merge-identities', [
            '--business-id' => $this->businessId,
            '--apply' => true,
            '--backup-confirmed' => true,
            '--backup-reference' => 'backup://contact-identity-test-apply-retry',
        ]);
        $this->assertSame(0, $retryExitCode, Artisan::output());
        $this->assertSame(1, DB::table('contact_identity_merges')->where('business_id', $this->businessId)->where('status', 'applied')->count());
    }

    public function test_rollback_restores_original_contact_ids_pivots_campaigns_balances_and_deletion_state(): void
    {
        [$canonical, $duplicate] = $this->duplicateContacts();
        $this->addReferences($canonical, $duplicate);
        $applyExitCode = Artisan::call('contacts:merge-identities', [
            '--business-id' => $this->businessId,
            '--apply' => true,
            '--backup-confirmed' => true,
            '--backup-reference' => 'backup://contact-identity-test-rollback',
        ]);
        $this->assertSame(0, $applyExitCode, Artisan::output());
        $mergeId = (int) DB::table('contact_identity_merges')->where('business_id', $this->businessId)->where('status', 'applied')->value('id');

        $rollbackExitCode = Artisan::call('contacts:merge-identities', [
            '--rollback' => $mergeId,
            '--backup-confirmed' => true,
            '--backup-reference' => 'backup://contact-identity-test-rollback',
        ]);

        $this->assertSame(0, $rollbackExitCode, Artisan::output());
        $this->assertSame('reverted', DB::table('contact_identity_merges')->where('id', $mergeId)->value('status'));
        $this->assertNull(DB::table('contacts')->where('id', $duplicate->id)->value('deleted_at'));
        $this->assertSame('10.2500', DB::table('contacts')->where('id', $canonical->id)->value('balance'));
        $this->assertSame('3.7500', DB::table('contacts')->where('id', $duplicate->id)->value('balance'));
        $this->assertSame($duplicate->id, (int) DB::table('users')->where('id', $this->userId)->value('crm_contact_id'));
        $this->assertSame($duplicate->id, (int) DB::table('bookings')->where('id', $this->bookingId)->value('contact_id'));
        $this->assertSame(1, DB::table('user_contact_access')->where('contact_id', $canonical->id)->where('user_id', $this->userId)->count());
        $this->assertSame(1, DB::table('user_contact_access')->where('contact_id', $duplicate->id)->where('user_id', $this->userId)->count());
        $this->assertSame(1, DB::table('crm_lead_users')->where('contact_id', $canonical->id)->where('user_id', $this->userId)->count());
        $this->assertSame(1, DB::table('crm_lead_users')->where('contact_id', $duplicate->id)->where('user_id', $this->userId)->count());
        $this->assertSame(json_encode([$canonical->id, $duplicate->id]), DB::table('crm_campaigns')->where('business_id', $this->businessId)->where('name', 'Merge test campaign')->value('contact_ids'));
        $this->assertSame(1, DB::table('document_and_notes')->where('notable_type', Contact::class)->where('notable_id', $duplicate->id)->count());
        $activity = DB::table('activity_log')->where('description', 'Merge test activity')->where('subject_id', $duplicate->id)->first();
        $this->assertSame($duplicate->id, (int) $activity->subject_id);
        $this->assertSame($duplicate->id, (int) $activity->causer_id);

        $secondRollback = Artisan::call('contacts:merge-identities', [
            '--rollback' => $mergeId,
            '--backup-confirmed' => true,
            '--backup-reference' => 'backup://contact-identity-test-rollback',
        ]);
        $this->assertSame(0, $secondRollback, Artisan::output());
        $this->assertSame(2, DB::table('contacts')->where('business_id', $this->businessId)->whereNull('deleted_at')->count());
    }

    public function test_apply_moves_solar_pool_and_mess_customer_contact_references(): void
    {
        $tables = ['solar_mess', 'solar_pool'];
        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                $this->markTestSkipped('Solar ledger tables already exist in this test schema.');
            }
        }

        foreach ($tables as $table) {
            Schema::create($table, function (Blueprint $blueprint): void {
                $blueprint->bigIncrements('id');
                $blueprint->unsignedBigInteger('customer_id')->nullable();
            });
        }

        try {
            [$canonical, $duplicate] = $this->duplicateContacts();
            $solarRows = [];
            foreach ($tables as $table) {
                $solarRows[$table] = (int) DB::table($table)->insertGetId([
                    'customer_id' => $duplicate->id,
                ]);
            }

            $audit = app(\App\Services\ContactIdentityAuditService::class)->audit($this->businessId);
            $this->assertSame([], $audit['unclassified_reference_columns']);

            $exitCode = Artisan::call('contacts:merge-identities', [
                '--business-id' => $this->businessId,
                '--apply' => true,
                '--backup-confirmed' => true,
                '--backup-reference' => 'backup://contact-identity-test-solar-customer-refs',
            ]);

            $this->assertSame(0, $exitCode, Artisan::output());
            foreach ($tables as $table) {
                $this->assertSame($canonical->id, (int) DB::table($table)->where('id', $solarRows[$table])->value('customer_id'));
            }
            $this->assertNotNull(DB::table('contacts')->where('id', $duplicate->id)->value('deleted_at'));
        } finally {
            foreach ($tables as $table) {
                Schema::dropIfExists($table);
            }
        }
    }

    public function test_apply_requires_backup_confirmation_and_explicit_target(): void
    {
        [$canonical, $duplicate] = $this->duplicateContacts();

        $dryRunExitCode = Artisan::call('contacts:merge-identities');
        $this->assertSame(0, $dryRunExitCode, Artisan::output());
        $this->assertSame(0, DB::table('contact_identity_merges')->where('business_id', $this->businessId)->count());
        $this->assertNull(DB::table('contacts')->where('id', $duplicate->id)->value('deleted_at'));

        $missingBackupConfirmationExitCode = Artisan::call('contacts:merge-identities', [
            '--business-id' => $this->businessId,
            '--apply' => true,
        ]);
        $this->assertSame(1, $missingBackupConfirmationExitCode);
        $allBusinessScopeExitCode = Artisan::call('contacts:merge-identities', [
            '--apply' => true,
            '--backup-confirmed' => true,
            '--backup-reference' => 'backup://contact-identity-test-scope',
        ]);
        $this->assertSame(1, $allBusinessScopeExitCode);
        $this->assertNotNull(DB::table('contacts')->where('id', $duplicate->id)->value('contact_status'));
        $this->assertNull(DB::table('contacts')->where('id', $duplicate->id)->value('deleted_at'));
        $this->assertSame(0, DB::table('contact_identity_merges')->where('business_id', $this->businessId)->count());
        $this->assertSame('10.2500', DB::table('contacts')->where('id', $canonical->id)->value('balance'));
    }

    public function test_rollback_stops_if_a_reference_changed_after_merge(): void
    {
        [$canonical, $duplicate] = $this->duplicateContacts();
        $this->addReferences($canonical, $duplicate);
        $applyExitCode = Artisan::call('contacts:merge-identities', [
            '--business-id' => $this->businessId,
            '--apply' => true,
            '--backup-confirmed' => true,
            '--backup-reference' => 'backup://contact-identity-test-safe-rollback',
        ]);
        $this->assertSame(0, $applyExitCode, Artisan::output());
        $mergeId = (int) DB::table('contact_identity_merges')->where('business_id', $this->businessId)->where('status', 'applied')->value('id');
        $laterContact = Contact::create([
            'business_id' => $this->businessId,
            'type' => 'customer',
            'name' => 'Unrelated later Contact',
            'contact_status' => 'active',
            'contact_id' => 'CUS-LATER',
            'mobile' => '083333333333',
            'created_by' => $this->userId,
            'is_default' => 0,
            'balance' => 0,
        ]);
        DB::table('bookings')->where('id', $this->bookingId)->update(['contact_id' => $laterContact->id]);

        $rollbackExitCode = Artisan::call('contacts:merge-identities', [
            '--rollback' => $mergeId,
            '--backup-confirmed' => true,
            '--backup-reference' => 'backup://contact-identity-test-safe-rollback',
        ]);

        $this->assertSame(1, $rollbackExitCode);
        $this->assertSame('applied', DB::table('contact_identity_merges')->where('id', $mergeId)->value('status'));
        $this->assertSame($laterContact->id, (int) DB::table('bookings')->where('id', $this->bookingId)->value('contact_id'));
        $this->assertNotNull(DB::table('contacts')->where('id', $duplicate->id)->value('deleted_at'));
    }

    public function test_apply_stops_when_a_contact_like_reference_column_is_unclassified(): void
    {
        [, $duplicate] = $this->duplicateContacts();
        Schema::create('test_unclassified_contact_refs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('contact_id');
        });

        try {
            $exitCode = Artisan::call('contacts:merge-identities', [
                '--business-id' => $this->businessId,
                '--apply' => true,
                '--backup-confirmed' => true,
                '--backup-reference' => 'backup://contact-identity-test-unclassified',
            ]);

            $this->assertSame(1, $exitCode);
            $this->assertNull(DB::table('contacts')->where('id', $duplicate->id)->value('deleted_at'));
            $this->assertSame(0, DB::table('contact_identity_merges')->where('business_id', $this->businessId)->count());
        } finally {
            Schema::dropIfExists('test_unclassified_contact_refs');
        }
    }

    public function test_rollback_stops_if_a_polymorphic_type_changed_after_merge(): void
    {
        [$canonical, $duplicate] = $this->duplicateContacts();
        $this->addReferences($canonical, $duplicate);
        $applyExitCode = Artisan::call('contacts:merge-identities', [
            '--business-id' => $this->businessId,
            '--apply' => true,
            '--backup-confirmed' => true,
            '--backup-reference' => 'backup://contact-identity-test-morph-guard',
        ]);
        $this->assertSame(0, $applyExitCode, Artisan::output());
        $mergeId = (int) DB::table('contact_identity_merges')->where('business_id', $this->businessId)->where('status', 'applied')->value('id');
        $activityId = (int) DB::table('activity_log')->where('description', 'Merge test activity')->where('subject_id', $canonical->id)->value('id');
        DB::table('activity_log')->where('id', $activityId)->update(['subject_type' => 'Modules\\Project\\Entities\\Project']);

        $rollbackExitCode = Artisan::call('contacts:merge-identities', [
            '--rollback' => $mergeId,
            '--business-id' => $this->businessId,
            '--backup-confirmed' => true,
            '--backup-reference' => 'backup://contact-identity-test-morph-guard',
        ]);

        $this->assertSame(1, $rollbackExitCode);
        $activity = DB::table('activity_log')->where('id', $activityId)->first();
        $this->assertSame('Modules\\Project\\Entities\\Project', $activity->subject_type);
        $this->assertSame($canonical->id, (int) $activity->subject_id);
        $this->assertSame('applied', DB::table('contact_identity_merges')->where('id', $mergeId)->value('status'));
        $this->assertNotNull(DB::table('contacts')->where('id', $duplicate->id)->value('deleted_at'));
    }

    public function test_rollback_stops_if_a_pivot_user_changed_after_merge(): void
    {
        [$canonical, $duplicate] = $this->duplicateContacts();
        $this->addReferences($canonical, $duplicate);
        $applyExitCode = Artisan::call('contacts:merge-identities', [
            '--business-id' => $this->businessId,
            '--apply' => true,
            '--backup-confirmed' => true,
            '--backup-reference' => 'backup://contact-identity-test-pivot-guard',
        ]);
        $this->assertSame(0, $applyExitCode, Artisan::output());
        $mergeId = (int) DB::table('contact_identity_merges')->where('business_id', $this->businessId)->where('status', 'applied')->value('id');
        $laterUserId = $this->createUser('contact-identity-merge-later-'.bin2hex(random_bytes(6)));
        $accessId = (int) DB::table('user_contact_access')
            ->where('contact_id', $canonical->id)
            ->where('user_id', $this->secondUserId)
            ->value('id');
        DB::table('user_contact_access')->where('id', $accessId)->update(['user_id' => $laterUserId]);

        $rollbackExitCode = Artisan::call('contacts:merge-identities', [
            '--rollback' => $mergeId,
            '--business-id' => $this->businessId,
            '--backup-confirmed' => true,
            '--backup-reference' => 'backup://contact-identity-test-pivot-guard',
        ]);

        $this->assertSame(1, $rollbackExitCode);
        $this->assertSame($laterUserId, (int) DB::table('user_contact_access')->where('id', $accessId)->value('user_id'));
        $this->assertSame($canonical->id, (int) DB::table('user_contact_access')->where('id', $accessId)->value('contact_id'));
        $this->assertSame('applied', DB::table('contact_identity_merges')->where('id', $mergeId)->value('status'));
        $this->assertNotNull(DB::table('contacts')->where('id', $duplicate->id)->value('deleted_at'));
    }

    private function duplicateContacts(): array
    {
        $canonical = Contact::create([
            'business_id' => $this->businessId,
            'type' => 'customer',
            'name' => 'PT. MERGE TEST COMPANY',
            'contact_status' => 'active',
            'contact_id' => 'CUS-MERGE-CANONICAL',
            'mobile' => '081111111111',
            'created_by' => $this->userId,
            'is_default' => 0,
            'balance' => '10.2500',
            'custom_field1' => 'canonical value',
        ]);
        $duplicate = Contact::create([
            'business_id' => $this->businessId,
            'type' => 'supplier',
            'name' => null,
            'supplier_business_name' => 'Pt. Merge Test Company',
            'contact_status' => 'active',
            'contact_id' => 'SUP-MERGE-DUPLICATE',
            'mobile' => '082222222222',
            'created_by' => $this->userId,
            'is_default' => 0,
            'balance' => '3.7500',
            'custom_field1' => 'duplicate value',
        ]);

        return [$canonical, $duplicate];
    }

    private function addReferences(Contact $canonical, Contact $duplicate): void
    {
        DB::table('users')->where('id', $this->userId)->update(['crm_contact_id' => $duplicate->id]);
        $this->bookingId = (int) DB::table('bookings')->insertGetId([
            'contact_id' => $duplicate->id,
            'business_id' => $this->businessId,
            'location_id' => 1,
            'booking_start' => '2026-12-02 09:00:00',
            'booking_end' => '2026-12-02 10:00:00',
            'created_by' => $this->userId,
            'booking_status' => 'booked',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('user_contact_access')->insert([
            ['user_id' => $this->userId, 'contact_id' => $canonical->id],
            ['user_id' => $this->userId, 'contact_id' => $duplicate->id],
            ['user_id' => $this->secondUserId, 'contact_id' => $duplicate->id],
        ]);
        DB::table('crm_lead_users')->insert([
            ['user_id' => $this->userId, 'contact_id' => $canonical->id],
            ['user_id' => $this->userId, 'contact_id' => $duplicate->id],
            ['user_id' => $this->secondUserId, 'contact_id' => $duplicate->id],
        ]);
        DB::table('crm_campaigns')->insert([
            'business_id' => $this->businessId,
            'name' => 'Merge test campaign',
            'contact_ids' => json_encode([$canonical->id, $duplicate->id]),
            'created_by' => $this->userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('document_and_notes')->insert([
            'business_id' => $this->businessId,
            'notable_id' => $duplicate->id,
            'notable_type' => Contact::class,
            'created_by' => $this->userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('activity_log')->insert([
            'description' => 'Merge test activity',
            'subject_id' => $duplicate->id,
            'subject_type' => Contact::class,
            'causer_id' => $duplicate->id,
            'causer_type' => Contact::class,
            'properties' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createBusinessFixture(): void
    {
        $currencyId = DB::table('currencies')->value('id');
        if (! $currencyId) {
            $currencyId = DB::table('currencies')->insertGetId([
                'country' => 'Test',
                'currency' => 'Test',
                'code' => 'TST',
                'symbol' => 'T',
                'thousand_separator' => ',',
                'decimal_separator' => '.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->userId = $this->createUser('contact-identity-merge-owner-'.bin2hex(random_bytes(6)));
        $this->businessId = (int) DB::table('business')->insertGetId([
            'name' => 'Contact Identity Merge Test',
            'currency_id' => $currencyId,
            'tax_number_1' => '',
            'tax_label_1' => 'VAT',
            'owner_id' => $this->userId,
            'time_zone' => 'UTC',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->secondUserId = $this->createUser('contact-identity-merge-user-'.bin2hex(random_bytes(6)));
        DB::table('users')->whereIn('id', [$this->userId, $this->secondUserId])->update(['business_id' => $this->businessId]);
    }

    private function createUser(string $username): int
    {
        return (int) DB::table('users')->insertGetId([
            'surname' => 'Test',
            'first_name' => 'Contact Identity Merge',
            'username' => $username,
            'password' => bcrypt('test'),
            'user_type' => 'user',
            'allow_login' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
