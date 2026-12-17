<?php

namespace App\Data;

/** A property to create, or (with $propertyId) the new details of an existing one. */
final readonly class PropertyData
{
    public function __construct(
        public string $name,
        public ?string $code = null,
        public ?string $address = null,
        public ?string $town = null,
        public ?string $county = null,
        public ?int $caretakerId = null,
        public string $status = 'active',
        public ?string $notes = null,
        public ?int $propertyId = null,
        /** 1–28, or null = the account's billing day. */
        public ?int $billingDay = null,
        /** @var array<string, mixed>|null how tenants pay (App\Support\PaymentInstructions) */
        public ?array $paymentDetails = null,
    ) {}

    /** @return array<string, mixed> */
    public function attributes(): array
    {
        return [
            'name' => $this->name,
            'code' => $this->code,
            'address' => $this->address,
            'town' => $this->town,
            'county' => $this->county,
            'caretaker_id' => $this->caretakerId,
            'status' => $this->status,
            'notes' => $this->notes,
            'billing_day' => $this->billingDay,
            'payment_details' => $this->paymentDetails,
        ];
    }
}
