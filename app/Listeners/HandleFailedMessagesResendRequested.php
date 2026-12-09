<?php

namespace App\Listeners;

use App\Events\Commands\FailedMessagesResendRequested;
use App\Models\User;
use App\Services\Notifications\FailedMessages;

class HandleFailedMessagesResendRequested
{
    public function __construct(private FailedMessages $messages) {}

    public function handle(FailedMessagesResendRequested $event): void
    {
        $this->messages->resendAll(User::query()->findOrFail($event->userId));
    }
}
