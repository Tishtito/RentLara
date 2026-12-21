<?php

namespace App\Services\Notifications;

use App\Enums\NotificationChannel;
use App\Models\Tenant;
use App\Services\Messaging\Senders;
use App\Services\Tenants\TenantService;

/** Which channels a tenant's messages (bills, receipts) go out on, and to which address. */
class NotificationChannels
{
    /** Channels with a working sender. */
    public const SUPPORTED = [NotificationChannel::Email, NotificationChannel::WhatsApp, NotificationChannel::Sms];

    public function __construct(
        private TenantService $tenants,
        private Senders $senders,
    ) {}

    /**
     * The tenant's preferred channels that can be sent today. WhatsApp / SMS only when the landlord has a sender
     * (their own or Rentflow's default, and not turned off; see Senders); otherwise the tenant just gets the email.
     *
     * @return list<NotificationChannel>
     */
    public function for(Tenant $tenant): array
    {
        $preferred = $this->tenants->notificationChannels($tenant);

        return array_values(array_filter(
            self::SUPPORTED,
            fn (NotificationChannel $channel) => in_array($channel->value, $preferred, true)
                && $this->isConnected($channel),
        ));
    }

    /** Email always works; WhatsApp and SMS need a sender (own or Rentflow's default, not turned off). */
    public function isConnected(NotificationChannel $channel): bool
    {
        return $channel === NotificationChannel::Email || $this->senders->isActive($channel);
    }

    /** Why a channel can't be used now (not connected, turned off by the landlord or by Rentflow), for the landlord. */
    public function unavailableReason(NotificationChannel $channel): string
    {
        return $channel === NotificationChannel::Email ? '' : (string) $this->senders->unavailableReason($channel);
    }

    /** Email address or phone number; null / empty when the tenant has none. */
    public static function recipient(Tenant $tenant, NotificationChannel $channel): ?string
    {
        return match ($channel) {
            NotificationChannel::Email => $tenant->email,
            NotificationChannel::Sms => $tenant->routeNotificationForSms(),
            NotificationChannel::WhatsApp => $tenant->routeNotificationForWhatsapp(),
        };
    }

    /** Why a delivery couldn't be attempted (no address). */
    public static function missingRecipient(NotificationChannel $channel): string
    {
        return $channel === NotificationChannel::Email ? 'Tenant has no email address.' : 'Tenant has no phone number.';
    }
}
