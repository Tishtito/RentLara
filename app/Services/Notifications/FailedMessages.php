<?php

namespace App\Services\Notifications;

use App\Enums\InvoiceStatus;
use App\Enums\NotificationChannel;
use App\Enums\PaymentStatus;
use App\Enums\TenantStatus;
use App\Events\NotificationQueued;
use App\Models\Invoice;
use App\Models\NotificationDelivery;
use App\Models\Payment;
use App\Models\TenantAuthToken;
use App\Models\User;
use App\Services\Messaging\Senders;
use App\Services\Properties\Visibility;
use App\Services\Tenants\TenantAuthTokenService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The landlord's failed messages (bills, receipts, WhatsApp / SMS invitations) that still need attention: list, resend to
 * the tenant's current email / phone, dismiss. One leaves the list when it's sent, dismissed, replaced by a newer
 * message for the same thing on the same channel, or no longer wanted (bill void, invitation accepted).
 */
class FailedMessages
{
    public function __construct(
        private Visibility $visibility,
        private Senders $senders,
        private TenantAuthTokenService $tokens,
    ) {}

    /** @param  array{search?: string|null, channel?: string|null}  $filters */
    public function list(User $user, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return $this->withDetails($this->waiting($user))
            ->when($filters['channel'] ?? null, fn (Builder $q, $c) => $q->where('channel', $c))
            ->when($search !== '', function (Builder $q) use ($search) {
                foreach (preg_split('/\s+/', $search) as $word) {
                    $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $word).'%';
                    $q->whereHas('tenant', fn (Builder $t) => $t->where(fn (Builder $w) => $w
                        ->where('first_name', 'like', $term)
                        ->orWhere('last_name', 'like', $term)
                        ->orWhereHas('leases.unit', fn (Builder $u) => $u->where('unit_number', 'like', $term))));
                }
            })
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate($perPage);
    }

    public function count(User $user): int
    {
        return $this->waiting($user)->count();
    }

    /** Any message (sent or not) about a property this login may see, or 404. */
    public function find(User $user, int $id): NotificationDelivery
    {
        return $this->withDetails($this->visible($user))->findOrFail($id);
    }

    /**
     * Why this can't be resent (and what to fix), or null when it can.
     *
     * @return array{reason: string, message: string}|null reason: status | void | invitation | whatsapp | sms | contact
     */
    public function blocked(NotificationDelivery $delivery): ?array
    {
        $delivery->loadMissing(['notifiable', 'tenant']);
        $invitation = $delivery->type === TenantInvitationNotificationService::TYPE_TENANT_INVITATION;

        return match (true) {
            $delivery->status !== 'failed' => ['reason' => 'status', 'message' => 'This message is already sent or on its way.'],
            $delivery->notifiable instanceof Invoice && $delivery->notifiable->isVoid() => ['reason' => 'void', 'message' => 'This bill was voided, so it can\'t be sent.'],
            $invitation && ! $this->tokens->findValid($delivery->payload['token'] ?? '', TenantAuthToken::PURPOSE_INVITATION) => ['reason' => 'invitation', 'message' => 'This invitation link has expired or was already used. Send a new invitation.'],
            $delivery->channel !== NotificationChannel::Email && ! $this->senders->isActive($delivery->channel) => ['reason' => $delivery->channel->value, 'message' => $this->senders->unavailableReason($delivery->channel)],
            ! $this->recipient($delivery) => ['reason' => 'contact', 'message' => NotificationChannels::missingRecipient($delivery->channel).' Add it first.'],
            default => null,
        };
    }

    /** The tenant's address on this channel now (it may have been corrected since). */
    public function recipient(NotificationDelivery $delivery): ?string
    {
        return $delivery->tenant ? (NotificationChannels::recipient($delivery->tenant, $delivery->channel) ?: null) : null;
    }

    /** @throws ValidationException it can't be resent */
    public function resend(int $deliveryId): void
    {
        DB::transaction(function () use ($deliveryId) {
            // Locked, so a double click sends once: the second finds it queued.
            $delivery = NotificationDelivery::query()->lockForUpdate()->findOrFail($deliveryId);

            if ($blocked = $this->blocked($delivery)) {
                throw ValidationException::withMessages(['message' => $blocked['message']]);
            }

            $delivery->forceFill([
                'recipient' => $this->recipient($delivery),
                'status' => 'queued',
                'error' => null,
                'provider_message_id' => null, // a late webhook about the old try must not touch this one
                'dismissed_at' => null,
                'dismissed_by' => null,
            ])->save();

            NotificationQueued::dispatch($delivery);
        });
    }

    /** Resend everything on the list that can be; the rest stay on it. */
    public function resendAll(User $user): void
    {
        foreach ($this->waiting($user)->get() as $delivery) {
            try {
                $this->resend($delivery->id);
            } catch (ValidationException) {
                // plan() already told the landlord why
            }
        }
    }

    /**
     * What resendAll() will do, for the "sent" alert: how many go out per channel, and the skipped ones with the reason.
     *
     * @return list<array{channel: string, to: null, count: int, sending: bool, note: ?string}>
     */
    public function plan(User $user): array
    {
        return $this->waiting($user)->get()
            ->groupBy(fn (NotificationDelivery $d) => $d->channel->value.'|'.($this->blocked($d)['message'] ?? ''))
            ->map(function ($group, string $key) {
                [$channel, $note] = explode('|', $key, 2);
                $n = $group->count();

                return ['channel' => $channel, 'to' => null, 'count' => $n, 'sending' => $note === '', 'note' => $note === '' ? null : ($n > 1 ? "({$n}) {$note}" : $note)];
            })
            ->sortByDesc('sending')->values()->all();
    }

    /** @throws ValidationException not a failed message */
    public function dismiss(int $deliveryId, ?int $userId): void
    {
        $delivery = NotificationDelivery::query()->findOrFail($deliveryId);

        if ($delivery->status !== 'failed') {
            throw ValidationException::withMessages(['message' => 'Only failed messages can be dismissed.']);
        }

        $this->mark($delivery, ['dismissed_at' => now(), 'dismissed_by' => $userId]);
    }

    public function restore(int $deliveryId): void
    {
        $this->mark(NotificationDelivery::query()->findOrFail($deliveryId), ['dismissed_at' => null, 'dismissed_by' => null]);
    }

    /** Without touching updated_at, which is when it failed. */
    private function mark(NotificationDelivery $delivery, array $values): void
    {
        $delivery->timestamps = false;
        $delivery->forceFill($values)->save();
    }

    /** @return Builder<NotificationDelivery> */
    private function visible(User $user, bool $wantedOnly = false): Builder
    {
        $units = fn (Builder $u) => $this->visibility->scopeProperty($u, $user);

        return NotificationDelivery::query()->whereHasMorph('notifiable', [Invoice::class, Payment::class, TenantAuthToken::class], fn (Builder $q, string $type) => match ($type) {
            Invoice::class => $q->whereHas('unit', $units)->when($wantedOnly, fn ($i) => $i->where('status', '!=', InvoiceStatus::Void)),
            Payment::class => $q->whereHas('lease.unit', $units)->when($wantedOnly, fn ($p) => $p->where('status', PaymentStatus::Confirmed)),
            TenantAuthToken::class => $q->whereHas('tenant', fn (Builder $t) => $t->whereHas('leases.unit', $units)->when($wantedOnly, fn ($w) => $w->where('status', TenantStatus::Invited))),
        });
    }

    /** @return Builder<NotificationDelivery> */
    private function waiting(User $user): Builder
    {
        $invitation = TenantInvitationNotificationService::TYPE_TENANT_INVITATION;

        return $this->visible($user, wantedOnly: true)
            ->where('notification_deliveries.status', 'failed')
            ->whereNull('notification_deliveries.dismissed_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('notification_deliveries as newer')
                ->whereColumn('newer.id', '>', 'notification_deliveries.id')
                ->whereColumn('newer.channel', 'notification_deliveries.channel')
                ->where(fn ($w) => $w
                    ->where(fn ($same) => $same
                        ->whereColumn('newer.notifiable_type', 'notification_deliveries.notifiable_type')
                        ->whereColumn('newer.notifiable_id', 'notification_deliveries.notifiable_id'))
                    // Every invitation has its own link, so compare those by tenant.
                    ->orWhere(fn ($inv) => $inv
                        ->whereColumn('newer.tenant_id', 'notification_deliveries.tenant_id')
                        ->where('newer.type', $invitation)
                        ->where('notification_deliveries.type', $invitation))));
    }

    private function withDetails(Builder $query): Builder
    {
        return $query->with([
            'tenant.activeLease.unit.property:id,name',
            'latestAttempt',
            'notifiable' => fn (MorphTo $m) => $m->morphWith([
                Invoice::class => ['unit.property:id,name'],
                Payment::class => ['lease.unit.property:id,name'],
            ]),
        ]);
    }
}
