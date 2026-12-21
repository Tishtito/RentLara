<?php

namespace App\Services\Messaging;

use App\Enums\NotificationChannel;
use App\Models\NotificationDelivery;
use App\Models\SentMessage;
use App\Services\Notifications\NotificationDeliveryService;

/** Counts every message that goes out to a tenant, resends included (current account). */
class SentMessages
{
    private const RANK = ['sent' => 0, 'failed' => 1, 'delivered' => 2];

    /**
     * @param  array{cost: string, currency: ?string}|null  $cost  what the provider charged (SMS)
     * @param  bool  $viaDefault  sent through Rentflow's default number / account (Rentflow pays)
     */
    public function recordDelivery(NotificationDelivery $delivery, ?array $cost = null, bool $viaDefault = false): void
    {
        SentMessage::query()->create([
            'account_id' => $delivery->account_id,
            'notification_delivery_id' => $delivery->id,
            'channel' => $delivery->channel->value,
            'via_default' => $viaDefault,
            'type' => $delivery->type,
            'provider_message_id' => $delivery->provider_message_id,
            'cost' => $cost['cost'] ?? null,
            'currency' => $cost['currency'] ?? null,
            'sent_at' => $delivery->sent_at,
        ]);
    }

    /** An Africa's Talking delivery report: how far the SMS got (never backwards). */
    public function applySmsStatus(array $report): void
    {
        $message = empty($report['id']) ? null : SentMessage::query()
            ->where('channel', NotificationChannel::Sms->value)
            ->where('provider_message_id', $report['id'])
            ->first();

        $new = NotificationDeliveryService::smsStatus($report['status'] ?? null);

        if ($message && $new && self::RANK[$new] > self::RANK[$message->status]) {
            $message->forceFill(['status' => $new])->save();
        }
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
