<?php

namespace App\Events\Commands;

use App\Data\SubscriptionData;
use Illuminate\Foundation\Events\Dispatchable;

/** Intent (platform): set up or edit a landlord's subscription. Handled by HandleSubscriptionSubmitted. */
class SubscriptionSubmitted
{
    use Dispatchable;

    public function __construct(public readonly SubscriptionData $data) {}
}
