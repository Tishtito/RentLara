<?php

namespace App\Data;

/** A landlord account created by a platform admin; the owner gets a "set up your login" email. */
final readonly class CreateAccountData
{
    public function __construct(
        public string $businessName,
        public ?string $email,
        public ?string $phone,
        public string $ownerName,
        public string $ownerEmail,
        public ?string $ownerPhone,
        // Both set: the account pays from today. Otherwise it starts on a free trial.
        public ?string $subscriptionPrice = null,
        public ?int $subscriptionMonths = null,
        public ?int $createdBy = null,
    ) {}
}
