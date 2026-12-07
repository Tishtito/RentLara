<?php

namespace App\Events\Commands;

use Illuminate\Foundation\Events\Dispatchable;

/** Intent: excuse part or all of what a tenant owes. Handled by HandleBalanceExcusalSubmitted. */
class BalanceExcusalSubmitted
{
    use Dispatchable;

    public function __construct(
        public readonly int $leaseId,
        public readonly string $amount,
        public readonly string $reason,
        public readonly ?int $userId = null,
    ) {}
}
