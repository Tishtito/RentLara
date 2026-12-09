<?php

namespace App\Listeners;

use App\Events\SubscriptionRenewed;
use App\Services\Subscriptions\SubscriptionNotices;

class QueueSubscriptionRenewedNotice
{
    public function __construct(private SubscriptionNotices $notices) {}

    public function handle(SubscriptionRenewed $event): void
    {
        $this->notices->queueRenewed($event->change);
    }
}
