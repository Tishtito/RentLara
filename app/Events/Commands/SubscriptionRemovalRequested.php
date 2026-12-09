<?php

namespace App\Events\Commands;

use Illuminate\Foundation\Events\Dispatchable;

/** Intent (platform): remove a landlord's subscription (no longer limited). Handled by HandleSubscriptionRemovalRequested. */
class SubscriptionRemovalRequested
{
    use Dispatchable;

    public function __construct(public readonly int $accountId, public readonly ?int $requestedBy = null) {}
}
