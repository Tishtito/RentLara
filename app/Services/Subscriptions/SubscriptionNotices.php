<?php

namespace App\Services\Subscriptions;

use App\Enums\SystemRole;
use App\Events\SubscriptionNoticeQueued;
use App\Mail\SubscriptionMail;
use App\Models\AccountSubscription;
use App\Models\SubscriptionChange;
use App\Models\SubscriptionNotice;
use App\Services\Notifications\DeliveryError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Subscription emails to landlords: ending, ended and renewed. One subscription_notices row each, never sent twice. */
class SubscriptionNotices
{
    public function __construct(private SubscriptionService $subscriptions) {}

    /** Queue today's email for every subscription that's ending or has ended (daily job; safe to repeat). */
    public function queueDue(): void
    {
        $subscriptions = AccountSubscription::query()
            ->whereHas('account', fn ($q) => $q->where('status', 'active'))
            ->with('account:id,timezone')->get();

        foreach ($subscriptions as $subscription) {
            $state = SubscriptionState::of($subscription, CarbonImmutable::now($subscription->account->timezone));
            $type = $state->noticeType();

            if (! $type) {
                continue;
            }

            try {
                // The view-only day moves with the grace days too, so it's part of that key.
                $date = ($type === 'view_only' ? $state->viewOnlyFrom : $state->endsOn)->toDateString();
                $this->queue($subscription->account_id, $type, $state->endsOn->toDateString(), "{$subscription->account_id}:{$type}:{$date}");
            } catch (Throwable $e) {
                report($e); // one landlord's problem never stops the others
            }
        }
    }

    public function queueRenewed(SubscriptionChange $change): void
    {
        $this->queue($change->account_id, 'renewed', $change->ends_on->toDateString(), "{$change->account_id}:renewed:{$change->id}", $change->id);
    }

    /**
     * Email a notice to everyone it's for. Throws when any address failed, so the queue tries again (only the ones left).
     */
    public function deliver(int $noticeId): void
    {
        $notice = SubscriptionNotice::query()->with(['account', 'change'])->find($noticeId);

        if (! $notice || ! $notice->account || in_array($notice->status, ['sent', 'skipped'], true)) {
            return;
        }
        if ($this->isOutdated($notice)) {
            $notice->forceFill(['status' => 'skipped', 'error' => null])->save();

            return;
        }

        $to = $this->recipients($notice->account_id, $notice->account->email);
        if ($to->isEmpty()) {
            $notice->forceFill(['status' => 'failed', 'error' => 'This account has no email address.'])->save();

            return;
        }

        $mail = fn () => new SubscriptionMail($notice, $this->subscriptions->for($notice->account_id));
        $failure = null;

        foreach ($to->diff($notice->sent_to ?? []) as $email) {
            try {
                Mail::to($email)->send($mail());
                $notice->forceFill(['sent_to' => [...($notice->sent_to ?? []), $email]])->save();
            } catch (Throwable $e) {
                $failure = $e;
            }
        }

        if ($failure) {
            $error = DeliveryError::from($failure);
            $notice->forceFill(['status' => 'failed', 'error' => DeliveryError::redact($error->internal ?? $error->message)])->save();

            throw $failure;
        }

        $notice->forceFill(['status' => 'sent', 'error' => null, 'sent_at' => now()])->save();
    }

    /** Send a notice again: a failed one only to whoever didn't get it, a sent one to everyone. */
    public function resend(int $accountId, int $noticeId): void
    {
        DB::transaction(function () use ($accountId, $noticeId) {
            $notice = SubscriptionNotice::query()->where('account_id', $accountId)->lockForUpdate()->findOrFail($noticeId);

            if ($notice->status === 'queued') {
                throw ValidationException::withMessages(['notice' => 'This email is already on its way.']);
            }
            if ($this->isOutdated($notice)) {
                throw ValidationException::withMessages(['notice' => 'The subscription has changed since, so this email would be wrong.']);
            }

            $notice->forceFill([
                'sent_to' => $notice->status === 'sent' ? [] : $notice->sent_to,
                'status' => 'queued', 'error' => null,
            ])->save();
            SubscriptionNoticeQueued::dispatch($notice->id);
        });
    }

    /** @return Collection<int, SubscriptionNotice> newest first */
    public function latest(int $accountId): Collection
    {
        return SubscriptionNotice::query()->where('account_id', $accountId)->latest('id')->limit(20)->get();
    }

    private function queue(int $accountId, string $type, string $endsOn, string $key, ?int $changeId = null): void
    {
        $notice = SubscriptionNotice::query()->firstOrCreate(
            ['dedupe_key' => $key],
            ['account_id' => $accountId, 'change_id' => $changeId, 'type' => $type, 'ends_on' => $endsOn, 'status' => 'queued'],
        );

        if ($notice->wasRecentlyCreated) {
            SubscriptionNoticeQueued::dispatch($notice->id);
        }
    }

    /** An ending notice whose end date no longer holds (renewed, edited or removed since), or whose day has passed. */
    private function isOutdated(SubscriptionNotice $notice): bool
    {
        if ($notice->type === 'renewed') {
            return false;
        }

        $state = $this->subscriptions->state($notice->account_id);

        return $state->endsOn?->toDateString() !== $notice->ends_on->toDateString() || $state->noticeType() !== $notice->type;
    }

    /** @return Collection<int, string> the account's email and every active Owner's, each once */
    private function recipients(int $accountId, ?string $accountEmail): Collection
    {
        $owners = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->join('users', 'users.id', '=', 'model_has_roles.model_id')
            ->where('roles.name', SystemRole::Owner->value)->whereNull('roles.account_id')
            ->where('model_has_roles.model_type', 'user')->where('model_has_roles.account_id', $accountId)
            ->where('users.status', 'active')->whereNull('users.deleted_at')
            ->orderBy('users.id')->pluck('users.email');

        return collect([$accountEmail, ...$owners])->filter()->map(fn (string $e) => mb_strtolower(trim($e)))->unique()->values();
    }
}
