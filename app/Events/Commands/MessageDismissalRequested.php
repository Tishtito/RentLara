<?php

namespace App\Events\Commands;

use Illuminate\Foundation\Events\Dispatchable;

/** Intent: take a failed message off the list without sending it. Handled by HandleMessageDismissalRequested. */
class MessageDismissalRequested
{
    use Dispatchable;

    public function __construct(
        public readonly int $deliveryId,
        public readonly ?int $userId = null,
    ) {}
}
