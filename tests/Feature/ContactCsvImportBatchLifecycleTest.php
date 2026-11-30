<?php

namespace Tests\Feature;

use App\Contact;
use App\Jobs\ProcessContactCsvImportBatch;
use App\Services\ContactCsvImportBatchService;
use App\Services\ContactImportDependencyChecker;
use App\Services\UserImportBatchService;
use App\UserImportBatch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Crm\Services\SuratKontrakImportBatchService;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ContactCsvImportBatchLifecycleTest extends TestCase
{
    private int $businessId;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Storage::fake('local');
        Storage::fake('user_imports');
        $this->withoutMiddleware([
            \App\Http\Middleware\IsInstalled::class,
            \App\Http\Middleware\Timezone::class,
            \App\Http\Middleware\SetSessionData::class,
            \App\Http\Middleware\AdminSidebarMenu::class,
        ]);
        $this->createBusinessFixture();
    }

    public function test_contact_upload_queues_one_batch_with_source_detail_and_safe_partial_revert(): void
    {
        $path = $this->workbook([
            $this->row('CUS-IMPORT-1', 'Pelanggan Baru', 'customer'),
            $this->row('CUS-IMPORT-2', '', 'customer'),
        ]);
        try {
            $first = $this->upload($path)->assertStatus(202)->assertJsonPath('success', true);
            $this->upload($path)->assertStatus(202)->assertJsonPath('batch_id', $first->json('batch_id'));
            Bus::assertDispatchedTimes(ProcessContactCsvImportBatch::class, 1);
            $batch = UserImportBatch::findOrFail($first->json('batch_id'));
            $this->assertTrue($batch->hasSourceSnapshot());

            $this->actingAs($this->admin())->withSession($this->businessSession($this->businessId))
                ->getJson(route('contacts.import.history', ['draw' => 3, 'start' => 0, 'length' => 10, 'status' => 'queued_preview']))
                ->assertOk()->assertJsonPath('draw', 3)->assertJsonPath('recordsTotal', 1);
            $this->actingAs($this->admin())->withSession($this->businessSession($this->businessId))
                ->get(route('contacts.import.source', $batch->id))->assertOk();

            app(ContactCsvImportBatchService::class)->process($batch->fresh());
            $batch->refresh();
            $this->assertSame('partial', $batch->status);
            $this->assertDatabaseHas('contacts', ['business_id' => $this->businessId, 'contact_id' => 'CUS-IMPORT-1']);

            $detail = $this->actingAs($this->admin())->withSession($this->businessSession($this->businessId))
                ->getJson(route('contacts.import.detail', $batch->id));
            $detail->assertOk()->assertJsonPath('results.summary.created_rows', 1)
                ->assertJsonPath('results.summary.failed_rows', 1)
                ->assertJsonPath('results.row_outcomes.0.sheet', 'Contacts')
                ->assertJsonPath('results.row_outcomes.0.source_row', 2);

            $this->actingAs($this->admin())->withSession($this->businessSession($this->businessId))
                ->postJson(route('contacts.import.revert', $batch->id))->assertOk()->assertJsonPath('status', 'reverted');
            $this->assertSoftDeleted('contacts', ['business_id' => $this->businessId, 'contact_id' => 'CUS-IMPORT-1']);
        } finally {
            @unlink($path);
        }
    }

    public function test_duplicate_names_in_one_csv_batch_reuse_contact_without_duplicate_opening_balance(): void
    {
        $customer = $this->row('CUS-DUPLICATE-1', 'Nama Sama Dalam Batch', 'customer');
        $customer[8] = '100';
        $supplier = $this->row('SUP-DUPLICATE-2', 'Nama Sama Dalam Batch', 'supplier');
        $supplier[8] = '200';
        $supplier[9] = '30';
        $supplier[10] = 'days';
        $path = $this->workbook([$customer, $supplier]);

        try {
            $batch = UserImportBatch::findOrFail($this->upload($path)->assertStatus(202)->json('batch_id'));
            app(ContactCsvImportBatchService::class)->process($batch);
            $batch->refresh();
            $result = app(UserImportBatchService::class)->readPayload($batch, 'results');

            $this->assertSame('imported', $batch->status);
            $this->assertSame(1, $result['summary']['created_rows']);
            $this->assertSame(1, $result['summary']['matched_rows']);
            $this->assertSame('matched', $result['row_outcomes'][1]['status']);
            $this->assertContains('opening_balance', $result['row_outcomes'][1]['conflicts']);
            $this->assertSame($result['row_outcomes'][0]['record_id'], $result['row_outcomes'][1]['record_id'], json_encode($result['row_outcomes']));
            $contacts = Contact::withTrashed()->where('business_id', $this->businessId)
                ->get(['id', 'name', 'contact_id', 'deleted_at'])->toArray();
            $this->assertSame(1, Contact::where('business_id', $this->businessId)->where('name', 'Nama Sama Dalam Batch')->count(), json_encode($contacts));

            $contact = Contact::where('business_id', $this->businessId)->where('name', 'Nama Sama Dalam Batch')->firstOrFail();
            $this->assertSame('CUS-DUPLICATE-1', $contact->contact_id);
            $this->assertSame('both', $contact->type);
            $this->assertSame(1, DB::table('transactions')->where('business_id', $this->businessId)
                ->where('contact_id', $contact->id)->where('type', 'opening_balance')->count());

            $this->actingAs($this->admin())->withSession($this->businessSession($this->businessId))
                ->postJson(route('contacts.import.revert', $batch->id))->assertOk()->assertJsonPath('status', 'reverted');
            $this->assertSoftDeleted('contacts', ['id' => $contact->id]);
        } finally {
            @unlink($path);
        }
    }

    public function test_contact_batch_revert_restores_fields_filled_on_an_existing_exact_name_contact(): void
    {
        $existing = $this->createContactForDependency('CUS-IDENTITY-REUSE');
        $existing->name = 'Kontak Identitas';
        $existing->mobile = '081234567890';
        $existing->first_name = null;
        $existing->email = null;
        $existing->save();
        $this->assertDatabaseHas('contacts', [
            'id' => $existing->id,
            'business_id' => $this->businessId,
            'contact_id' => 'CUS-IDENTITY-REUSE',
            'name' => 'Kontak Identitas',
            'deleted_at' => null,
        ]);
        $row = $this->row('CUS-IDENTITY-REUSE', 'Kontak Identitas', 'customer');
        $row[12] = 'identitas@example.test';
        $path = $this->workbook([$row]);

        try {
            $batch = UserImportBatch::findOrFail($this->upload($path)->assertStatus(202)->json('batch_id'));
            app(ContactCsvImportBatchService::class)->process($batch);
            $batch->refresh();

            $this->assertSame('imported', $batch->status);
            $result = app(UserImportBatchService::class)->readPayload($batch, 'results');
            $this->assertSame('matched', $result['row_outcomes'][0]['status'], json_encode($result['row_outcomes']));
            $this->assertSame(1, json_decode($batch->summary_json, true)['matched_rows'], json_encode($result['row_outcomes']));
            $this->assertSame('identitas@example.test', $existing->fresh()->email);
            $this->assertSame('Kontak Identitas', $existing->fresh()->first_name);

            $this->actingAs($this->admin())->withSession($this->businessSession($this->businessId))
                ->postJson(route('contacts.import.revert', $batch->id))->assertOk()->assertJsonPath('status', 'reverted');

            $this->assertSame(null, $existing->fresh()->email);
            $this->assertSame(null, $existing->fresh()->first_name);
            $this->assertDatabaseHas('contacts', ['id' => $existing->id, 'deleted_at' => null]);
        } finally {
            @unlink($path);
        }
    }

    public function test_contact_batch_revert_preserves_fields_changed_after_identity_reuse(): void
    {
        $existing = $this->createContactForDependency('CUS-IDENTITY-EDIT');
        $existing->name = 'Kontak Diubah';
        $existing->mobile = '081234567890';
        $existing->first_name = 'Kontak Diubah';
        $existing->email = null;
        $existing->save();
        $row = $this->row('CUS-IDENTITY-EDIT', 'Kontak Diubah', 'customer');
        $row[12] = 'impor@example.test';
        $path = $this->workbook([$row]);

        try {
            $batch = UserImportBatch::findOrFail($this->upload($path)->assertStatus(202)->json('batch_id'));
            app(ContactCsvImportBatchService::class)->process($batch);
            $existing->refresh();
            $existing->email = 'edit-setelah-impor@example.test';
            $existing->save();

            $this->actingAs($this->admin())->withSession($this->businessSession($this->businessId))
                ->postJson(route('contacts.import.revert', $batch->id))->assertStatus(422);

            $this->assertSame('edit-setelah-impor@example.test', $existing->fresh()->email);
            $this->assertDatabaseHas('contacts', ['id' => $existing->id, 'deleted_at' => null]);
        } finally {
            @unlink($path);
        }
    }

    public function test_contact_batch_revert_blocks_changed_contacts_and_foreign_business_cannot_read_details(): void
    {
        $path = $this->workbook([$this->row('CUS-IMPORT-3', 'Kontak Berubah', 'customer')]);
        try {
            $batch = $this->upload($path)->assertStatus(202)->json('batch_id');
            $batch = UserImportBatch::findOrFail($batch);
            app(ContactCsvImportBatchService::class)->process($batch);
            $contact = Contact::where('business_id', $this->businessId)->where('contact_id', 'CUS-IMPORT-3')->firstOrFail();
            $contact->name = 'Nama berubah setelah import';
            $contact->save();

            $this->actingAs($this->admin())->withSession($this->businessSession($this->businessId))
                ->postJson(route('contacts.import.revert', $batch->id))->assertStatus(422);
            $this->actingAs($this->admin())->withSession($this->businessSession($this->businessId + 1))
                ->getJson(route('contacts.import.detail', $batch->id))->assertNotFound();
            $this->assertDatabaseHas('contacts', ['id' => $contact->id, 'name' => 'Nama berubah setelah import']);
        } finally {
            @unlink($path);
        }
    }

    public function test_contact_batch_revert_blocks_contacts_used_by_a_crm_proposal(): void
    {
        $path = $this->workbook([$this->row('CUS-CRM-DEPENDENCY', 'CRM contact', 'customer')]);
        try {
            $batch = UserImportBatch::findOrFail($this->upload($path)->assertStatus(202)->json('batch_id'));
            app(ContactCsvImportBatchService::class)->process($batch);
            $contact = Contact::where('business_id', $this->businessId)->where('contact_id', 'CUS-CRM-DEPENDENCY')->firstOrFail();
            DB::table('crm_proposals')->insert([
                'business_id' => $this->businessId,
                'contact_id' => $contact->id,
                'subject' => 'Proposal dependency',
                'body' => 'This proposal depends on the imported contact.',
                'sent_by' => $this->userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->actingAs($this->admin())->withSession($this->businessSession($this->businessId))
                ->postJson(route('contacts.import.revert', $batch->id))->assertStatus(422);
            $this->assertDatabaseHas('contacts', ['id' => $contact->id, 'deleted_at' => null]);
            $this->assertDatabaseHas('crm_proposals', ['contact_id' => $contact->id]);
        } finally {
            @unlink($path);
        }
    }

    public function test_contact_batch_revert_blocks_contacts_used_by_an_advance_payment(): void
    {
        $path = $this->workbook([$this->row('CUS-ADVANCE-DEPENDENCY', 'Advance payment contact', 'customer')]);
        try {
            $batch = UserImportBatch::findOrFail($this->upload($path)->assertStatus(202)->json('batch_id'));
            app(ContactCsvImportBatchService::class)->process($batch);
            $contact = Contact::where('business_id', $this->businessId)->where('contact_id', 'CUS-ADVANCE-DEPENDENCY')->firstOrFail();
            $paymentId = DB::table('transaction_payments')->insertGetId([
                'transaction_id' => null,
                'business_id' => $this->businessId,
                'amount' => 500,
                'method' => 'cash',
                'paid_on' => now(),
                'created_by' => $this->userId,
                'payment_for' => $contact->id,
                'is_advance' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->actingAs($this->admin())->withSession($this->businessSession($this->businessId))
                ->postJson(route('contacts.import.revert', $batch->id))->assertStatus(422);
            $this->assertDatabaseHas('contacts', ['id' => $contact->id, 'deleted_at' => null]);
            $this->assertDatabaseHas('transaction_payments', ['id' => $paymentId, 'payment_for' => $contact->id]);
        } finally {
            @unlink($path);
        }
    }

    public function test_dependency_checker_detects_project_commission_and_vendor_contact_references(): void
    {
        $dependencies = app(ContactImportDependencyChecker::class);
        $runSuffix = strtoupper(bin2hex(random_bytes(3)));
        $cases = [
            ['pjt_projects', 'contact_id', [
                'business_id' => $this->businessId, 'name' => 'Project contact dependency',
                'status' => 'not_started', 'lead_id' => 0,
            ]],
            ['crm_contact_person_commissions', 'contact_person_id', [
                'transaction_id' => null, 'commission_amount' => 0,
            ]],
            ['heavy_equipment_vendor_loading_documents', 'supplier_id', [
                'business_id' => $this->businessId, 'document_no' => 'DOC-SUPPLIER-'.$runSuffix,
            ]],
            ['heavy_equipment_vendor_loading_documents', 'customer_id', [
                'business_id' => $this->businessId, 'document_no' => 'DOC-CUSTOMER-'.$runSuffix,
            ]],
        ];

        foreach ($cases as $index => [$table, $column, $attributes]) {
            $contact = $this->createContactForDependency('CUS-DEPENDENCY-'.$runSuffix.'-'.$index);
            $record = array_merge($attributes, [
                'created_at' => now(),
                'updated_at' => now(),
                $column => $contact->id,
            ]);
            if (Schema::hasColumn($table, 'created_by')) {
                $record['created_by'] = $this->userId;
            }
            DB::table($table)->insert($record);

            $this->assertTrue($dependencies->hasReferences([(int) $contact->id]), $table.'.'.$column.' must block contact revert.');
        }
    }

    private function upload(string $path)
    {
        return $this->actingAs($this->admin())->withSession($this->businessSession($this->businessId))
            ->postJson(route('contacts.import.upload'), [
                'contacts_csv' => new UploadedFile($path, 'contacts.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ]);
    }

    private function workbook(array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Contacts');
        $sheet->fromArray(array_merge([array_fill(0, 27, 'Header')], $rows), null, 'A1');
        $path = tempnam(sys_get_temp_dir(), 'contact-import-').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    private function row(string $contactId, string $firstName, string $type): array
    {
        $row = array_fill(0, 27, '');
        $row[0] = $type;
        $row[2] = $firstName;
        $row[6] = $contactId;
        $row[13] = '081234567890';

        return $row;
    }

    private function admin(): \Illuminate\Foundation\Auth\User
    {
        $admin = new class extends \Illuminate\Foundation\Auth\User
        {
            public function can($ability, $arguments = [])
            {
                return true;
            }
        };
        $admin->forceFill(['id' => $this->userId, 'business_id' => $this->businessId, 'first_name' => 'Admin', 'user_type' => 'user', 'allow_login' => 1]);

        return $admin;
    }

    private function businessSession(int $businessId): array
    {
        return [
            'user' => ['business_id' => $businessId, 'id' => $this->userId],
            'business' => DB::table('business')->where('id', $businessId)->first(),
        ];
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
            'surname' => 'Test', 'first_name' => 'Contact Importer', 'username' => 'contact-import-'.bin2hex(random_bytes(6)),
            'password' => bcrypt('test'), 'user_type' => 'user', 'allow_login' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->businessId = (int) DB::table('business')->insertGetId([
            'name' => 'Contact Import Test', 'currency_id' => $currencyId, 'tax_number_1' => '', 'tax_label_1' => 'VAT',
            'owner_id' => $this->userId, 'time_zone' => 'UTC', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('users')->where('id', $this->userId)->update(['business_id' => $this->businessId]);
    }

    private function createContactForDependency(string $contactId): Contact
    {
        return Contact::create([
            'business_id' => $this->businessId,
            'type' => 'customer',
            'name' => 'Dependency contact '.$contactId,
            'mobile' => '08'.random_int(100000000, 999999999),
            'created_by' => $this->userId,
            'contact_id' => $contactId,
            'is_default' => 0,
            'balance' => 0,
            'is_advance' => 0,
        ]);
    }
}
