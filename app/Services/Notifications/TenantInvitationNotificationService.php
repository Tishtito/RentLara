<?php

namespace App\Services\Notifications;

use App\Enums\NotificationChannel;
use App\Events\NotificationQueued;
use App\Models\NotificationDelivery;
use App\Models\TenantAuthToken;
use App\Services\Tenants\TenantService;

/**
 * Tenant portal invitations on WhatsApp and SMS (the email is sent by SendTenantInvitation).
 * Records one notification_deliveries row per channel; NotificationSender sends it.
 */
class TenantInvitationNotificationService
{
    public const TYPE_TENANT_INVITATION = 'tenant_invitation';

    /** The channels an invitation goes out on besides email. */
    public const PHONE_CHANNELS = [NotificationChannel::WhatsApp, NotificationChannel::Sms];

    public function __construct(
        private TenantService $tenants,
        private NotificationChannels $channels,
    ) {}

    /**
     * Queue the invitation on each phone channel the landlord has connected and the tenant gets messages on.
     * The raw token is kept (encrypted) on the delivery for the link.
     *
     * @return list<NotificationDelivery>
     */
    public function queuePhone(TenantAuthToken $token, string $rawToken): array
    {
        $tenant = $token->tenant()->first();

        if (! $tenant) {
            return [];
        }

        $preferred = $this->tenants->notificationChannels($tenant);
        $created = [];

        foreach (self::PHONE_CHANNELS as $channel) {
            if (! in_array($channel->value, $preferred, true) || ! $this->channels->isConnected($channel)) {
                continue;
            }

            $recipient = NotificationChannels::recipient($tenant, $channel);

            $delivery = NotificationDelivery::create([
                'account_id' => $token->account_id,
                'tenant_id' => $tenant->id,
                'notifiable_type' => $token->getMorphClass(),
                'notifiable_id' => $token->id,
                'type' => self::TYPE_TENANT_INVITATION,
                'channel' => $channel,
                'recipient' => $recipient ?: '',
                'payload' => ['token' => $rawToken],
                'status' => $recipient ? 'queued' : 'failed',
                'error' => $recipient ? null : NotificationChannels::missingRecipient($channel),
            ]);

            if ($recipient) {
                NotificationQueued::dispatch($delivery);
            }

            $created[] = $delivery;
        }

        return $created;
    }
}
