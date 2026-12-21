<?php

namespace App\Services\Notifications;

use App\Enums\NotificationChannel;
use App\Models\Tenant;
use App\Services\Tenants\TenantService;

/**
 * What a send action will deliver, per channel, for the admin screens' "sent" alert. Read-only and
 * follows the same rules as the senders, so the alert matches what is queued. Sending itself is
 * queued, so `sending: true` means "on its way", not "delivered".
 *
 * Each line: ['channel' => 'email'|'whatsapp'|'sms', 'to' => ?string, 'sending' => bool, 'note' => ?string]
 */
class MessagePlan
{
    public function __construct(
        private TenantService $tenants,
        private NotificationChannels $channels,
    ) {}

    /**
     * Bills and receipts: the tenant's usual channels, or the `$channels` the landlord picked.
     *
     * @param  list<string>|null  $channels
     * @return list<array{channel: string, to: ?string, sending: bool, note: ?string}>
     */
    public function forTenant(Tenant $tenant, ?array $channels = null): array
    {
        $wanted = $channels ?? $this->tenants->notificationChannels($tenant);
        $lines = [];

        foreach (NotificationChannels::SUPPORTED as $channel) {
            if (in_array($channel->value, $wanted, true)) {
                $lines[] = $this->line($tenant, $channel);
            } elseif ($channels === null) {
                $lines[] = self::skipped($channel, "The tenant doesn't get {$this->label($channel)} messages.");
            }
        }

        return $lines;
    }

    /**
     * Portal invitations: always by email (an email is required to invite), plus WhatsApp and SMS on the
     * same rules as TenantInvitationNotificationService::queuePhone.
     *
     * @return list<array{channel: string, to: ?string, sending: bool, note: ?string}>
     */
    public function forInvitation(Tenant $tenant): array
    {
        $preferred = $this->tenants->notificationChannels($tenant);
        $lines = [$this->line($tenant, NotificationChannel::Email)];

        foreach (TenantInvitationNotificationService::PHONE_CHANNELS as $channel) {
            $lines[] = in_array($channel->value, $preferred, true)
                ? $this->line($tenant, $channel)
                : self::skipped($channel, "The tenant doesn't get {$this->label($channel)} messages.");
        }

        return $lines;
    }

    /**
     * Tenant password reset links: by email only (WhatsApp has no reset template yet).
     *
     * @return list<array{channel: string, to: ?string, sending: bool, note: ?string}>
     */
    public function forPasswordReset(Tenant $tenant): array
    {
        return [$this->line($tenant, NotificationChannel::Email)];
    }

    /** One planned delivery (an existing delivery being resent, e.g. on the platform screen). */
    public static function sending(NotificationChannel|string $channel, ?string $to): array
    {
        return ['channel' => $channel instanceof NotificationChannel ? $channel->value : $channel, 'to' => $to, 'sending' => true, 'note' => null];
    }

    private function line(Tenant $tenant, NotificationChannel $channel): array
    {
        if (! $this->channels->isConnected($channel)) {
            return self::skipped($channel, $this->channels->unavailableReason($channel));
        }

        $to = NotificationChannels::recipient($tenant, $channel);

        return $to ? self::sending($channel, $to) : self::skipped($channel, NotificationChannels::missingRecipient($channel));
    }

    private static function skipped(NotificationChannel $channel, string $note): array
    {
        return ['channel' => $channel->value, 'to' => null, 'sending' => false, 'note' => $note];
    }

    private function label(NotificationChannel $channel): string
    {
        return match ($channel) {
            NotificationChannel::WhatsApp => 'WhatsApp',
            NotificationChannel::Sms => 'SMS',
            NotificationChannel::Email => 'email',
        };
    }
}
