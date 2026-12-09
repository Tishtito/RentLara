<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A subscription email is ready to go out. */
class SubscriptionNoticeQueued implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly int $noticeId) {}
}
