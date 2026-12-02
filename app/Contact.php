<?php

namespace App;

use DB;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class Contact extends Authenticatable
{
    use Notifiable;
    use SoftDeletes;

    /**
     * The attributes that aren't mass assignable.
     *
     * @var array
     */
    protected $guarded = ['id'];

    protected $hidden = ['active_name_hash'];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'shipping_custom_field_details' => 'array',
    ];

    /**
     * Get the business that owns the user.
     */
    public function business()
    {
        return $this->belongsTo(\App\Business::class);
    }

    public function scopeActive($query)
    {
        return $query->where('contacts.contact_status', 'active');
    }

    /**
     * Filters only own created suppliers or has access to the supplier
     */
    public function scopeOnlySuppliers($query)
    {
        if (auth()->check() && ! auth()->user()->can('supplier.view') && ! auth()->user()->can('supplier.view_own')) {
            abort(403, 'Unauthorized action.');
        }

        $query->whereIn('contacts.type', ['supplier', 'both']);

        if (auth()->check() && ! auth()->user()->can('supplier.view') && auth()->user()->can('supplier.view_own')) {
            $query->leftjoin('user_contact_access AS ucas', 'contacts.id', 'ucas.contact_id');
            $query->where(function ($q) {
                $user_id = auth()->user()->id;
                $q->where('contacts.created_by', $user_id)
                    ->orWhere('ucas.user_id', $user_id);
            });
        }

        return $query;
    }

    /**
     * Filters only own created customers or has access to the customer
     */
    public function scopeOnlyCustomers($query)
    {
        //Commented because of issue in woocommerce sync
        // if (auth()->check() && !auth()->user()->can('customer.view') && !auth()->user()->can('customer.view_own')) {
        //     abort(403, 'Unauthorized action.');
        // }

        $query->whereIn('contacts.type', ['customer', 'both']);

        if (auth()->check() && ! auth()->user()->can('customer.view') && auth()->user()->can('customer.view_own')) {
            $query->leftjoin('user_contact_access AS ucas', 'contacts.id', 'ucas.contact_id');
            $query->where(function ($q) {
                $user_id = auth()->user()->id;
                $q->where('contacts.created_by', $user_id)
                    ->orWhere('ucas.user_id', $user_id);
            });
        }

        return $query;
    }

    /**
     * Filters only own created contact or has access to the contact
     */
    public function scopeOnlyOwnContact($query)
    {
        $query->leftjoin('user_contact_access AS ucas', 'contacts.id', 'ucas.contact_id');
        $query->where(function ($q) {
            $user_id = auth()->user()->id;
            $q->where('contacts.created_by', $user_id)
                ->orWhere('ucas.user_id', $user_id);
        });

        return $query;
    }

    /**
     * Get all of the contacts's notes & documents.
     */
    public function documentsAndnote()
    {
        return $this->morphMany(\App\DocumentAndNote::class, 'notable');
    }

    /**
     * Return list of contact dropdown for a business
     *
     * @param $business_id int
     * @param $exclude_default = false (boolean)
     * @param $prepend_none = true (boolean)
     * @return array users
     */
    public static function contactDropdown($business_id, $exclude_default = false, $prepend_none = true, $append_id = true)
    {
        $query = Contact::where('business_id', $business_id)
            // ->where('type', '!=', 'lead')
            ->active();

        if ($exclude_default) {
            $query->where('is_default', 0);
        }

        if ($append_id) {
            // $query->select(
            //     DB::raw("IF(contacts.contact_id IS NULL OR contacts.contact_id='', name, CONCAT(name, ' - ', COALESCE(supplier_business_name, ''), '(', contacts.contact_id, ')')) AS supplier"),
            //     'contacts.id'
            // );
            $query->select([
                DB::raw("CONCAT(COALESCE(name, ''), ' - ', COALESCE(supplier_business_name, ''), '(', COALESCE(contacts.contact_id, ''), ')') AS supplier"),
                'contacts.id'
            ]);
        } else {
            $query->select([
                'contacts.id',
                DB::raw("CONCAT(name, COALESCE(CONCAT(' (', supplier_business_name, ')'), '')) AS supplier")
            ]);
        }

        if (auth()->check() && ! auth()->user()->can('supplier.view') && auth()->user()->can('supplier.view_own')) {
            $query->leftjoin('user_contact_access AS ucas', 'contacts.id', 'ucas.contact_id');
            $query->where(function ($q) {
                $user_id = auth()->user()->id;
                $q->where('contacts.created_by', $user_id)
                    ->orWhere('ucas.user_id', $user_id);
            });
        }

        $contacts = $query->pluck('supplier', 'contacts.id');

        //Prepend none
        if ($prepend_none) {
            $contacts = $contacts->prepend(__('lang_v1.none'), '');
        }
        // dd($contacts);

        return $contacts;
    }

    /**
     * Return list of suppliers dropdown for a business
     *
     * @param $business_id int
     * @param $prepend_none = true (boolean)
     * @return array users
     */
    public static function suppliersDropdown($business_id, $prepend_none = true, $append_id = true)
    {
        $all_contacts = Contact::where('contacts.business_id', $business_id)
            ->whereIn('contacts.type', ['supplier', 'both'])
            ->active()
            ->select([
                'contacts.id',
                'contacts.name',
                'contacts.supplier_business_name',
                'contacts.contact_id',
                'contacts.mobile',
                'contacts.email',
            ]);

        if (auth()->check() && ! auth()->user()->can('supplier.view') && auth()->user()->can('supplier.view_own')) {
            $all_contacts->onlyOwnContact();
        }

        $suppliers = $all_contacts->get()->mapWithKeys(function ($contact) use ($append_id) {
            return [$contact->id => self::supplierDisplayName($contact, $append_id)];
        });

        //Prepend none
        if ($prepend_none) {
            $suppliers = $suppliers->prepend(__('lang_v1.none'), '');
        }

        return $suppliers;
    }

    /**
     * Build a supplier label without allowing an incomplete contact record to
     * become an empty option in a dropdown or Select2 result.
     */
    public static function supplierDisplayName($contact, $append_id = true): string
    {
        $value = function ($key) use ($contact) {
            return trim((string) (is_array($contact) ? ($contact[$key] ?? '') : ($contact->{$key} ?? '')));
        };

        $name = $value('name');
        $businessName = $value('supplier_business_name');
        if ($businessName === '') {
            $businessName = $value('business_name');
        }
        $contactId = $value('contact_id');
        $mobile = $value('mobile');
        $email = $value('email');
        $id = is_array($contact) ? ($contact['id'] ?? '') : ($contact->id ?? '');
        $fallback = 'Supplier #'.trim((string) $id);

        if ($append_id) {
            $parts = $name !== '' ? [$name] : [];
            if ($businessName !== '' && ($name === '' || strcasecmp($name, $businessName) !== 0)) {
                $parts[] = $businessName;
            }
            $label = implode(' - ', $parts);

            if ($contactId !== '') {
                $label .= ($label !== '' ? ' ' : '').'('.$contactId.')';
            }
        } else {
            $label = $name !== '' ? $name : $businessName;
            if ($name !== '' && $businessName !== '' && strcasecmp($name, $businessName) !== 0) {
                $label .= ' ('.$businessName.')';
            }
        }

        if ($label === '') {
            $label = $contactId !== '' ? $contactId : ($mobile !== '' ? $mobile : $email);
        }

        return trim($label) !== '' ? trim($label) : $fallback;
    }

    /**
     * Return list of customers dropdown for a business
     *
     * @param $business_id int
     * @param $prepend_none = true (boolean)
     * @return array users
     */
    public static function customersDropdown($business_id, $prepend_none = true, $append_id = true, $collapseIdentity = false, ?int $preserveContactId = null)
    {
        $all_contacts = Contact::where('contacts.business_id', $business_id)
            ->whereIn('contacts.type', ['customer', 'both'])
            ->active()
            ->orderBy('contacts.id');

        $all_contacts->select([
            'contacts.id',
            'contacts.contact_id',
            'contacts.name',
            'contacts.prefix',
            'contacts.first_name',
            'contacts.middle_name',
            'contacts.last_name',
            'contacts.supplier_business_name',
            'contacts.mobile',
            'contacts.email',
        ]);

        if (auth()->check() && ! auth()->user()->can('customer.view') && auth()->user()->can('customer.view_own')) {
            $all_contacts->onlyOwnContact();
        }

        $contactRows = $all_contacts->get();
        if ($collapseIdentity) {
            $preferredIds = [];
            if ($preserveContactId !== null) {
                $selectedContact = $contactRows->firstWhere('id', $preserveContactId);
                if ($selectedContact) {
                    $identity = self::normalizedBusinessIdentityName($selectedContact->name, $selectedContact->supplier_business_name);
                    if ($identity !== '') {
                        $preferredIds[$identity] = (int) $selectedContact->id;
                    }
                }
            }

            if ($preferredIds !== []) {
                $contactRows = $contactRows->sortBy(function ($contact) use ($preferredIds) {
                    $identity = self::normalizedBusinessIdentityName($contact->name, $contact->supplier_business_name);

                    return [($preferredIds[$identity] ?? null) === (int) $contact->id ? 0 : 1, (int) $contact->id];
                })->values();
            }

            $seenIdentities = [];
            $contactRows = $contactRows->filter(function ($contact) use (&$seenIdentities) {
                $identity = self::normalizedBusinessIdentityName($contact->name, $contact->supplier_business_name);
                if ($identity === '') {
                    return true;
                }

                if (isset($seenIdentities[$identity])) {
                    return false;
                }

                $seenIdentities[$identity] = true;

                return true;
            });
        }

        $customers = $contactRows->mapWithKeys(function ($contact) use ($append_id) {
            return [$contact->id => self::formatCustomerDropdownLabel($contact, $append_id)];
        });

        //Prepend none
        if ($prepend_none) {
            $customers = $customers->prepend(__('lang_v1.none'), '');
        }

        return $customers;
    }

    public static function businessIdentityName(?string $name, ?string $supplierBusinessName): string
    {
        $businessName = trim((string) $supplierBusinessName);

        return $businessName !== '' ? $businessName : trim((string) $name);
    }

    public static function normalizedBusinessIdentityName(?string $name, ?string $supplierBusinessName): string
    {
        $identityName = self::businessIdentityName($name, $supplierBusinessName);

        return $identityName === '' ? '' : mb_strtolower($identityName, 'UTF-8');
    }

    protected static function formatCustomerDropdownLabel($contact, $append_id = true)
    {
        return self::customerDisplayName($contact, $append_id);
    }

    /**
     * Return a usable customer label even when legacy contact name fields are blank.
     *
     * Solar and other dropdowns can use this when building their own scoped lists.
     */
    public static function customerDisplayName($contact, $append_id = true): string
    {
        $value = function ($key) use ($contact) {
            return trim((string) (is_array($contact) ? ($contact[$key] ?? '') : ($contact->{$key} ?? '')));
        };

        $id = is_array($contact) ? ($contact['id'] ?? '') : ($contact->id ?? '');
        $contactId = $value('contact_id');
        $businessName = $value('supplier_business_name');
        $name = $value('full_name');
        if ($name === '') {
            $name = $value('name');
        }

        $parts = [];
        $seenParts = [];
        foreach ([$businessName, $name] as $part) {
            if ($part === '') {
                continue;
            }

            $normalizedPart = mb_strtolower($part, 'UTF-8');
            if (isset($seenParts[$normalizedPart])) {
                continue;
            }

            $seenParts[$normalizedPart] = true;
            $parts[] = $part;
        }
        $label = implode(' - ', $parts);

        if ($label === '') {
            foreach ([$contactId, $value('mobile'), $value('email')] as $fallback) {
                if ($fallback !== '') {
                    $label = $fallback;
                    break;
                }
            }
        }

        if ($label === '') {
            $label = 'Customer #' . trim((string) $id);
        }

        if ($append_id && $contactId !== '' && $label !== $contactId) {
            $label .= ' (' . $contactId . ')';
        }

        return $label;
    }

    /**
     * Return list of contact type.
     *
     * @param $prepend_all = false (boolean)
     * @return array
     */
    public static function typeDropdown($prepend_all = false)
    {
        $types = [];

        if ($prepend_all) {
            $types[''] = __('lang_v1.all');
        }

        $types['customer'] = __('report.customer');
        $types['supplier'] = __('report.supplier');
        $types['both'] = __('lang_v1.both_supplier_customer');

        return $types;
    }

    /**
     * Return list of contact type by permissions.
     *
     * @return array
     */
    public static function getContactTypes()
    {
        $types = [];
        if (auth()->check() && auth()->user()->can('supplier.create')) {
            $types['supplier'] = __('report.supplier');
        }
        if (auth()->check() && auth()->user()->can('customer.create')) {
            $types['customer'] = __('report.customer');
        }
        if (auth()->check() && auth()->user()->can('supplier.create') && auth()->user()->can('customer.create')) {
            $types['both'] = __('lang_v1.both_supplier_customer');
        }

        return $types;
    }

    public function getContactAddressAttribute()
    {
        $address_array = [];
        if (! empty($this->supplier_business_name)) {
            $address_array[] = $this->supplier_business_name;
        }
        if (! empty($this->name)) {
            $address_array[] = ! empty($this->supplier_business_name) ? '<br>' . $this->name : $this->name;
        }
        if (! empty($this->address_line_1)) {
            $address_array[] = '<br>' . $this->address_line_1;
        }
        if (! empty($this->address_line_2)) {
            $address_array[] = '<br>' . $this->address_line_2;
        }
        if (! empty($this->city)) {
            $address_array[] = '<br>' . $this->city;
        }
        if (! empty($this->state)) {
            $address_array[] = $this->state;
        }
        if (! empty($this->country)) {
            $address_array[] = $this->country;
        }
        if (! empty($this->land_mark)) {
            $address_array[] = $this->land_mark;
        }
        if (! empty($this->street_name)) {
            $address_array[] = $this->street_name;
        }
        if (! empty($this->building_number)) {
            $address_array[] = $this->building_number;
        }
        if (! empty($this->additional_number)) {
            $address_array[] = $this->additional_number;
        }

        $address = '';
        if (! empty($address_array)) {
            $address = implode(', ', $address_array);
        }
        if (! empty($this->zip_code)) {
            $address .= ',<br>' . $this->zip_code;
        }

        return $address;
    }

    public function getFullNameAttribute()
    {
        $name_array = [];
        if (! empty($this->prefix)) {
            $name_array[] = $this->prefix;
        }
        if (! empty($this->first_name)) {
            $name_array[] = $this->first_name;
        }
        if (! empty($this->middle_name)) {
            $name_array[] = $this->middle_name;
        }
        if (! empty($this->last_name)) {
            $name_array[] = $this->last_name;
        }

        return implode(' ', $name_array);
    }

    public function getFullNameWithBusinessAttribute()
    {
        $name_array = [];
        if (! empty($this->prefix)) {
            $name_array[] = $this->prefix;
        }
        if (! empty($this->first_name)) {
            $name_array[] = $this->first_name;
        }
        if (! empty($this->middle_name)) {
            $name_array[] = $this->middle_name;
        }
        if (! empty($this->last_name)) {
            $name_array[] = $this->last_name;
        }

        $full_name = implode(' ', $name_array);
        $business_name = ! empty($this->supplier_business_name) ? $this->supplier_business_name . ', ' : '';

        return $business_name . $full_name;
    }

    public function getContactAddressArrayAttribute()
    {
        $address_array = [];
        if (! empty($this->address_line_1)) {
            $address_array[] = $this->address_line_1;
        }
        if (! empty($this->address_line_2)) {
            $address_array[] = $this->address_line_2;
        }
        if (! empty($this->city)) {
            $address_array[] = $this->city;
        }
        if (! empty($this->state)) {
            $address_array[] = $this->state;
        }
        if (! empty($this->country)) {
            $address_array[] = $this->country;
        }
        if (! empty($this->zip_code)) {
            $address_array[] = $this->zip_code;
        }

        return $address_array;
    }

    /**
     * All user who have access to this contact
     * Applied only when selected_contacts is true for a user in
     * users table
     */
    public function userHavingAccess()
    {
        return $this->belongsToMany(\App\User::class, 'user_contact_access');
    }
}
