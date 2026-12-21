<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Rentflow's default Africa's Talking account (set by super admins), used by landlords without their own.
 * Not account-scoped; at most one row. See App\Services\Messaging\Senders.
 */
class PlatformSmsConnection extends Model
{
    protected $table = 'platform_sms_connections';

    protected $fillable = ['username', 'api_key', 'sender_id', 'webhook_token', 'balance', 'status', 'verified_at'];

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

    /** The same details as an (unsaved, never saved) landlord connection, so the SMS client and sender take it as is. */
    public function toConnection(): SmsConnection
    {
        return (new SmsConnection)->forceFill([
            ...$this->only(['username', 'sender_id', 'webhook_token', 'balance', 'status', 'verified_at']),
            'api_key' => $this->api_key,
        ]);
    }
}
