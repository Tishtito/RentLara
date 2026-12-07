<?php

namespace App\Listeners;

use App\Events\Commands\BalanceExcusalSubmitted;
use App\Models\Lease;
use App\Services\Ledger\BalanceExcusalService;

class HandleBalanceExcusalSubmitted
{
    public function __construct(private BalanceExcusalService $excusals) {}

    public function handle(BalanceExcusalSubmitted $event): void
    {
        $this->excusals->excuse(Lease::query()->findOrFail($event->leaseId), $event->amount, $event->reason, $event->userId);
    }
}
