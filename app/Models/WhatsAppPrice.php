<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Meta's price for one WhatsApp message of a category, from a date (Y-m-d, Nairobi). Platform-owned. */
class WhatsAppPrice extends Model
{
    protected $table = 'whatsapp_prices';

    protected $fillable = ['category', 'price_usd', 'effective_from'];
}
