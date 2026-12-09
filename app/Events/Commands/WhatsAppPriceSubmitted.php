<?php

namespace App\Events\Commands;

use Illuminate\Foundation\Events\Dispatchable;

/** Intent (platform): set Meta's price per WhatsApp message from a date. Handled by HandleWhatsAppPriceSubmitted. */
class WhatsAppPriceSubmitted
{
    use Dispatchable;

    public function __construct(
        public readonly string $category,
        public readonly string $price,
        public readonly string $effectiveFrom,
    ) {}
}
