<?php

namespace App\Listeners;

use App\Events\Commands\SubscriptionNoticeResendRequested;
use App\Services\Subscriptions\SubscriptionNotices;

class HandleSubscriptionNoticeResendRequested
{
    public function __construct(private SubscriptionNotices $service) {}

    public function handle(SubscriptionNoticeResendRequested $event): void
    {
        $this->service->resend($event->accountId, $event->noticeId);
    }
}
