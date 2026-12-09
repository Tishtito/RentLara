<?php

namespace App\Events\Commands;

use Illuminate\Foundation\Events\Dispatchable;

/** Intent: resend every failed message this user can see. Handled by HandleFailedMessagesResendRequested. */
class FailedMessagesResendRequested
{
    use Dispatchable;

    public function __construct(
        public readonly int $userId,
    ) {}
}
