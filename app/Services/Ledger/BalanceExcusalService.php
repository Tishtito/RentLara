<?php

namespace App\Services\Ledger;

use App\Enums\InvoiceStatus;
use App\Events\BalanceExcusalUndone;
use App\Events\BalanceExcused;
use App\Models\BalanceExcusal;
use App\Models\Invoice;
use App\Models\Lease;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Excusing what a tenant owes (all or part), and undoing it. It lowers the lease balance and what's left on its
 * bills straight away, but isn't a payment: billed and collected stay the same, and the tenant isn't told.
 */
class BalanceExcusalService
{
    public function __construct(private LeaseLedgerService $ledger) {}

    /** @throws ValidationException nothing owed, or more than is owed */
    public function excuse(Lease $lease, string $amount, string $reason, ?int $userId = null): BalanceExcusal
    {
        $excusal = DB::transaction(function () use ($lease, $amount, $reason, $userId) {
            $lease = $this->lock($lease);
            $balance = Money::toCents($this->ledger->balance($lease));
            $cents = Money::toCents($amount);

            if ($balance <= 0) {
                throw ValidationException::withMessages(['amount' => 'This tenant owes nothing.']);
            }
            if ($cents <= 0 || $cents > $balance) {
                throw ValidationException::withMessages(['amount' => 'Excuse at most what they owe: '.Money::format(Money::fromCents($balance)).'.']);
            }

            $excusal = $lease->balanceExcusals()->create([
                'account_id' => $lease->account_id,
                'invoice_id' => $lease->invoices()->where('status', '!=', InvoiceStatus::Void)->max('id'),
                'amount' => Money::fromCents($cents),
                'clears_balance' => $cents === $balance,
                'reason' => trim($reason),
                'created_by' => $userId,
            ]);
            $this->refreshBills($lease);

            return $excusal;
        });

        BalanceExcused::dispatch($excusal);

        return $excusal;
    }

    /** @throws ValidationException already undone */
    public function undo(Lease $lease, int $excusalId, ?int $userId = null): void
    {
        $excusal = DB::transaction(function () use ($lease, $excusalId, $userId) {
            $lease = $this->lock($lease);
            $excusal = $lease->balanceExcusals()->findOrFail($excusalId);

            if ($excusal->undone_at) {
                throw ValidationException::withMessages(['excusal' => 'This is already undone.']);
            }

            $excusal->forceFill(['undone_at' => now(), 'undone_by' => $userId])->save();
            $this->refreshBills($lease);

            return $excusal;
        });

        BalanceExcusalUndone::dispatch($excusal);
    }

    private function lock(Lease $lease): Lease
    {
        return Lease::query()->whereKey($lease->getKey())->lockForUpdate()->firstOrFail();
    }

    private function refreshBills(Lease $lease): void
    {
        $lease->invoices()->where('status', '!=', InvoiceStatus::Void)->get()
            ->each(fn (Invoice $invoice) => $this->ledger->refreshInvoiceStatus($invoice));
    }
}
