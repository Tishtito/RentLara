<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;

/** What Meta says a landlord's WhatsApp number cost in one month (Y-m), in their Meta account's currency. */
class WhatsAppCost extends Model
{
    use BelongsToAccount;

    protected $table = 'whatsapp_costs';

    protected $fillable = ['account_id', 'phone_number_id', 'month', 'cost', 'currency', 'error', 'fetched_at'];

    protected function casts(): array
    {
        return ['fetched_at' => 'datetime'];
    }
}
