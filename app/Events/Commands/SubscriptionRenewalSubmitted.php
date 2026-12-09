<?php

namespace App\Events\Commands;

use App\Data\SubscriptionRenewalData;
use Illuminate\Foundation\Events\Dispatchable;

/** Intent (platform): renew a landlord's subscription. Handled by HandleSubscriptionRenewalSubmitted. */
class SubscriptionRenewalSubmitted
{
    use Dispatchable;

    public function __construct(public readonly SubscriptionRenewalData $data) {}
}
