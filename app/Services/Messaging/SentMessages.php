<?php

namespace App\Services\Messaging;

use App\Enums\NotificationChannel;
use App\Models\NotificationDelivery;
use App\Models\SentMessage;

/** Counts every message that goes out to a tenant, resends included (current account). */
class SentMessages
{
    private const RANK = ['sent' => 0, 'failed' => 1, 'delivered' => 2];

    public function recordDelivery(NotificationDelivery $delivery): void
    {
        SentMessage::query()->create([
            'account_id' => $delivery->account_id,
            'notification_delivery_id' => $delivery->id,
            'channel' => $delivery->channel->value,
            'type' => $delivery->type,
            'provider_message_id' => $delivery->provider_message_id,
            'sent_at' => $delivery->sent_at,
        ]);
    }

    /**
     * An email sent without a delivery row (invitations, password resets). Never throws: the email has gone,
     * and failing the queued listener would send it again.
     */
    public function recordEmail(int $accountId, string $type): void
    {
        rescue(fn () => SentMessage::query()->create([
            'account_id' => $accountId,
            'channel' => NotificationChannel::Email->value,
            'type' => $type,
            'sent_at' => now(),
        ]));
    }

    /** A Meta webhook status: how far it got, and whether Meta charges for it (`pricing`). */
    public function applyWhatsAppStatus(array $status): void
    {
        $message = empty($status['id']) ? null : SentMessage::query()
            ->where('channel', NotificationChannel::WhatsApp->value)
            ->where('provider_message_id', $status['id'])
            ->first();

        if (! $message) {
            return;
        }

        $new = match ($status['status'] ?? null) {
            'delivered', 'read' => 'delivered',
            'failed' => 'failed',
            default => 'sent',
        };

        if (self::RANK[$new] > self::RANK[$message->status]) {
            $message->status = $new;
        }

        $pricing = $status['pricing'] ?? [];
        if (is_bool($pricing['billable'] ?? null)) {
            $message->billable = $pricing['billable'];
        }
        if (is_string($pricing['category'] ?? null)) {
            $message->price_category = mb_substr(strtolower($pricing['category']), 0, 40);
        }

        $message->save();
    }
}
