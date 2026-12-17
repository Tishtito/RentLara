<?php

namespace App\Listeners;

use App\Events\Commands\BalanceAdjustmentUndoRequested;
use App\Models\Lease;
use App\Services\Ledger\BalanceAdjustmentService;

class HandleBalanceAdjustmentUndoRequested
{
    public function __construct(private BalanceAdjustmentService $adjustments) {}

    public function handle(BalanceAdjustmentUndoRequested $event): void
    {
        $this->adjustments->undo(Lease::query()->findOrFail($event->leaseId), $event->adjustmentId, $event->userId);
    }
}
