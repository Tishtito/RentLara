<?php

namespace App\Jobs;

use App\Services\Subscriptions\SubscriptionNotices;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every morning (routes/console.php): email landlords whose subscription is ending or has ended. */
class SendSubscriptionNotices implements ShouldQueue
{
    use Queueable;

    public function handle(SubscriptionNotices $notices): void
    {
        $notices->queueDue();
    }
}
