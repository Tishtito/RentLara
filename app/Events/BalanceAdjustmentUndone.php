<?php

namespace App\Events;

use App\Models\BalanceAdjustment;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** A hand adjustment to a tenant's arrears was undone. */
class BalanceAdjustmentUndone implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly BalanceAdjustment $adjustment) {}
}
