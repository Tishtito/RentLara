<?php

namespace App\Data;

/** A landlord's price and dates, set by a super admin. */
final readonly class SubscriptionData
{
    public function __construct(
        public int $accountId,
        public ?string $price,
        public int $periodMonths,
        public string $startsOn,
        public string $endsOn,
        public int $graceDays,
        public bool $isTrial = false,
        public ?string $note = null,
        public ?int $createdBy = null,
    ) {}
}
