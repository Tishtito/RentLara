<?php

namespace App\Listeners;

use App\Events\Commands\AccountMessagingBlockRequested;
use App\Services\Messaging\Senders;

class HandleAccountMessagingBlockRequested
{
    public function __construct(private Senders $senders) {}

    public function handle(AccountMessagingBlockRequested $event): void
    {
        $this->senders->setBlocked($event->accountId, $event->channel, ! $event->enabled, $event->userId);
    }
}
