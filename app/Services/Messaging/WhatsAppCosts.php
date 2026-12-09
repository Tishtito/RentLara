<?php

namespace App\Services\Messaging;

use App\Models\WhatsAppConnection;
use App\Models\WhatsAppCost;
use App\Services\Notifications\DeliveryError;
use App\Services\WhatsApp\WhatsAppClient;
use App\Support\CurrentAccount;
use App\Support\UsageMonth;
use App\Support\UsdMicros;
use Illuminate\Support\Facades\DB;
use Throwable;

/** What Meta itself says each landlord's WhatsApp number cost. Includes messages sent outside Rentflow. */
class WhatsAppCosts
{
    public function __construct(
        private CurrentAccount $context,
        private WhatsAppClient $client,
    ) {}

    /** @return list<int> active accounts with a working WhatsApp number */
    public function accounts(): array
    {
        return DB::table('whatsapp_connections')
            ->join('accounts', 'accounts.id', '=', 'whatsapp_connections.account_id')
            ->where('whatsapp_connections.status', 'active')->where('accounts.status', 'active')->whereNull('accounts.deleted_at')
            ->pluck('accounts.id')->all();
    }

    /** Fetch one landlord's month. A failure is stored (keeping any earlier figure), not thrown. */
    public function fetch(int $accountId, UsageMonth $month): void
    {
        $this->context->actingAs($accountId, function () use ($accountId, $month) {
            $connection = WhatsAppConnection::query()->first();
            if (! $connection?->isActive()) {
                return;
            }

            try {
                $report = $this->client->cost($connection, $month->start, $month->end()->min(now()));
                $values = $report['cost'] === null
                    ? ['error' => "Meta doesn't report costs for this WhatsApp account."]
                    : ['cost' => UsdMicros::toString($report['cost']), 'currency' => $report['currency'], 'error' => null, 'fetched_at' => now()];
            } catch (Throwable $e) {
                $values = ['error' => DeliveryError::from($e)->message];
            }

            WhatsAppCost::query()->updateOrCreate(
                ['account_id' => $accountId, 'phone_number_id' => $connection->phone_number_id, 'month' => $month->key()],
                $values,
            );
        });
    }
}
