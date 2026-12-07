<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Part or all of a lease's balance written off; undone_at set = put back on the balance. */
class BalanceExcusal extends Model
{
    use BelongsToAccount;

    protected $fillable = ['account_id', 'lease_id', 'invoice_id', 'amount', 'clears_balance', 'reason', 'created_by', 'undone_at', 'undone_by'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'clears_balance' => 'boolean',
            'undone_at' => 'datetime',
        ];
    }

    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function undoneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by');
    }
}
