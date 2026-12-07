<?php

namespace App\Events\Commands;

use Illuminate\Foundation\Events\Dispatchable;

/** Intent: put a dismissed message back on the list. Handled by HandleMessageDismissalUndoRequested. */
class MessageDismissalUndoRequested
{
    use Dispatchable;

    public function __construct(
        public readonly int $deliveryId,
    ) {}
}
