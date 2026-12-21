<?php

namespace App\Services\Platform;

use App\Services\Messaging\Senders;
use App\Services\Messaging\WhatsAppPrices;
use App\Support\Money;
use App\Support\UsageMonth;
use App\Support\UsdMicros;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Messages each landlord sent in a month, by channel, with the WhatsApp cost (estimated, and as Meta reports it) and the
 * SMS cost Africa's Talking charged (KES, from each send's answer).
 */
class MessageUsage
{
    public function __construct(private WhatsAppPrices $prices) {}

    public function forMonth(UsageMonth $month): array
    {
        $counts = $this->counts($month);
        $estimates = $this->estimates($month);
        $reported = DB::table('whatsapp_costs')->where('month', $month->key())->orderByDesc('updated_at')->orderByDesc('id')->get()->groupBy('account_id');
        $connected = DB::table('whatsapp_connections')->where('status', 'active')->pluck('account_id')->flip();
        $smsConnected = DB::table('sms_connections')->where('status', 'active')->pluck('account_id')->flip();
        $smsCosts = $this->smsCosts($month);
        $smsCostsViaRentflow = $this->smsCosts($month, viaDefault: true);
        $viaRentflow = $this->counts($month, viaDefault: true);
        $defaults = [
            'whatsapp' => DB::table('platform_whatsapp_connections')->where('status', 'active')->exists(),
            'sms' => DB::table('platform_sms_connections')->where('status', 'active')->exists(),
        ];
        $using = fn ($a, string $channel, bool $own) => Senders::resolve(
            $a->{$channel.'_blocked_at'} !== null, (bool) $a->{$channel.'_enabled'}, $own, $defaults[$channel],
        );

        $rows = DB::table('accounts')->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('status', 'active')->orWhereIn('id', $counts->keys()))
            ->orderBy('name')->get(['id', 'name', 'status', 'whatsapp_enabled', 'sms_enabled', 'whatsapp_blocked_at', 'sms_blocked_at'])
            ->map(fn ($a) => [
                'account_id' => $a->id,
                'account_name' => $a->name,
                'account_status' => $a->status,
                'email' => $counts[$a->id]['email'] ?? 0,
                'whatsapp' => $counts[$a->id]['whatsapp'] ?? 0,
                'sms' => $counts[$a->id]['sms'] ?? 0,
                'sms_cents' => $smsCosts[$a->id] ?? 0,
                'sms_connected' => $smsConnected->has($a->id),
                /** Sent through Rentflow's default number / account (Rentflow pays). */
                'whatsapp_via_rentflow' => $viaRentflow[$a->id]['whatsapp'] ?? 0,
                'sms_via_rentflow' => $viaRentflow[$a->id]['sms'] ?? 0,
                'sms_via_rentflow_cents' => $smsCostsViaRentflow[$a->id] ?? 0,
                /** What the landlord sends from now: own | default | off | blocked | null */
                'whatsapp_using' => $using($a, 'whatsapp', $connected->has($a->id)),
                'sms_using' => $using($a, 'sms', $smsConnected->has($a->id)),
                'estimated' => $estimates[$a->id] ?? 0,
                'whatsapp_connected' => $connected->has($a->id),
                'reported' => $this->reported($reported[$a->id] ?? collect()),
            ]);

        $usd = $rows->pluck('reported')->filter(fn ($r) => $r && $r['currency'] === 'USD');

        return [
            'month' => $month->key(),
            'totals' => [
                'email' => $rows->sum('email'),
                'whatsapp' => $rows->sum('whatsapp'),
                'sms' => $rows->sum('sms'),
                'sms_cost' => Money::fromCents($rows->sum('sms_cents')),
                'whatsapp_via_rentflow' => $rows->sum('whatsapp_via_rentflow'),
                'sms_via_rentflow' => $rows->sum('sms_via_rentflow'),
                'sms_cost_via_rentflow' => Money::fromCents($rows->sum('sms_via_rentflow_cents')),
                'estimated_cost' => UsdMicros::toString($rows->sum('estimated')),
                'reported_cost' => $usd->isEmpty() ? null : UsdMicros::toString($usd->sum(fn ($r) => UsdMicros::from($r['cost']))),
            ],
            'accounts' => $rows->map(function (array $row) {
                $row['estimated_cost'] = UsdMicros::toString($row['estimated']);
                $row['sms_cost'] = Money::fromCents($row['sms_cents']);
                $row['sms_cost_via_rentflow'] = Money::fromCents($row['sms_via_rentflow_cents']);
                unset($row['estimated'], $row['sms_cents'], $row['sms_via_rentflow_cents']);

                return $row;
            })->values()->all(),
        ];
    }

    /** @return Collection<int, array<string, int>> account → channel → messages that didn't fail */
    private function counts(UsageMonth $month, bool $viaDefault = false): Collection
    {
        return $this->sent($month->start, $month->end())
            ->when($viaDefault, fn ($q) => $q->where('via_default', true))
            ->groupBy('account_id', 'channel')->selectRaw('account_id, channel, COUNT(*) as n')->get()
            ->groupBy('account_id')
            ->map(fn ($rows) => $rows->mapWithKeys(fn ($r) => [$r->channel => (int) $r->n])->all());
    }

    /**
     * Charged WhatsApp messages × the price on their date, in millionths of a dollar. Messages Meta said are free
     * cost nothing; when it hasn't said (no webhook), they're assumed charged.
     *
     * @return array<int, int>
     */
    private function estimates(UsageMonth $month): array
    {
        $prices = $this->prices->byCategory();
        $totals = [];

        // Split the month where a price changes.
        $changes = collect($prices)->flatten(1)->pluck('from')
            ->map(fn (string $d) => CarbonImmutable::parse($d, UsageMonth::TIMEZONE))
            ->filter(fn (CarbonImmutable $d) => $d->gt($month->start) && $d->lt($month->end()))
            ->unique(fn (CarbonImmutable $d) => $d->toDateString())->sort()->values();
        $bounds = [$month->start, ...$changes, $month->end()];

        for ($i = 0; $i < count($bounds) - 1; $i++) {
            $rows = $this->sent($bounds[$i], $bounds[$i + 1])
                ->where('channel', 'whatsapp')
                ->where(fn ($q) => $q->whereNull('billable')->orWhere('billable', true))
                ->groupBy('account_id', 'price_category')->selectRaw('account_id, price_category, COUNT(*) as n')->get();

            foreach ($rows as $r) {
                $totals[$r->account_id] = ($totals[$r->account_id] ?? 0) + $r->n * $this->prices->on($prices, $r->price_category, $bounds[$i]->toDateString());
            }
        }

        return $totals;
    }

    /**
     * What Africa's Talking charged for each landlord's SMS this month, in cents (KES). SMS that failed later were
     * still charged when sent, so they count; ones AT refused never got a row.
     *
     * @return array<int, int>
     */
    private function smsCosts(UsageMonth $month, bool $viaDefault = false): array
    {
        return DB::table('sent_messages')
            ->when($viaDefault, fn ($q) => $q->where('via_default', true))
            ->where('sent_at', '>=', UsageMonth::utc($month->start))->where('sent_at', '<', UsageMonth::utc($month->end()))
            ->where('channel', 'sms')->whereNotNull('cost')
            ->groupBy('account_id')->selectRaw('account_id, SUM(cost) as total')->pluck('total', 'account_id')
            // Summed exactly by the database (decimal), rounded to the cent once.
            ->map(fn ($total) => Money::toCents((string) $total))
            ->all();
    }

    private function sent(CarbonImmutable $from, CarbonImmutable $to)
    {
        return DB::table('sent_messages')
            ->where('sent_at', '>=', UsageMonth::utc($from))->where('sent_at', '<', UsageMonth::utc($to))
            ->where('status', '!=', 'failed');
    }

    /** One figure per landlord; more than one row only if they changed number during the month. Newest first. */
    private function reported(Collection $rows): ?array
    {
        if ($rows->isEmpty()) {
            return null;
        }

        $known = $rows->whereNotNull('cost');
        $currency = $known->first()?->currency;

        return [
            'cost' => $known->isEmpty() ? null : UsdMicros::toString($known->where('currency', $currency)->sum(fn ($r) => UsdMicros::from($r->cost))),
            'currency' => $currency,
            'error' => $rows->first()->error,
            'fetched_at' => $known->max('fetched_at') ? CarbonImmutable::parse($known->max('fetched_at'), 'UTC')->toIso8601String() : null,
        ];
    }
}
