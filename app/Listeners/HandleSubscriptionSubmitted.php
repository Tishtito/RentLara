<?php

namespace App\Listeners;

use App\Events\Commands\SubscriptionSubmitted;
use App\Services\Subscriptions\SubscriptionService;

class HandleSubscriptionSubmitted
{
    public function __construct(private SubscriptionService $service) {}

    public function handle(SubscriptionSubmitted $event): void
    {
        $this->service->save($event->data);
    }
}
