<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A subscription email to a landlord (ending, ended, renewed). Platform-owned: query by account_id. */
class SubscriptionNotice extends Model
{
    protected $fillable = ['account_id', 'change_id', 'type', 'ends_on', 'dedupe_key', 'status', 'sent_to', 'error', 'sent_at'];

    protected function casts(): array
    {
        return ['ends_on' => 'immutable_date', 'sent_to' => 'array', 'sent_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function change(): BelongsTo
    {
        return $this->belongsTo(SubscriptionChange::class, 'change_id');
    }
}
