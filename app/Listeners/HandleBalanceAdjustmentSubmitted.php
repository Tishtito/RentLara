<?php

namespace App\Listeners;

use App\Events\Commands\BalanceAdjustmentSubmitted;
use App\Models\Lease;
use App\Services\Ledger\BalanceAdjustmentService;

class HandleBalanceAdjustmentSubmitted
{
    public function __construct(private BalanceAdjustmentService $adjustments) {}

    public function handle(BalanceAdjustmentSubmitted $event): void
    {
        $this->adjustments->adjust(Lease::query()->findOrFail($event->leaseId), $event->amount, $event->reason, $event->userId, $event->billNote);
    }
}
