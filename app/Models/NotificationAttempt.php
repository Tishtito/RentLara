<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One try at sending a message, with the other service's error when it failed (see DeliveryError). */
class NotificationAttempt extends Model
{
    use BelongsToAccount;

    public const UPDATED_AT = null;

    protected $fillable = [
        'account_id', 'notification_delivery_id', 'recipient', 'status', 'source', 'error_code', 'http_status',
        'message', 'details', 'internal_error',
    ];

    protected $hidden = ['internal_error'];

    protected function casts(): array
    {
        return ['details' => 'array', 'http_status' => 'integer'];
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(NotificationDelivery::class, 'notification_delivery_id');
    }
}
