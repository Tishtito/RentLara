<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;

/**
 * A landlord's own Africa's Talking account, for SMS. Managed through App\Services\Sms\SmsConnectionService.
 */
class SmsConnection extends Model
{
    use BelongsToAccount;

    protected $table = 'sms_connections';

    protected $fillable = [
        'account_id', 'username', 'api_key', 'sender_id', 'webhook_token', 'balance', 'status', 'verified_at',
    ];

    protected $hidden = ['api_key', 'webhook_token'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'verified_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isSandbox(): bool
    {
        return strcasecmp((string) $this->username, 'sandbox') === 0;
    }
}
