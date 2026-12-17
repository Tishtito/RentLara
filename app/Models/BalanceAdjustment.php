<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Arrears added (+) to or taken off (−) a lease's balance by hand; undone_at set = no longer counts. */
class BalanceAdjustment extends Model
{
    use BelongsToAccount;

    protected $fillable = ['account_id', 'lease_id', 'invoice_id', 'amount', 'clears_balance', 'reason', 'bill_note', 'billed_invoice_id', 'created_by', 'undone_at', 'undone_by'];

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

    /** The first bill that showed the tenant this adjustment's note. */
    public function billedInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'billed_invoice_id');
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
