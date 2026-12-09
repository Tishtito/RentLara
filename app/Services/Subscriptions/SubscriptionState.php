<?php

namespace App\Services\Subscriptions;

use App\Models\AccountSubscription;
use Carbon\CarbonImmutable;

/**
 * Where a landlord's subscription stands on a day (in the landlord's time zone). The only place with the date rules:
 *
 *   up to and including ends_on          → trial / active (full access)
 *   the next grace_days days             → grace (full access)
 *   after that                           → ended (view only)
 *   no subscription                      → none (full access)
 */
final readonly class SubscriptionState
{
    public const STATES = ['none', 'trial', 'active', 'grace', 'ended'];

    private function __construct(
        public string $state,
        public ?CarbonImmutable $endsOn = null,
        public ?CarbonImmutable $viewOnlyFrom = null,
        public ?int $daysLeft = null,
    ) {}

    public static function of(?AccountSubscription $subscription, CarbonImmutable $today): self
    {
        if (! $subscription) {
            return new self('none');
        }

        // Plain calendar dates, all in UTC, so time zones can't shift the day count.
        $today = self::date($today->toDateString());
        $endsOn = self::date($subscription->ends_on->toDateString());
        $viewOnlyFrom = $endsOn->addDays($subscription->grace_days + 1);

        return new self(
            state: match (true) {
                $today->gte($viewOnlyFrom) => 'ended',
                $today->gt($endsOn) => 'grace',
                $subscription->is_trial => 'trial',
                default => 'active',
            },
            endsOn: $endsOn,
            viewOnlyFrom: $viewOnlyFrom,
            daysLeft: (int) $today->diffInDays($endsOn),
        );
    }

    /** Last day of a period of whole months: 1 Jan + 1 month → 31 Jan. (Mirrored in @rentflow/core subscriptions.ts.) */
    public static function periodEnd(CarbonImmutable $start, int $months): CarbonImmutable
    {
        return $start->addMonthsNoOverflow($months)->subDay();
    }

    public function hasEnded(): bool
    {
        return $this->state === 'ended';
    }

    /** Still running, but within the first reminder. */
    public function isEndingSoon(): bool
    {
        return in_array($this->state, ['trial', 'active'], true) && $this->daysLeft <= max(config('subscription.reminder_days'));
    }

    /** The email this day calls for: the closest reminder, so days the server missed are never caught up one by one. */
    public function noticeType(): ?string
    {
        return match (true) {
            $this->state === 'none' => null,
            $this->state === 'ended' => 'view_only',
            $this->state === 'grace' => 'grace',
            $this->daysLeft === 0 => 'ends_today',
            default => ($days = collect(config('subscription.reminder_days'))->filter(fn (int $d) => $d >= $this->daysLeft)->min()) ? "ending_{$days}" : null,
        };
    }

    /** @return array{state: string, ends_on: string|null, view_only_from: string|null, days_left: int|null, ending_soon: bool} */
    public function toArray(): array
    {
        return [
            /** none (not limited), trial, active, grace (ended, still full access) or ended (view only). */
            'state' => $this->state,
            'ends_on' => $this->endsOn?->toDateString(),
            'view_only_from' => $this->viewOnlyFrom?->toDateString(),
            'days_left' => $this->daysLeft,
            'ending_soon' => $this->isEndingSoon(),
        ];
    }

    private static function date(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, 'UTC');
    }
}
