<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;

/** One message that went out to a tenant, counted for the landlord (see Services\Messaging\SentMessages). */
class SentMessage extends Model
{
    use BelongsToAccount;

    public $timestamps = false;

    protected $fillable = [
        'account_id', 'notification_delivery_id', 'channel', 'via_default', 'type', 'provider_message_id', 'status',
        'price_category', 'billable', 'cost', 'currency', 'sent_at',
    ];

    protected function casts(): array
    {
        return ['via_default' => 'boolean', 'billable' => 'boolean', 'cost' => 'decimal:4', 'sent_at' => 'datetime'];
    }
}
