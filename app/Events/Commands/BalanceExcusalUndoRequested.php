<?php

namespace App\Events\Commands;

use Illuminate\Foundation\Events\Dispatchable;

/** Intent: put an excused amount back on the tenant's balance. Handled by HandleBalanceExcusalUndoRequested. */
class BalanceExcusalUndoRequested
{
    use Dispatchable;

    public function __construct(
        public readonly int $leaseId,
        public readonly int $excusalId,
        public readonly ?int $userId = null,
    ) {}
}
