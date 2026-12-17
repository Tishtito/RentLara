<?php

namespace App\Events\Commands;

use Illuminate\Foundation\Events\Dispatchable;

/** Intent: undo a hand adjustment to a tenant's arrears. Handled by HandleBalanceAdjustmentUndoRequested. */
class BalanceAdjustmentUndoRequested
{
    use Dispatchable;

    public function __construct(
        public readonly int $leaseId,
        public readonly int $adjustmentId,
        public readonly ?int $userId = null,
    ) {}
}
