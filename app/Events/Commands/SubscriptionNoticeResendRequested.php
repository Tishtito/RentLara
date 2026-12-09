<?php

namespace App\Events\Commands;

use Illuminate\Foundation\Events\Dispatchable;

/** Intent (platform): send a subscription email again. Handled by HandleSubscriptionNoticeResendRequested. */
class SubscriptionNoticeResendRequested
{
    use Dispatchable;

    public function __construct(public readonly int $accountId, public readonly int $noticeId) {}
}
