<?php

namespace App\Listeners;

use App\Events\Commands\SubscriptionRenewalSubmitted;
use App\Services\Subscriptions\SubscriptionService;

class HandleSubscriptionRenewalSubmitted
{
    public function __construct(private SubscriptionService $service) {}

    public function handle(SubscriptionRenewalSubmitted $event): void
    {
        $this->service->renew($event->data);
    }
}
