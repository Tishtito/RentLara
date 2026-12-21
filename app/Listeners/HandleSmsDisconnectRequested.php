<?php

namespace App\Listeners;

use App\Events\Commands\SmsDisconnectRequested;
use App\Services\Sms\SmsConnectionService;

class HandleSmsDisconnectRequested
{
    public function __construct(private SmsConnectionService $connections) {}

    public function handle(SmsDisconnectRequested $event): void
    {
        $this->connections->disconnect($event->accountId);
    }
}
