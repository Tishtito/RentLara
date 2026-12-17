<?php

namespace App\Events\Commands;

use Illuminate\Foundation\Events\Dispatchable;

/** Intent: add arrears to (+) or take them off (−) a tenant's balance. Handled by HandleBalanceAdjustmentSubmitted. */
class BalanceAdjustmentSubmitted
{
    use Dispatchable;

    public function __construct(
        public readonly int $leaseId,
        public readonly string $amount,
        public readonly string $reason,
        public readonly ?int $userId = null,
        public readonly ?string $billNote = null,
    ) {}
}
