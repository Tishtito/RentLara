<?php

namespace App\Events\Commands;

use Illuminate\Foundation\Events\Dispatchable;

/** Intent: resend one failed message. Handled by HandleFailedMessageResendRequested. */
class FailedMessageResendRequested
{
    use Dispatchable;

    public function __construct(
        public readonly int $deliveryId,
    ) {}
}
