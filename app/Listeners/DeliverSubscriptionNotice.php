<?php

namespace App\Listeners;

use App\Events\SubscriptionNoticeQueued;
use App\Services\Subscriptions\SubscriptionNotices;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Emails a subscription notice (queued; needs a queue worker). */
class DeliverSubscriptionNotice implements ShouldQueue
{
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(private SubscriptionNotices $notices) {}

    public function handle(SubscriptionNoticeQueued $event): void
    {
        $this->notices->deliver($event->noticeId);
    }
}
