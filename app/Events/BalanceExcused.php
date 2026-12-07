<?php

namespace App\Events;

use App\Models\BalanceExcusal;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Part or all of a tenant's balance was excused. */
class BalanceExcused implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly BalanceExcusal $excusal) {}
}
