<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a landlord pays to use Rentflow. Owned by the platform, so not account-scoped: always query by account_id.
 * Whether it's active, in grace or ended: App\Services\Subscriptions\SubscriptionState.
 */
class AccountSubscription extends Model
{
    protected $fillable = ['account_id', 'price', 'period_months', 'starts_on', 'ends_on', 'grace_days', 'is_trial'];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'period_months' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'grace_days' => 'integer',
            'is_trial' => 'boolean',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
