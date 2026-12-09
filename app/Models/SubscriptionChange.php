<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** History of a landlord's subscription (trial, set, edited, renewed, removed). Platform-owned: query by account_id. */
class SubscriptionChange extends Model
{
    protected $fillable = ['account_id', 'type', 'price', 'starts_on', 'ends_on', 'reference', 'note', 'created_by'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'starts_on' => 'immutable_date', 'ends_on' => 'immutable_date'];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
