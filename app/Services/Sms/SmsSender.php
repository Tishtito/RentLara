<?php

namespace App\Services\Sms;

use App\Models\Invoice;
use App\Models\NotificationDelivery;
use App\Models\Payment;
use App\Models\TenantAuthToken;
use App\Services\Notifications\InvoiceNotificationService;
use App\Services\Notifications\PaymentReceiptNotificationService;
use App\Services\Notifications\TenantInvitationNotificationService;
use App\Services\Payments\ReceiptPdf;
use App\Services\Tenants\TenantAuthTokenService;
use LogicException;

/** Sends one notification_deliveries row by SMS from the landlord's own Africa's Talking account. */
class SmsSender
{
    public function __construct(
        private AfricasTalkingClient $client,
        private SmsConnectionService $connections,
        private SmsMessages $messages,
        private TenantAuthTokenService $tokens,
    ) {}

    /** @return array{id: string, cost: ?string, currency: ?string} */
    public function send(NotificationDelivery $delivery): array
    {
        $connection = $this->connections->activeOrFail();

        return $this->client->send($connection, $delivery->recipient, $this->text($delivery));
    }

    private function text(NotificationDelivery $delivery): string
    {
        return match ($delivery->type) {
            InvoiceNotificationService::TYPE_BILL_ISSUED, InvoiceNotificationService::TYPE_BILL_RESENT => $this->messages->bill(
                Invoice::query()->with(['tenant', 'unit.property', 'account'])->findOrFail($delivery->notifiable_id),
            ),
            PaymentReceiptNotificationService::TYPE_PAYMENT_RECEIPT => $this->messages->receipt(
                Payment::query()->with(ReceiptPdf::WITH)->findOrFail($delivery->notifiable_id),
            ),
            TenantInvitationNotificationService::TYPE_TENANT_INVITATION => $this->invitation($delivery),
            default => throw new LogicException("No SMS for notification type {$delivery->type}."),
        };
    }

    private function invitation(NotificationDelivery $delivery): string
    {
        $raw = $delivery->payload['token'] ?? '';
        $token = $raw !== '' ? $this->tokens->findValid($raw, TenantAuthToken::PURPOSE_INVITATION) : null;

        if (! $token || $token->id !== $delivery->notifiable_id) {
            throw new PermanentSmsApiException('This invitation link has expired or was already used. Send a new invitation.');
        }

        return $this->messages->invitation($token->tenant, $raw);
    }
}
