<?php

namespace App\Services\Ledger;

use App\Enums\InvoiceStatus;
use App\Events\BalanceAdjusted;
use App\Events\BalanceAdjustmentUndone;
use App\Models\BalanceAdjustment;
use App\Models\Invoice;
use App\Models\Lease;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adding arrears to (+) or taking them off (−) a tenant's balance by hand, and undoing it: for arrears forgotten or
 * mistyped when an existing tenant was set up, or owed from before. Old bills never change; an addition reaches the
 * tenant as arrears on their next bill. A reduction stops at what's owed and, like an excusal, lowers what's left on
 * bills already sent. Not a bill or a payment: billed and collected stay the same, and the tenant isn't messaged.
 */
class BalanceAdjustmentService
{
    public function __construct(private LeaseLedgerService $ledger) {}

    /** @throws ValidationException zero, or a reduction of more than is owed */
    public function adjust(Lease $lease, string $amount, string $reason, ?int $userId = null, ?string $billNote = null): BalanceAdjustment
    {
        $adjustment = DB::transaction(function () use ($lease, $amount, $reason, $userId, $billNote) {
            $lease = $this->lock($lease);
            $balance = Money::toCents($this->ledger->balance($lease));
            $cents = Money::toCents($amount);

            if ($cents === 0) {
                throw ValidationException::withMessages(['amount' => 'Enter an amount to add or take off.']);
            }
            if ($cents < 0 && -$cents > max(0, $balance)) {
                throw ValidationException::withMessages(['amount' => $balance > 0
                    ? 'Take off at most what they owe: '.Money::format(Money::fromCents($balance)).'.'
                    : 'This tenant owes nothing.']);
            }

            $adjustment = $lease->balanceAdjustments()->create([
                'account_id' => $lease->account_id,
                'invoice_id' => $lease->invoices()->where('status', '!=', InvoiceStatus::Void)->max('id'),
                'amount' => Money::fromCents($cents),
                'clears_balance' => $cents < 0 && -$cents === $balance,
                'reason' => trim($reason),
                // Only additions are explained on the bill; a reduction just shows as less arrears.
                'bill_note' => $cents > 0 && trim((string) $billNote) !== '' ? trim($billNote) : null,
                'created_by' => $userId,
            ]);
            if ($cents < 0) {
                $this->refreshBills($lease);
            }

            return $adjustment;
        });

        BalanceAdjusted::dispatch($adjustment);

        return $adjustment;
    }

    /** @throws ValidationException already undone */
    public function undo(Lease $lease, int $adjustmentId, ?int $userId = null): void
    {
        $adjustment = DB::transaction(function () use ($lease, $adjustmentId, $userId) {
            $lease = $this->lock($lease);
            $adjustment = $lease->balanceAdjustments()->findOrFail($adjustmentId);

            if ($adjustment->undone_at) {
                throw ValidationException::withMessages(['adjustment' => 'This is already undone.']);
            }

            $adjustment->forceFill(['undone_at' => now(), 'undone_by' => $userId])->save();
            if (Money::toCents($adjustment->amount) < 0) {
                $this->refreshBills($lease);
            }

            return $adjustment;
        });

        BalanceAdjustmentUndone::dispatch($adjustment);
    }

    /**
     * Snapshot the notes of arrears added since the last bill onto a new bill (InvoiceBuilder, CreateMoveInInvoice,
     * inside their transaction), and mark them as shown so later bills don't repeat them. A bill with no arrears
     * (they were paid or excused first) shows nothing, but still marks them.
     */
    public function attachNotes(Invoice $invoice): void
    {
        $adjustments = BalanceAdjustment::query()
            ->where('lease_id', $invoice->lease_id)
            ->whereNull('undone_at')
            ->whereNull('billed_invoice_id')
            ->whereNotNull('bill_note')
            ->where('amount', '>', 0)
            ->orderBy('id')
            ->get();
        if ($adjustments->isEmpty()) {
            return;
        }

        if (Money::toCents($invoice->balance_brought_forward) > 0) {
            $invoice->forceFill([
                'arrears_notes' => $adjustments->map(fn (BalanceAdjustment $a) => ['amount' => $a->amount, 'note' => $a->bill_note])->values()->all(),
            ])->save();
        }
        BalanceAdjustment::query()->whereKey($adjustments->modelKeys())->update(['billed_invoice_id' => $invoice->id]);
    }

    /** A voided bill gives its notes back, so the bill that replaces it (or the next one) shows them again. */
    public function releaseNotes(Invoice $invoice): void
    {
        BalanceAdjustment::query()->where('billed_invoice_id', $invoice->id)->update(['billed_invoice_id' => null]);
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
