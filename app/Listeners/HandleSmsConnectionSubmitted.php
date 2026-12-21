<?php

namespace App\Listeners;

use App\Events\Commands\SmsConnectionSubmitted;
use App\Services\Sms\SmsConnectionService;

/** Sync, so credentials Africa's Talking rejects come back to the landlord as a 422. */
class HandleSmsConnectionSubmitted
{
    public function __construct(private SmsConnectionService $connections) {}

    public function handle(SmsConnectionSubmitted $event): void
    {
        $this->connections->connect($event->data);
    }
}
