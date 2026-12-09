<?php

namespace App\Listeners;

use App\Events\Commands\MessageDismissalRequested;
use App\Services\Notifications\FailedMessages;

class HandleMessageDismissalRequested
{
    public function __construct(private FailedMessages $messages) {}

    public function handle(MessageDismissalRequested $event): void
    {
        $this->messages->dismiss($event->deliveryId, $event->userId);
    }
}
