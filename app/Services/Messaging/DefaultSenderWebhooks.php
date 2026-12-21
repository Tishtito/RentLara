<?php

namespace App\Services\Messaging;

use App\Enums\NotificationChannel;
use App\Models\PlatformWhatsAppConnection;
use Illuminate\Support\Facades\DB;

/**
 * Webhooks of Rentflow's default WhatsApp number / SMS account carry messages of many landlords: find each
 * message's landlord, so the statuses are applied inside that account (like a landlord's own webhook).
 */
class DefaultSenderWebhooks
{
    /** Meta's subscription handshake for the default number. */
    public function verifyWhatsAppChallenge(?string $mode, ?string $token): bool
    {
        $expected = PlatformWhatsAppConnection::query()->value('webhook_verify_token');

        return is_string($expected) && $expected !== '' && $mode === 'subscribe' && is_string($token) && hash_equals($expected, $token);
    }

    /** X-Hub-Signature-256 signed with the default Meta app's secret. */
    public function verifyWhatsAppSignature(string $rawBody, ?string $header): bool
    {
        $secret = PlatformWhatsAppConnection::query()->first()?->app_secret;

        if (! is_string($secret) || $secret === '' || ! is_string($header) || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, $secret), substr($header, 7));
    }

    /**
     * Group statuses by the landlord whose message they are about (cross-account read). Unknown IDs are dropped.
     *
     * @param  list<array<string, mixed>>  $statuses  each with the provider's message `id`
     * @return array<int, list<array<string, mixed>>> account id → its statuses
     */
    public function byAccount(NotificationChannel $channel, array $statuses): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($s) => is_string($s['id'] ?? null) ? $s['id'] : null, $statuses))));

        if ($ids === []) {
            return [];
        }

        // The delivery, else the counted message (a resent delivery has a newer ID; the old send is still counted).
        $owners = DB::table('sent_messages')->where('channel', $channel->value)->whereIn('provider_message_id', $ids)
            ->pluck('account_id', 'provider_message_id')
            ->union(DB::table('notification_deliveries')->where('channel', $channel->value)->whereIn('provider_message_id', $ids)
                ->pluck('account_id', 'provider_message_id'));

        $grouped = [];
        foreach ($statuses as $status) {
            if ($accountId = $owners[$status['id'] ?? ''] ?? null) {
                $grouped[(int) $accountId][] = $status;
            }
        }

        return $grouped;
    }
}
