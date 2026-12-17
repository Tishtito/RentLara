<?php

namespace App\Events;

use App\Models\BalanceAdjustment;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Arrears were added to or taken off a tenant's balance by hand. */
class BalanceAdjusted implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly BalanceAdjustment $adjustment) {}
}
