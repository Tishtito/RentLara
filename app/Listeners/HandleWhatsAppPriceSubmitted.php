<?php

namespace App\Listeners;

use App\Events\Commands\WhatsAppPriceSubmitted;
use App\Services\Messaging\WhatsAppPrices;

class HandleWhatsAppPriceSubmitted
{
    public function __construct(private WhatsAppPrices $prices) {}

    public function handle(WhatsAppPriceSubmitted $event): void
    {
        $this->prices->set($event->category, $event->price, $event->effectiveFrom);
    }
}
