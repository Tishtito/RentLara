<?php

namespace App\Services\Notifications;

use App\Enums\NotificationChannel;
use App\Events\NotificationDelivered;
use App\Events\NotificationFailed;
use App\Models\NotificationDelivery;
use App\Services\Messaging\SentMessages;
use Illuminate\Database\Eloquent\Builder;

/**
 * One message on one channel: "bill INV-2026-000123 by SMS to +2547…: delivered".
 * Used by the notification listeners (next round) and delivery-report webhooks.
 */
class NotificationDeliveryService
{
    /** How far along a delivery is. A webhook status only applies if it moves the delivery forward. */
    private const RANK = ['queued' => 0, 'sent' => 1, 'failed' => 2, 'delivered' => 3];

    public function __construct(private SentMessages $sentMessages) {}

    public function failed(): Builder
    {
        return NotificationDelivery::query()->where('status', 'failed');
    }

    /** Failed deliveries that can be retried (there is an address to send to). */
    public function retryable(): Builder
    {
        return $this->failed()->where('recipient', '!=', '');
    }

    /**
     * @param  array{cost: string, currency: ?string}|null  $cost  what the provider charged (SMS), for the usage page
     * @param  bool  $viaDefault  sent through Rentflow's default number / account
     */
    public function markSent(NotificationDelivery $delivery, string $provider, ?string $providerMessageId = null, ?array $cost = null, bool $viaDefault = false): void
    {
        $delivery->forceFill([
            'status' => 'sent',
            'provider' => $provider,
            'provider_message_id' => $providerMessageId,
            'attempts' => $delivery->attempts + 1,
            'sent_at' => now(),
            'error' => null,
        ])->save();

        $this->recordAttempt($delivery);
        $this->sentMessages->recordDelivery($delivery, $cost, $viaDefault);
    }

    public function markFailed(NotificationDelivery $delivery, DeliveryError $error): void
    {
        $delivery->forceFill([
            'status' => 'failed',
            'attempts' => $delivery->attempts + 1,
            'error' => $error->message,
        ])->save();

        $this->recordAttempt($delivery, $error);
    }

    /** Keep each try (notification_attempts); the delivery itself only has the latest error. */
    private function recordAttempt(NotificationDelivery $delivery, ?DeliveryError $error = null): void
    {
        $delivery->tries()->create([
            'account_id' => $delivery->account_id,
            'recipient' => $delivery->recipient,
            'status' => $error ? 'failed' : 'sent',
            'source' => $error?->source,
            'error_code' => $error?->code,
            'http_status' => $error?->httpStatus,
            'message' => $error?->message,
            'details' => $error?->details ?: null,
            'internal_error' => $error?->internal,
        ]);
    }

    public function markDelivered(NotificationDelivery $delivery): void
    {
        $delivery->forceFill(['status' => 'delivered', 'delivered_at' => now()])->save();
    }

    /**
     * Apply one Africa's Talking delivery report (current account only): Success → delivered; Failed / Rejected →
     * failed with AT's reason; Sent / Submitted / Buffered → sent. Never moves a delivery backwards.
     *
     * @param  array{id: string, status: string, failureReason?: ?string}  $report
     */
    public function applySmsStatus(array $report): void
    {
        $this->sentMessages->applySmsStatus($report);

        $delivery = NotificationDelivery::query()
            ->where('channel', NotificationChannel::Sms)
            ->where('provider_message_id', $report['id'] ?? '')
            ->first();

        if (! $delivery) {
            return;
        }

        $new = self::smsStatus($report['status'] ?? null);

        if (! $new || self::RANK[$new] <= self::RANK[$delivery->status]) {
            return;
        }

        if ($new === 'delivered') {
            $this->markDelivered($delivery);
            NotificationDelivered::dispatch($delivery);
        } elseif ($new === 'failed') {
            $error = DeliveryError::fromSmsReport((string) $report['status'], $report['failureReason'] ?? null);
            $delivery->forceFill(['status' => 'failed', 'error' => $error->message])->save();
            $this->recordAttempt($delivery, $error);
            NotificationFailed::dispatch($delivery);
        } else {
            $delivery->forceFill(['status' => 'sent'])->save();
        }
    }

    /** Africa's Talking's report status → ours (null = unknown). */
    public static function smsStatus(?string $status): ?string
    {
        return match ($status) {
            'Success' => 'delivered',
            'Failed', 'Rejected' => 'failed',
            'Sent', 'Submitted', 'Buffered' => 'sent',
            default => null,
        };
    }

    /**
     * Apply one delivery status from a WhatsApp webhook (current account only).
     * sent → sent, delivered / read → delivered, failed → failed with Meta's reason.
     * A status never moves a delivery backwards (a late "sent" can't undo "delivered").
     */
    public function applyWhatsAppStatus(array $status): void
    {
        $this->sentMessages->applyWhatsAppStatus($status);

        $delivery = NotificationDelivery::query()
            ->where('channel', NotificationChannel::WhatsApp)
            ->where('provider_message_id', $status['id'] ?? '')
            ->first();

        if (! $delivery) {
            return;
        }

        $new = match ($status['status'] ?? null) {
            'sent' => 'sent',
            'delivered', 'read' => 'delivered',
            'failed' => 'failed',
            default => null,
        };

        if (! $new || self::RANK[$new] <= self::RANK[$delivery->status]) {
            return;
        }

        if ($new === 'delivered') {
            $this->markDelivered($delivery);
            NotificationDelivered::dispatch($delivery);
        } elseif ($new === 'failed') {
            $error = DeliveryError::fromWebhook($status['errors'][0] ?? []);
            $delivery->forceFill(['status' => 'failed', 'error' => $error->message])->save();
            $this->recordAttempt($delivery, $error);
            NotificationFailed::dispatch($delivery);
        } else {
            $delivery->forceFill(['status' => 'sent'])->save();
        }
    }
}
