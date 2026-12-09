<?php

namespace App\Services\Subscriptions;

use App\Data\SubscriptionData;
use App\Data\SubscriptionRenewalData;
use App\Events\SubscriptionRenewed;
use App\Models\Account;
use App\Models\AccountSubscription;
use App\Models\SubscriptionChange;
use App\Support\CurrentAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Landlords' subscriptions: each has its own price and dates, set by super admins. Every change is kept in subscription_changes. */
class SubscriptionService
{
    public function __construct(private CurrentAccount $context) {}

    public function for(int $accountId): ?AccountSubscription
    {
        return AccountSubscription::query()->where('account_id', $accountId)->first();
    }

    public function state(int $accountId): SubscriptionState
    {
        return SubscriptionState::of($this->for($accountId), $this->context->today($accountId));
    }

    /**
     * State of every account that has a subscription.
     *
     * @return Collection<int, SubscriptionState> account id → state
     */
    public function states(): Collection
    {
        return AccountSubscription::query()->whereHas('account')->with('account:id,timezone')->get()
            ->mapWithKeys(fn (AccountSubscription $s) => [$s->account_id => SubscriptionState::of($s, CarbonImmutable::now($s->account->timezone))]);
    }

    /** New landlord accounts start on a free trial. */
    public function startTrial(Account $account, ?int $createdBy = null): AccountSubscription
    {
        $today = $this->context->today($account->id);

        return $this->write(new SubscriptionData(
            accountId: $account->id,
            price: null,
            periodMonths: 1,
            startsOn: $today->toDateString(),
            endsOn: $today->addDays((int) config('subscription.trial_days'))->toDateString(),
            graceDays: (int) config('subscription.grace_days'),
            isTrial: true,
            createdBy: $createdBy,
        ), 'trial');
    }

    /** A new account that pays from today, with no trial. */
    public function startPaid(Account $account, string $price, int $months, ?int $createdBy = null): AccountSubscription
    {
        $today = $this->context->today($account->id);

        return $this->write(new SubscriptionData(
            accountId: $account->id,
            price: $price,
            periodMonths: $months,
            startsOn: $today->toDateString(),
            endsOn: SubscriptionState::periodEnd($today, $months)->toDateString(),
            graceDays: (int) config('subscription.grace_days'),
            createdBy: $createdBy,
        ), 'set');
    }

    /** Set up a subscription, or edit its price and dates. Sends no email. */
    public function save(SubscriptionData $data): AccountSubscription
    {
        if ($data->endsOn < $data->startsOn) {
            throw ValidationException::withMessages(['ends_on' => 'The end date must be on or after the start date.']);
        }

        return DB::transaction(function () use ($data) {
            Account::query()->lockForUpdate()->findOrFail($data->accountId);

            return $this->write($data, $this->for($data->accountId) ? 'edited' : 'set');
        });
    }

    /** The landlord paid for another period. The agreed price stays; `price` is what was paid this time. Emails them. */
    public function renew(SubscriptionRenewalData $data): AccountSubscription
    {
        return DB::transaction(function () use ($data) {
            Account::query()->lockForUpdate()->findOrFail($data->accountId);
            $subscription = $this->for($data->accountId);

            if (! $subscription) {
                throw ValidationException::withMessages(['subscription' => 'Set up this landlord\'s subscription first.']);
            }
            if ($subscription->ends_on->toDateString() !== $data->expectedEndsOn) {
                throw ValidationException::withMessages(['expected_ends_on' => 'This subscription was just renewed or edited. Check the new dates first.']);
            }
            if ($data->endsOn < $data->startsOn) {
                throw ValidationException::withMessages(['ends_on' => 'The end date must be on or after the start date.']);
            }
            if ($data->endsOn <= $data->expectedEndsOn) {
                throw ValidationException::withMessages(['ends_on' => 'A renewal must end after '.$subscription->ends_on->format('j M Y').'. To shorten it, use Edit.']);
            }

            $subscription->forceFill([
                'price' => $subscription->price ?? $data->price,
                'starts_on' => $data->startsOn,
                'ends_on' => $data->endsOn,
                'is_trial' => false,
            ])->save();

            $change = $this->record($data->accountId, 'renewed', $data->price, $data->startsOn, $data->endsOn, $data->createdBy, $data->note, $data->reference);
            SubscriptionRenewed::dispatch($change);

            return $subscription;
        });
    }

    /** Back to "not set": the landlord is no longer limited. The history stays. */
    public function remove(int $accountId, ?int $removedBy = null): void
    {
        DB::transaction(function () use ($accountId, $removedBy) {
            Account::query()->lockForUpdate()->findOrFail($accountId);

            if ($subscription = $this->for($accountId)) {
                $this->record($accountId, 'removed', $subscription->price, $subscription->starts_on->toDateString(), $subscription->ends_on->toDateString(), $removedBy);
                $subscription->delete();
            }
        });
    }

    /**
     * The next renewal, pre-filled: from the day after it ends, or today once the landlord is view only.
     *
     * @return array{starts_on: string, ends_on: string}
     */
    public function nextPeriod(AccountSubscription $subscription): array
    {
        $today = $this->context->today($subscription->account_id);
        $start = SubscriptionState::of($subscription, $today)->hasEnded() ? $today : $subscription->ends_on->addDay();

        return ['starts_on' => $start->toDateString(), 'ends_on' => SubscriptionState::periodEnd($start, $subscription->period_months)->toDateString()];
    }

    /** @return Collection<int, SubscriptionChange> newest first */
    public function history(int $accountId, ?string $type = null): Collection
    {
        return SubscriptionChange::query()->with('createdBy:id,name')->where('account_id', $accountId)
            ->when($type, fn ($q) => $q->where('type', $type))
            ->latest('id')->limit(50)->get();
    }

    private function write(SubscriptionData $data, string $type): AccountSubscription
    {
        $subscription = AccountSubscription::query()->updateOrCreate(['account_id' => $data->accountId], [
            'price' => $data->price,
            'period_months' => $data->periodMonths,
            'starts_on' => $data->startsOn,
            'ends_on' => $data->endsOn,
            'grace_days' => $data->graceDays,
            'is_trial' => $data->isTrial,
        ]);
        $this->record($data->accountId, $type, $data->price, $data->startsOn, $data->endsOn, $data->createdBy, $data->note);

        return $subscription;
    }

    private function record(int $accountId, string $type, ?string $price, string $startsOn, string $endsOn, ?int $by, ?string $note = null, ?string $reference = null): SubscriptionChange
    {
        return SubscriptionChange::query()->create([
            'account_id' => $accountId, 'type' => $type, 'price' => $price, 'starts_on' => $startsOn, 'ends_on' => $endsOn,
            'reference' => $reference, 'note' => $note, 'created_by' => $by,
        ]);
    }
}
