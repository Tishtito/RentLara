<?php

namespace App\Services\Billing;

use DateTimeImmutable;

/** Move-in or gap rent: BillingCalendar::moveInRent() or ::gapRent(). Money in integer cents. */
final class MoveInRent
{
    public function __construct(
        public readonly DateTimeImmutable $periodStart,   // move-in date
        public readonly DateTimeImmutable $periodEnd,     // day before the first billing date
        public readonly int $days,                        // days covered (30 when moving in on the billing day)
        public readonly int $amountCents,                 // rent charged on the move-in bill
        public readonly int $monthlyRentCents,
        public readonly bool $fullMonth,                  // a full month's rent: moved in on the billing day, or chosen
        public readonly DateTimeImmutable $firstBillingDate,
        public readonly bool $fullMonthChosen = false,    // full month charged for part of a month
    ) {}

    /** Daily rate shown on the bill line (monthly rent ÷ 30), rounded to the cent. */
    public function dailyRateCents(): int
    {
        return (int) round($this->monthlyRentCents / BillingCalendar::PRORATION_DAYS);
    }

    /** "Rent 20 Oct – 4 Nov (16 of 30 days)", or "(full month)" when that was chosen. */
    public function description(): string
    {
        $range = $this->periodStart->format('j M').' – '.$this->periodEnd->format('j M');

        if ($this->fullMonthChosen) {
            return "Rent {$range} (full month)";
        }

        return $this->fullMonth
            ? "Rent {$range}"
            : "Rent {$range} ({$this->days} of ".BillingCalendar::PRORATION_DAYS.' days)';
    }
}
