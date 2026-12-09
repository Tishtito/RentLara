<?php

namespace App\Events;

use App\Models\SubscriptionChange;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** A landlord's subscription was renewed; they're emailed. */
class SubscriptionRenewed implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly SubscriptionChange $change) {}
}
