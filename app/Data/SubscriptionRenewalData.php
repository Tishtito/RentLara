<?php

namespace App\Data;

/** A renewal. `expectedEndsOn` is the end date the super admin saw, so the same renewal can't go through twice. */
final readonly class SubscriptionRenewalData
{
    public function __construct(
        public int $accountId,
        public string $price,
        public string $startsOn,
        public string $endsOn,
        public string $expectedEndsOn,
        public ?string $reference = null,
        public ?string $note = null,
        public ?int $createdBy = null,
    ) {}
}
