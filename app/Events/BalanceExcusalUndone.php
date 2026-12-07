<?php

namespace App\Events;

use App\Models\BalanceExcusal;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** An excused amount was put back on the tenant's balance. */
class BalanceExcusalUndone implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly BalanceExcusal $excusal) {}
}
