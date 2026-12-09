<?php

namespace App\Listeners;

use App\Events\Commands\SubscriptionRemovalRequested;
use App\Services\Subscriptions\SubscriptionService;

class HandleSubscriptionRemovalRequested
{
    public function __construct(private SubscriptionService $service) {}

    public function handle(SubscriptionRemovalRequested $event): void
    {
        $this->service->remove($event->accountId, $event->requestedBy);
    }
}
