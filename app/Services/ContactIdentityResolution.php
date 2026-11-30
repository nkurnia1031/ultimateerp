<?php

namespace App\Services;

use App\Contact;

class ContactIdentityResolution
{
    public Contact $contact;

    public bool $created;

    public array $conflicts;

    public array $filledFields;

    public array $previousValues;

    public array $currentValues;

    public function __construct(
        Contact $contact,
        bool $created,
        array $conflicts = [],
        array $filledFields = [],
        array $previousValues = [],
        array $currentValues = []
    )
    {
        $this->contact = $contact;
        $this->created = $created;
        $this->conflicts = $conflicts;
        $this->filledFields = $filledFields;
        $this->previousValues = $previousValues;
        $this->currentValues = $currentValues;
    }
}
