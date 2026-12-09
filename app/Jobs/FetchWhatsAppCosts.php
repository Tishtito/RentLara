<?php

namespace App\Jobs;

use App\Services\Messaging\WhatsAppCosts;
use App\Support\UsageMonth;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every morning (routes/console.php): ask Meta what each landlord's WhatsApp cost this month, one job per landlord. */
class FetchWhatsAppCosts implements ShouldQueue
{
    use Queueable;

    /** @param  string|null  $month  "2026-11"; null = this month, plus last month during its first 3 days */
    public function __construct(public ?string $month = null) {}

    public function handle(WhatsAppCosts $costs): void
    {
        $current = UsageMonth::current();
        $months = match (true) {
            $this->month !== null => [$this->month],
            now(UsageMonth::TIMEZONE)->day <= 3 => [$current->key(), $current->previous()->key()],
            default => [$current->key()],
        };

        foreach ($costs->accounts() as $accountId) {
            foreach ($months as $month) {
                FetchWhatsAppCost::dispatch($accountId, $month);
            }
        }
    }
}
