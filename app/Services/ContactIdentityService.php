<?php

namespace App\Services;

use App\Contact;
use Spatie\Activitylog\Models\Activity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class ContactIdentityService
{
    private const PROFILE_FIELDS = [
        'contact_type', 'supplier_business_name', 'prefix', 'first_name', 'middle_name',
        'last_name', 'email', 'contact_id', 'tax_number', 'city', 'state', 'country',
        'landmark', 'land_mark', 'street_name', 'building_number', 'additional_number',
        'address_line_1', 'address_line_2', 'zip_code', 'dob', 'mobile', 'landline',
        'alternate_number', 'pay_term_number', 'pay_term_type', 'contact_status',
        'customer_group_id', 'credit_limit',
        'crm_source', 'crm_life_stage',
        'custom_field1', 'custom_field2', 'custom_field3', 'custom_field4',
        'custom_field5', 'custom_field6', 'custom_field7', 'custom_field8',
        'custom_field9', 'custom_field10', 'shipping_address',
        'shipping_custom_field_details', 'position', 'export_custom_field_1',
        'export_custom_field_2', 'export_custom_field_3', 'export_custom_field_4',
        'export_custom_field_5', 'export_custom_field_6', 'is_export',
    ];

    private const SYSTEM_FIELDS = [
        'id', 'name', 'business_id', 'created_by', 'created_at', 'updated_at',
        'deleted_at', 'user_import_batch_id', 'user_import_source_id',
    ];

    /**
     * Reuse the oldest non-deleted Contact for the same normalized business identity.
     * Fill only blank profile fields and retain conflicting incoming values in the
     * Contact activity log. A unique database identity row serializes concurrent creation.
     */
    public function resolveOrCreate(array $attributes, string $source, array $context = []): ContactIdentityResolution
    {
        $businessId = (int) ($attributes['business_id'] ?? 0);
        if ($businessId < 1) {
            throw new \InvalidArgumentException('Business ID wajib diisi untuk membuat Contact.');
        }

        $name = Contact::businessIdentityName(
            isset($attributes['name']) ? (string) $attributes['name'] : null,
            isset($attributes['supplier_business_name']) ? (string) $attributes['supplier_business_name'] : null
        );
        if ($this->isBlankName($name)) {
            return new ContactIdentityResolution(Contact::create($attributes), true);
        }

        return DB::transaction(function () use ($attributes, $businessId, $name, $source, $context) {
            $this->lockIdentity($businessId, $name);
            $matches = $this->matchingContacts($businessId, $name)->lockForUpdate()->get();
            $contact = $matches->first();
            if ($matches->count() > 1) {
                $context['duplicate_identity_contact_ids'] = $matches->skip(1)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
            }

            if (! $contact) {
                try {
                    return new ContactIdentityResolution(Contact::create($attributes), true);
                } catch (QueryException $exception) {
                    if (! $this->isActiveNameCollision($exception)) {
                        throw $exception;
                    }

                    $contact = $this->matchingContacts($businessId, $name)->lockForUpdate()->first();
                    if (! $contact) {
                        throw $exception;
                    }
                }
            }

            return $this->reuse($contact, $attributes, $source, $context);
        });
    }

    private function matchingContacts(int $businessId, string $name)
    {
        $normalizedName = Contact::normalizedBusinessIdentityName($name, null);

        return Contact::query()
            ->where('business_id', $businessId)
            ->whereRaw("BINARY LOWER(COALESCE(NULLIF(TRIM(contacts.supplier_business_name), ''), NULLIF(TRIM(contacts.name), ''))) = BINARY ?", [$normalizedName])
            ->orderBy('id');
    }

    public function findIdentity(int $businessId, ?string $name, ?string $supplierBusinessName = null, ?int $exceptContactId = null): ?Contact
    {
        if ($businessId < 1) {
            return null;
        }

        $identityName = Contact::businessIdentityName($name, $supplierBusinessName);
        if ($this->isBlankName($identityName)) {
            return null;
        }

        $query = $this->matchingContacts($businessId, $identityName);
        if ($exceptContactId !== null) {
            $query->where('id', '!=', $exceptContactId);
        }

        return $query->first();
    }

    public function hasIdentity(int $businessId, ?string $name, ?string $supplierBusinessName = null, ?int $exceptContactId = null): bool
    {
        return $this->findIdentity($businessId, $name, $supplierBusinessName, $exceptContactId) !== null;
    }

    public function assertIdentityAvailable(int $businessId, ?string $name, ?string $supplierBusinessName = null, ?int $exceptContactId = null): void
    {
        $identityName = Contact::businessIdentityName($name, $supplierBusinessName);
        if ($businessId < 1 || $this->isBlankName($identityName)) {
            return;
        }

        $this->lockIdentity($businessId, $identityName);

        $match = $this->matchingContacts($businessId, $identityName)
            ->when($exceptContactId !== null, fn ($query) => $query->where('id', '!=', $exceptContactId))
            ->lockForUpdate()
            ->first();

        if ($match) {
            throw new ContactIdentityConflictException('Nama perusahaan sudah digunakan oleh kontak lain di bisnis ini.');
        }
    }

    public function findCustomerIdentity(int $businessId, ?string $name, ?string $supplierBusinessName = null): ?Contact
    {
        $identityName = Contact::businessIdentityName($name, $supplierBusinessName);
        if ($businessId < 1 || $this->isBlankName($identityName)) {
            return null;
        }

        return $this->matchingContacts($businessId, $identityName)
            ->whereIn('type', ['customer', 'both'])
            ->first();
    }

    /** @deprecated Use findIdentity(); this method now applies normalized business identity matching. */
    public function findExactName(int $businessId, ?string $name, ?int $exceptContactId = null): ?Contact
    {
        return $this->findIdentity($businessId, $name, null, $exceptContactId);
    }

    /** @deprecated Use hasIdentity(); this method now applies normalized business identity matching. */
    public function hasExactName(int $businessId, ?string $name, ?int $exceptContactId = null): bool
    {
        return $this->hasIdentity($businessId, $name, null, $exceptContactId);
    }

    private function lockIdentity(int $businessId, string $identityName): void
    {
        $normalizedName = Contact::normalizedBusinessIdentityName($identityName, null);
        $identityHash = hash('sha256', $normalizedName);

        DB::table('contact_identity_locks')->insertOrIgnore([
            'business_id' => $businessId,
            'identity_hash' => $identityHash,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('contact_identity_locks')
            ->where('business_id', $businessId)
            ->where('identity_hash', $identityHash)
            ->lockForUpdate()
            ->first();
    }

    private function reuse(Contact $contact, array $attributes, string $source, array $context): ContactIdentityResolution
    {
        $changes = [];
        $conflicts = [];

        foreach ($attributes as $field => $incoming) {
            if (in_array($field, self::SYSTEM_FIELDS, true) || $field === 'type') {
                continue;
            }

            if ($this->isBlank($incoming)) {
                continue;
            }

            $existing = $contact->getAttribute($field);
            if ($field === 'contact_id' && ! $this->isBlank($incoming) && Contact::where('business_id', $contact->business_id)
                ->where('contact_id', $incoming)->where('id', '!=', $contact->id)->exists()) {
                $conflicts[$field] = ['existing' => $existing, 'incoming' => $incoming];
                continue;
            }

            if (in_array($field, self::PROFILE_FIELDS, true) && $this->isBlank($existing)) {
                $changes[$field] = $incoming;
                continue;
            }

            if (! $this->sameValue($existing, $incoming)) {
                $conflicts[$field] = ['existing' => $existing, 'incoming' => $incoming];
            }
        }

        $incomingType = (string) ($attributes['type'] ?? '');
        $mergedType = $this->mergedContactType((string) $contact->type, $incomingType);
        if ($mergedType !== null && $mergedType !== (string) $contact->type) {
            $changes['type'] = $mergedType;
        } elseif ($incomingType !== '' && $mergedType === null && $incomingType !== (string) $contact->type) {
            $conflicts['type'] = ['existing' => $contact->type, 'incoming' => $incomingType];
        }

        $openingBalance = $context['opening_balance'] ?? null;
        if (is_numeric($openingBalance) && (float) $openingBalance !== 0.0) {
            $conflicts['opening_balance'] = [
                'existing' => $contact->balance,
                'incoming' => $openingBalance,
            ];
        }

        $previousValues = [];
        foreach ($changes as $field => $value) {
            $previousValues[$field] = $contact->getAttributes()[$field] ?? null;
        }

        if ($changes !== []) {
            $contact->fill($changes)->save();
        }

        $currentValues = [];
        foreach ($changes as $field => $value) {
            $currentValues[$field] = $contact->getAttributes()[$field] ?? null;
        }

        $this->recordReuse($contact, $attributes, $source, $context, $changes, $conflicts, $previousValues, $currentValues);

        return new ContactIdentityResolution($contact->fresh(), false, $conflicts, array_keys($changes), $previousValues, $currentValues);
    }

    private function mergedContactType(string $existingType, string $incomingType): ?string
    {
        $customerTypes = ['customer', 'both'];
        $supplierTypes = ['supplier', 'both'];
        $commercialTypes = ['customer', 'supplier', 'both'];

        if ($existingType === 'lead' && in_array($incomingType, $commercialTypes, true)) {
            return $incomingType;
        }

        if ($incomingType === 'lead' && in_array($existingType, $commercialTypes, true)) {
            return $existingType;
        }

        $hasCustomer = in_array($existingType, $customerTypes, true) || in_array($incomingType, $customerTypes, true);
        $hasSupplier = in_array($existingType, $supplierTypes, true) || in_array($incomingType, $supplierTypes, true);

        if ($hasCustomer && $hasSupplier) {
            return 'both';
        }

        if ($existingType === $incomingType) {
            return $existingType;
        }

        if ($existingType === '' && in_array($incomingType, ['customer', 'supplier'], true)) {
            return $incomingType;
        }

        return null;
    }

    private function recordReuse(
        Contact $contact,
        array $attributes,
        string $source,
        array $context,
        array $changes,
        array $conflicts,
        array $previousValues,
        array $currentValues
    ): void
    {
        $changeSnapshots = [];
        foreach ($changes as $field => $value) {
            $changeSnapshots[$field] = [
                'before' => $previousValues[$field] ?? null,
                'after' => $currentValues[$field] ?? null,
            ];
        }

        $activity = activity()
            ->performedOn($contact)
            ->withProperties([
                'business_id' => (int) $contact->business_id,
                'source' => $source,
                'source_user_id' => $attributes['created_by'] ?? null,
                'source_batch_id' => $context['batch_id'] ?? ($attributes['user_import_batch_id'] ?? null),
                'source_row' => $context['source_row'] ?? ($attributes['user_import_source_id'] ?? null),
                'duplicate_identity_contact_ids' => $context['duplicate_identity_contact_ids'] ?? [],
                'filled_fields' => array_keys($changes),
                'changes' => $changeSnapshots,
                'conflicts' => $conflicts,
            ])
            ->log($conflicts === [] ? __('contact.identity_reused') : __('contact.identity_conflict_review'));

        $activity->business_id = (int) $contact->business_id;
        $activity->save();
    }

    /** Restore profile/type changes made by one import batch, if their latest values remain unchanged. */
    public function restoreImportBatchChanges(int $businessId, int $batchId, array $excludedContactIds = []): void
    {
        $activities = Activity::query()
            ->where('subject_type', Contact::class)
            ->where('business_id', $businessId)
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(properties) THEN properties ELSE '{}' END, '$.source_batch_id')) = ?", [(string) $batchId])
            ->orderBy('id')
            ->get();

        $changesByContact = [];
        foreach ($activities as $activity) {
            $properties = $activity->properties;
            if (is_object($properties) && method_exists($properties, 'toArray')) {
                $properties = $properties->toArray();
            }
            $changes = is_array($properties) ? ($properties['changes'] ?? []) : [];
            if (! is_array($changes) || $changes === []) {
                continue;
            }

            $contactId = (int) $activity->subject_id;
            if (in_array($contactId, $excludedContactIds, true)) {
                continue;
            }

            foreach ($changes as $field => $values) {
                if (! is_array($values) || ! array_key_exists('before', $values) || ! array_key_exists('after', $values)) {
                    continue;
                }

                if (! isset($changesByContact[$contactId][$field])) {
                    $changesByContact[$contactId][$field] = $values;
                    continue;
                }

                if (! $this->sameValue($changesByContact[$contactId][$field]['after'], $values['before'])) {
                    abort(422, 'Perubahan Contact dalam batch tidak berurutan; revert dibatalkan.');
                }
                $changesByContact[$contactId][$field]['after'] = $values['after'];
            }
        }

        foreach ($changesByContact as $contactId => $fieldChanges) {
            $contact = Contact::where('business_id', $businessId)->lockForUpdate()->find((int) $contactId);
            if (! $contact) {
                abort(422, 'Contact yang diperbarui oleh batch tidak ditemukan; revert dibatalkan.');
            }
            if (app(ContactImportDependencyChecker::class)->hasReferences([(int) $contact->id])) {
                abort(422, 'Contact '.$contact->contact_id.' sudah digunakan; revert dibatalkan.');
            }

            $restore = [];
            foreach ($fieldChanges as $field => $values) {
                $current = $contact->getAttributes()[$field] ?? null;
                if (! $this->sameValue($current, $values['after'])) {
                    abort(422, 'Contact '.$contact->contact_id.' berubah setelah import; revert dibatalkan.');
                }
                $restore[$field] = $values['before'];
            }

            if ($restore !== []) {
                $contact->fill($restore)->save();
            }
        }
    }

    private function isActiveNameCollision(QueryException $exception): bool
    {
        $errorCode = (int) ($exception->errorInfo[1] ?? 0);

        return $errorCode === 1062
            && strpos($exception->getMessage(), 'contacts_business_active_name_hash_unique') !== false;
    }

    private function isBlank($value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value)) {
            return trim($value) === '';
        }

        return is_array($value) && $value === [];
    }

    private function isBlankName(?string $name): bool
    {
        return $name === null || preg_match('/\A[\x09-\x0D\x20]*\z/D', $name) === 1;
    }

    private function sameValue($left, $right): bool
    {
        if (is_array($left) || is_array($right)) {
            return json_encode($left) === json_encode($right);
        }

        return (string) $left === (string) $right;
    }
}
