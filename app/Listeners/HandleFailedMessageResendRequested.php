<?php

namespace App\Listeners;

use App\Events\Commands\FailedMessageResendRequested;
use App\Services\Notifications\FailedMessages;

class HandleFailedMessageResendRequested
{
    public function __construct(private FailedMessages $messages) {}

    public function handle(FailedMessageResendRequested $event): void
    {
        $this->messages->resend($event->deliveryId);
    }
}
