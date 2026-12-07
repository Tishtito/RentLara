<?php

namespace App\Listeners;

use App\Events\Commands\MessageDismissalUndoRequested;
use App\Services\Notifications\FailedMessages;

class HandleMessageDismissalUndoRequested
{
    public function __construct(private FailedMessages $messages) {}

    public function handle(MessageDismissalUndoRequested $event): void
    {
        $this->messages->restore($event->deliveryId);
    }
}
