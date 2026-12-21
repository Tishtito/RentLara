<?php

namespace App\Events\Commands;

use App\Data\ConnectSmsData;
use Illuminate\Foundation\Events\Dispatchable;

/** Intent: connect (or update) a landlord's Africa's Talking account. Handled by HandleSmsConnectionSubmitted. */
class SmsConnectionSubmitted
{
    use Dispatchable;

    public function __construct(public readonly ConnectSmsData $data) {}
}
