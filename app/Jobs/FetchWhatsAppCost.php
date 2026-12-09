<?php

namespace App\Jobs;

use App\Services\Messaging\WhatsAppCosts;
use App\Support\UsageMonth;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** One landlord's WhatsApp cost for one month, from Meta. */
class FetchWhatsAppCost implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $accountId, public string $month) {}

    public function handle(WhatsAppCosts $costs): void
    {
        $costs->fetch($this->accountId, UsageMonth::of($this->month));
    }
}
