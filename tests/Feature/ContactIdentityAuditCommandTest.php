<?php

namespace Tests\Feature;

use App\Contact;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ContactIdentityAuditCommandTest extends TestCase
{
    private int $businessId;

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createBusinessFixture();
    }

    public function test_dry_run_reports_cross_field_duplicates_and_references_without_writing(): void
    {
        $canonical = $this->contact('PT. JATIM PROPERTINDO JAYA', 'CUS-JATIM');
        $canonical->update(['custom_field1' => 'ERP main account']);
        $duplicate = Contact::create([
            'business_id' => $this->businessId,
            'type' => 'supplier',
            'name' => null,
            'contact_status' => 'active',
            'supplier_business_name' => 'Pt. Jatim Propertindo Jaya',
            'contact_id' => 'SUP-JATIM-DUP',
            'custom_field1' => 'Supplier workbook alias',
            'mobile' => '081234567890',
            'created_by' => $this->userId,
            'is_default' => 0,
            'balance' => 12.5,
        ]);

        $otherBusinessId = $this->createAnotherBusiness();
        $otherBusinessContact = Contact::create([
            'business_id' => $otherBusinessId,
            'type' => 'customer',
            'name' => 'PT. JATIM PROPERTINDO JAYA',
            'contact_status' => 'active',
            'contact_id' => 'CUS-JATIM-OTHER-BUSINESS',
            'mobile' => '081234567892',
            'created_by' => $this->userId,
            'is_default' => 0,
            'balance' => 0,
        ]);

        DB::table('users')->where('id', $this->userId)->update(['crm_contact_id' => $duplicate->id]);
        DB::table('user_contact_access')->insert([
            'user_id' => $this->userId,
            'contact_id' => $duplicate->id,
        ]);
        DB::table('crm_campaigns')->insert([
            'business_id' => $this->businessId,
            'name' => 'Identity audit campaign',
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
            'description' => 'Contact identity audit fixture',
            'subject_id' => $duplicate->id,
            'subject_type' => Contact::class,
            'causer_id' => $duplicate->id,
            'causer_type' => Contact::class,
            'properties' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Artisan::call('contacts:audit-identities', ['--json' => true]);
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('DRY-RUN', $report['mode']);
        $this->assertSame(1, $report['duplicate_group_count']);
        $this->assertSame(2, $report['contact_row_count_in_duplicate_groups']);
        $this->assertSame(1, $report['losing_contact_count']);

        $group = $report['groups'][0];
        $this->assertSame($canonical->id, $group['canonical_id']);
        $this->assertSame('pt. jatim propertindo jaya', $group['normalized_identity']);
        $this->assertSame([$duplicate->id], $group['duplicate_ids']);
        $this->assertNotContains($otherBusinessContact->id, $group['contact_ids']);
        $this->assertSame(1, $group['reference_counts']['users.crm_contact_id']);
        $this->assertSame(1, $group['reference_counts']['user_contact_access.contact_id']);
        $this->assertSame(2, $group['reference_counts']['crm_campaigns.contact_ids']);
        $this->assertSame(1, $group['reference_counts']['document_and_notes.notable_id']);
        $this->assertSame(1, $group['reference_counts']['activity_log.subject_id']);
        $this->assertSame(1, $group['reference_counts']['activity_log.causer_id']);
        $this->assertSame(12.5, $group['advance_balance_by_contact_id'][$duplicate->id]);
        $this->assertSame(12.5, $group['advance_balance_total']);
        $contactIdConflict = collect($group['profile_conflicts'])->firstWhere('field', 'contact_id');
        $this->assertSame('CUS-JATIM', $contactIdConflict['values_by_contact_id'][$canonical->id]);
        $this->assertSame('SUP-JATIM-DUP', $contactIdConflict['values_by_contact_id'][$duplicate->id]);
        $customFieldConflict = collect($group['profile_conflicts'])->firstWhere('field', 'custom_field1');
        $this->assertSame('ERP main account', $customFieldConflict['values_by_contact_id'][$canonical->id]);
        $this->assertSame('Supplier workbook alias', $customFieldConflict['values_by_contact_id'][$duplicate->id]);
        $this->assertNull($duplicate->fresh()->deleted_at);
        $this->assertSame(1, DB::table('user_contact_access')->where('contact_id', $duplicate->id)->count());
    }

    public function test_audit_can_be_limited_to_one_business_and_ignores_soft_deleted_contacts(): void
    {
        $canonical = $this->contact('Scoped Contact '.bin2hex(random_bytes(4)), 'CUS-SCOPED');
        $duplicate = Contact::create([
            'business_id' => $this->businessId,
            'type' => 'customer',
            'name' => null,
            'supplier_business_name' => mb_strtolower($canonical->name, 'UTF-8'),
            'contact_id' => 'CUS-SCOPED-DUP',
            'mobile' => '081234567891',
            'created_by' => $this->userId,
            'is_default' => 0,
            'balance' => 0,
        ]);
        $deleted = $this->contact('Deleted identity '.bin2hex(random_bytes(4)), 'CUS-DELETED');
        $deleted->delete();
        $inactive = Contact::create([
            'business_id' => $this->businessId,
            'type' => 'customer',
            'name' => mb_strtolower($canonical->name, 'UTF-8'),
            'contact_id' => 'CUS-INACTIVE',
            'contact_status' => 'inactive',
            'created_by' => $this->userId,
            'is_default' => 0,
            'balance' => 0,
        ]);

        Artisan::call('contacts:audit-identities', ['--business-id' => $this->businessId, '--json' => true]);
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame($this->businessId, $report['business_id_filter']);
        $this->assertSame(1, $report['duplicate_group_count']);
        $this->assertSame([$canonical->id, $duplicate->id], $report['groups'][0]['contact_ids']);
        $this->assertNotContains($deleted->id, $report['groups'][0]['contact_ids']);
        $this->assertNotContains($inactive->id, $report['groups'][0]['contact_ids']);
    }

    private function contact(string $name, string $contactId): Contact
    {
        return Contact::create([
            'business_id' => $this->businessId,
            'type' => 'customer',
            'name' => $name,
            'contact_status' => 'active',
            'contact_id' => $contactId,
            'mobile' => '08'.random_int(100000000, 999999999),
            'created_by' => $this->userId,
            'is_default' => 0,
            'balance' => 0,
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

        $this->userId = (int) DB::table('users')->insertGetId([
            'surname' => 'Test',
            'first_name' => 'Contact Identity Audit',
            'username' => 'contact-identity-audit-'.bin2hex(random_bytes(6)),
            'password' => bcrypt('test'),
            'user_type' => 'user',
            'allow_login' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->businessId = (int) DB::table('business')->insertGetId([
            'name' => 'Contact Identity Audit Test',
            'currency_id' => $currencyId,
            'tax_number_1' => '',
            'tax_label_1' => 'VAT',
            'owner_id' => $this->userId,
            'time_zone' => 'UTC',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('users')->where('id', $this->userId)->update(['business_id' => $this->businessId]);
    }

    private function createAnotherBusiness(): int
    {
        return (int) DB::table('business')->insertGetId([
            'name' => 'Other Contact Identity Audit Test '.bin2hex(random_bytes(4)),
            'currency_id' => DB::table('business')->where('id', $this->businessId)->value('currency_id'),
            'tax_number_1' => '',
            'tax_label_1' => 'VAT',
            'owner_id' => $this->userId,
            'time_zone' => 'UTC',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
