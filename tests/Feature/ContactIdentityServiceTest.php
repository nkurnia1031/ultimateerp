<?php

namespace Tests\Feature;

use App\Contact;
use App\Services\ContactIdentityConflictException;
use App\Services\ContactIdentityService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Entities\CrmContact;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class ContactIdentityServiceTest extends TestCase
{
    private int $businessId;

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createBusinessFixture();
    }

    public function test_resolver_reuses_same_business_contact_fills_blanks_unions_roles_and_records_conflicts(): void
    {
        $name = 'Identity contact '.strtoupper(bin2hex(random_bytes(4)));
        $canonical = $this->contact($this->businessId, $name, 'CUS-ORIGINAL', [
            'email' => null,
            'mobile' => '081111111111',
        ]);

        $resolution = app(ContactIdentityService::class)->resolveOrCreate([
            'business_id' => $this->businessId,
            'type' => 'supplier',
            'name' => $name,
            'contact_id' => 'SUP-INCOMING',
            'email' => 'identity@example.test',
            'mobile' => '082222222222',
            'created_by' => $this->userId,
        ], 'contact.identity_test', ['batch_id' => 8901, 'source_row' => 12]);

        $this->assertFalse($resolution->created);
        $this->assertSame($canonical->id, $resolution->contact->id);
        $this->assertSame('CUS-ORIGINAL', $resolution->contact->contact_id);
        $this->assertSame('identity@example.test', $resolution->contact->email);
        $this->assertSame('081111111111', $resolution->contact->mobile);
        $this->assertSame('both', $resolution->contact->type);
        $this->assertSame(['email', 'type'], $resolution->filledFields);
        $this->assertSame(['contact_id', 'mobile'], array_keys($resolution->conflicts));

        $activity = Activity::where('subject_type', Contact::class)->where('subject_id', $canonical->id)->latest('id')->firstOrFail();
        $properties = $activity->properties;
        $properties = is_object($properties) && method_exists($properties, 'toArray') ? $properties->toArray() : $properties;
        $this->assertSame(8901, (int) $properties['source_batch_id']);
        $this->assertSame('contact.identity_test', $properties['source']);
        $this->assertSame(['contact_id', 'mobile'], array_keys($properties['conflicts']));
        $this->assertSame(null, $properties['changes']['email']['before']);
        $this->assertSame('identity@example.test', $properties['changes']['email']['after']);

        $retry = app(ContactIdentityService::class)->resolveOrCreate([
            'business_id' => $this->businessId,
            'type' => 'supplier',
            'name' => $name,
            'contact_id' => 'SUP-INCOMING',
            'email' => 'identity@example.test',
            'mobile' => '082222222222',
            'created_by' => $this->userId,
        ], 'contact.identity_test', ['batch_id' => 8901, 'source_row' => 12]);
        $this->assertFalse($retry->created);
        $this->assertSame($canonical->id, $retry->contact->id);
        $this->assertSame(1, Contact::where('business_id', $this->businessId)->where('name', $name)->count());

        $caseVariant = app(ContactIdentityService::class)->resolveOrCreate([
            'business_id' => $this->businessId,
            'type' => 'customer',
            'name' => strtolower($name),
            'created_by' => $this->userId,
        ], 'contact.identity_test');
        $this->assertFalse($caseVariant->created);
        $this->assertSame($canonical->id, $caseVariant->contact->id);
        $this->assertSame(1, Contact::where('business_id', $this->businessId)->whereRaw('LOWER(name) = ?', [strtolower($name)])->count());

        $otherBusinessId = $this->createAnotherBusiness();
        $otherBusinessResolution = app(ContactIdentityService::class)->resolveOrCreate([
            'business_id' => $otherBusinessId,
            'type' => 'customer',
            'name' => $name,
            'mobile' => '083333333333',
            'created_by' => $this->userId,
        ], 'contact.identity_test');

        $this->assertTrue($otherBusinessResolution->created);
        $this->assertNotSame($canonical->id, $otherBusinessResolution->contact->id);
        $this->assertSame($otherBusinessId, (int) $otherBusinessResolution->contact->business_id);
    }

    public function test_resolver_matches_company_name_across_name_and_supplier_business_name_fields(): void
    {
        $canonical = $this->contact($this->businessId, 'PT. JATIM PROPERTINDO JAYA', 'CUS-JATIM');

        $resolution = app(ContactIdentityService::class)->resolveOrCreate([
            'business_id' => $this->businessId,
            'type' => 'supplier',
            'name' => null,
            'supplier_business_name' => 'Pt. Jatim Propertindo Jaya',
            'created_by' => $this->userId,
        ], 'contact.identity_test');

        $this->assertFalse($resolution->created);
        $this->assertSame($canonical->id, $resolution->contact->id);
        $this->assertSame('both', $resolution->contact->type);
        $this->assertSame('Pt. Jatim Propertindo Jaya', $resolution->contact->supplier_business_name);
    }

    public function test_project_customer_dropdown_collapses_case_and_cross_field_company_duplicates(): void
    {
        $canonical = $this->contact($this->businessId, 'PT. JATIM PROPERTINDO JAYA', 'CUS-JATIM');
        $duplicate = Contact::create([
            'business_id' => $this->businessId,
            'type' => 'customer',
            'name' => null,
            'supplier_business_name' => 'Pt. Jatim Propertindo Jaya',
            'contact_id' => 'CUS-JATIM-DUP',
            'created_by' => $this->userId,
            'is_default' => 0,
            'balance' => 0,
            'is_advance' => 0,
        ]);

        $customers = Contact::customersDropdown($this->businessId, false, true, true);

        $this->assertCount(1, $customers);
        $this->assertArrayHasKey($canonical->id, $customers->all());
        $this->assertSame('PT. JATIM PROPERTINDO JAYA (CUS-JATIM)', $customers->get($canonical->id));

        $editCustomers = Contact::customersDropdown($this->businessId, false, true, true, $duplicate->id);
        $this->assertCount(1, $editCustomers);
        $this->assertArrayHasKey($duplicate->id, $editCustomers->all());
        $this->assertSame('PT. Jatim Propertindo Jaya (CUS-JATIM-DUP)', $editCustomers->get($duplicate->id));
    }

    public function test_contact_update_rejects_changing_to_an_existing_company_identity(): void
    {
        $existing = $this->contact($this->businessId, 'PT. JATIM PROPERTINDO JAYA', 'CUS-JATIM');
        $toUpdate = $this->contact($this->businessId, 'PT. LAMA SEJAHTERA', 'CUS-LAMA');

        try {
            app(\App\Utils\ContactUtil::class)->updateContact([
                'name' => null,
                'supplier_business_name' => 'Pt. Jatim Propertindo Jaya',
                'type' => 'customer',
            ], $toUpdate->id, $this->businessId);
            $this->fail('An update must not create a case-insensitive duplicate company identity.');
        } catch (ContactIdentityConflictException $exception) {
            $this->assertSame('Nama perusahaan sudah digunakan oleh kontak lain di bisnis ini.', $exception->getMessage());
        }

        $this->assertSame('PT. LAMA SEJAHTERA', $toUpdate->fresh()->name);
        $this->assertSame('PT. JATIM PROPERTINDO JAYA', $existing->fresh()->name);
    }

    public function test_blank_and_soft_deleted_names_are_outside_the_unique_identity_key(): void
    {
        $resolver = app(ContactIdentityService::class);
        foreach (['   ', "\t\n "] as $blankName) {
            $first = $resolver->resolveOrCreate([
                'business_id' => $this->businessId,
                'type' => 'customer',
                'name' => $blankName,
                'mobile' => '081234567890',
                'created_by' => $this->userId,
            ], 'contact.identity_test');
            $second = $resolver->resolveOrCreate([
                'business_id' => $this->businessId,
                'type' => 'customer',
                'name' => $blankName,
                'mobile' => '081234567890',
                'created_by' => $this->userId,
            ], 'contact.identity_test');

            $this->assertTrue($first->created);
            $this->assertTrue($second->created);
            $this->assertNotSame($first->contact->id, $second->contact->id);
        }

        $name = 'Soft deleted identity '.strtoupper(bin2hex(random_bytes(4)));
        $deleted = $this->contact($this->businessId, $name, 'CUS-DELETED');
        $deleted->delete();
        $replacement = $resolver->resolveOrCreate([
            'business_id' => $this->businessId,
            'type' => 'customer',
            'name' => $name,
            'mobile' => '084444444444',
            'created_by' => $this->userId,
        ], 'contact.identity_test');

        $this->assertTrue($replacement->created);
        $this->assertNotSame($deleted->id, $replacement->contact->id);
    }

    public function test_crm_lead_reuse_keeps_the_commercial_contact_and_adds_assignments_once(): void
    {
        $name = 'CRM identity '.strtoupper(bin2hex(random_bytes(4)));
        $canonical = $this->contact($this->businessId, $name, 'CUS-CRM-CANONICAL');
        $input = [
            'business_id' => $this->businessId,
            'type' => 'lead',
            'name' => $name,
            'contact_id' => 'LEAD-INCOMING',
            'created_by' => $this->userId,
        ];

        $first = CrmContact::createNewLead($input, [$this->userId]);
        $retry = CrmContact::createNewLead($input, [$this->userId]);

        $this->assertSame($canonical->id, $first->id);
        $this->assertSame($canonical->id, $retry->id);
        $this->assertSame('customer', $retry->type);
        $this->assertSame(1, DB::table('crm_lead_users')->where('contact_id', $canonical->id)->where('user_id', $this->userId)->count());
        $this->assertSame(1, DB::table('user_contact_access')->where('contact_id', $canonical->id)->where('user_id', $this->userId)->count());
    }

    public function test_database_guard_rejects_same_name_per_business_and_duplicate_access_pairs(): void
    {
        $name = 'Database unique identity '.strtoupper(bin2hex(random_bytes(4)));
        $this->contact($this->businessId, $name, 'CUS-UNIQUE');

        try {
            $this->contact($this->businessId, $name, 'CUS-UNIQUE-2');
            $this->fail('A second non-deleted Contact with the exact name should violate the business-scoped unique index.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('contacts_business_active_name_hash_unique', $exception->getMessage());
        }

        $contact = Contact::where('business_id', $this->businessId)->where('name', $name)->firstOrFail();
        DB::table('user_contact_access')->insert(['user_id' => $this->userId, 'contact_id' => $contact->id]);
        try {
            DB::table('user_contact_access')->insert(['user_id' => $this->userId, 'contact_id' => $contact->id]);
            $this->fail('A duplicate Contact access pair should violate its unique index.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('user_contact_access_user_contact_unique', $exception->getMessage());
        }
    }

    private function contact(int $businessId, string $name, string $contactId, array $extra = []): Contact
    {
        return Contact::create(array_merge([
            'business_id' => $businessId,
            'type' => 'customer',
            'name' => $name,
            'contact_id' => $contactId,
            'mobile' => '08'.random_int(100000000, 999999999),
            'created_by' => $this->userId,
            'is_default' => 0,
            'balance' => 0,
            'is_advance' => 0,
        ], $extra));
    }

    private function createBusinessFixture(): void
    {
        $currencyId = DB::table('currencies')->value('id');
        if (! $currencyId) {
            $currencyId = DB::table('currencies')->insertGetId([
                'country' => 'Test', 'currency' => 'Test', 'code' => 'TST', 'symbol' => 'T',
                'thousand_separator' => ',', 'decimal_separator' => '.', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->userId = (int) DB::table('users')->insertGetId([
            'surname' => 'Test', 'first_name' => 'Contact Identity', 'username' => 'contact-identity-'.bin2hex(random_bytes(6)),
            'password' => bcrypt('test'), 'user_type' => 'user', 'allow_login' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->businessId = (int) DB::table('business')->insertGetId([
            'name' => 'Contact Identity Test', 'currency_id' => $currencyId, 'tax_number_1' => '', 'tax_label_1' => 'VAT',
            'owner_id' => $this->userId, 'time_zone' => 'UTC', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('users')->where('id', $this->userId)->update(['business_id' => $this->businessId]);
    }

    private function createAnotherBusiness(): int
    {
        return (int) DB::table('business')->insertGetId([
            'name' => 'Other Contact Identity Test '.bin2hex(random_bytes(4)),
            'currency_id' => DB::table('business')->where('id', $this->businessId)->value('currency_id'),
            'tax_number_1' => '', 'tax_label_1' => 'VAT', 'owner_id' => $this->userId,
            'time_zone' => 'UTC', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
