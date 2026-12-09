<?php

namespace App\Listeners;

use App\Events\Commands\BalanceExcusalUndoRequested;
use App\Models\Lease;
use App\Services\Ledger\BalanceExcusalService;

class HandleBalanceExcusalUndoRequested
{
    public function __construct(private BalanceExcusalService $excusals) {}

    public function handle(BalanceExcusalUndoRequested $event): void
    {
        $this->excusals->undo(Lease::query()->findOrFail($event->leaseId), $event->excusalId, $event->userId);
    }
}
