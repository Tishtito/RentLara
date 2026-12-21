<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Rentflow's default WhatsApp number (set by super admins), used by landlords without their own.
 * Not account-scoped; at most one row. See App\Services\Messaging\Senders.
 */
class PlatformWhatsAppConnection extends Model
{
    protected $table = 'platform_whatsapp_connections';

    protected $fillable = [
        'phone_number_id', 'business_account_id', 'access_token', 'app_secret', 'webhook_verify_token',
        'display_phone_number', 'verified_name', 'template_name', 'invitation_template_name', 'receipt_template_name',
        'template_language', 'status', 'verified_at',
    ];

    protected $hidden = ['access_token', 'app_secret'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'app_secret' => 'encrypted',
            'verified_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** The same details as an (unsaved, never saved) landlord connection, so the WhatsApp client and senders take it as is. */
    public function toConnection(): WhatsAppConnection
    {
        return (new WhatsAppConnection)->forceFill([
            ...$this->only(array_diff($this->fillable, ['access_token', 'app_secret'])),
            'access_token' => $this->access_token,
            'app_secret' => $this->app_secret,
        ]);
    }
}
