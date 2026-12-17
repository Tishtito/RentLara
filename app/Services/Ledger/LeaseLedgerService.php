<?php

namespace App\Services\Ledger;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Events\InvoicePaymentStatusChanged;
use App\Models\BalanceAdjustment;
use App\Models\BalanceExcusal;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Payment;
use App\Support\Money;

/**
 * Arrears are a running balance per lease (confirmed decision #3):
 *   balance = opening_balance + Σ invoice current_charges (not void) − Σ confirmed payments − Σ excused (not undone)
 *             + Σ arrears adjustments (signed, not undone)
 * Positive = tenant owes; negative = credit.
 */
class LeaseLedgerService
{
    /** Running balance. Excludes $exceptInvoice so a bill can compute its own arrears line. */
    public function balance(Lease $lease, ?Invoice $exceptInvoice = null): string
    {
        $charges = $lease->invoices()
            ->where('status', '!=', InvoiceStatus::Void)
            ->when($exceptInvoice, fn ($q) => $q->whereKeyNot($exceptInvoice->getKey()))
            ->sum('current_charges');

        $paid = $lease->payments()
            ->where('status', PaymentStatus::Confirmed)
            ->sum('amount');

        $excused = $lease->balanceExcusals()->whereNull('undone_at')->sum('amount');
        $adjusted = $lease->balanceAdjustments()->whereNull('undone_at')->sum('amount');

        return Money::fromCents(
            Money::toCents($lease->opening_balance) + Money::toCents($charges) - Money::toCents($paid) - Money::toCents($excused)
            + Money::toCents($adjusted)
        );
    }

    /**
     * balance() for many leases at once (lists, dashboard): same formula, three grouped queries.
     *
     * @param  iterable<Lease>  $leases
     * @return array<int, string> lease id → balance
     */
    public function balances(iterable $leases): array
    {
        $leases = collect($leases)->keyBy('id');
        if ($leases->isEmpty()) {
            return [];
        }

        $charges = Invoice::query()
            ->whereIn('lease_id', $leases->keys())
            ->where('status', '!=', InvoiceStatus::Void)
            ->groupBy('lease_id')
            ->selectRaw('lease_id, SUM(current_charges) as total')
            ->pluck('total', 'lease_id');

        $paid = Payment::query()
            ->whereIn('lease_id', $leases->keys())
            ->where('status', PaymentStatus::Confirmed)
            ->groupBy('lease_id')
            ->selectRaw('lease_id, SUM(amount) as total')
            ->pluck('total', 'lease_id');

        $excused = BalanceExcusal::query()
            ->whereIn('lease_id', $leases->keys())
            ->whereNull('undone_at')
            ->groupBy('lease_id')
            ->selectRaw('lease_id, SUM(amount) as total')
            ->pluck('total', 'lease_id');

        $adjusted = BalanceAdjustment::query()
            ->whereIn('lease_id', $leases->keys())
            ->whereNull('undone_at')
            ->groupBy('lease_id')
            ->selectRaw('lease_id, SUM(amount) as total')
            ->pluck('total', 'lease_id');

        return $leases->map(fn (Lease $lease, int $id) => Money::fromCents(
            Money::toCents($lease->opening_balance) + Money::toCents($charges[$id] ?? 0) - Money::toCents($paid[$id] ?? 0) - Money::toCents($excused[$id] ?? 0)
            + Money::toCents($adjusted[$id] ?? 0)
        ))->all();
    }

    /** Update amount_paid, amount_excused and status from the confirmed payments linked to this bill and the lease's excused balances. */
    public function refreshInvoiceStatus(Invoice $invoice): void
    {
        if (in_array($invoice->status, [InvoiceStatus::Void, InvoiceStatus::Draft], true)) {
            return;
        }

        $from = $invoice->status;
        $paidCents = Money::toCents(
            $invoice->payments()->where('status', PaymentStatus::Confirmed)->sum('amount')
        );
        $dueCents = Money::toCents($invoice->total_due);

        $excusedCents = $this->excusedCents($invoice, max(0, $dueCents - $paidCents));

        $invoice->amount_paid = Money::fromCents($paidCents);
        $invoice->amount_excused = Money::fromCents($excusedCents);
        $invoice->status = match (true) {
            $paidCents + $excusedCents >= $dueCents => InvoiceStatus::Paid,
            $invoice->due_date->copy()->endOfDay()->isPast() => InvoiceStatus::Overdue,
            $paidCents > 0 => InvoiceStatus::PartiallyPaid,
            default => InvoiceStatus::Issued,
        };
        $invoice->save();

        if ($invoice->status !== $from) {
            InvoicePaymentStatusChanged::dispatch($invoice, $from, $invoice->status);
        }
    }

    /** What is still owed on one bill (never negative). */
    public function balanceRemaining(Invoice $invoice): string
    {
        return Money::fromCents(max(0, Money::toCents($invoice->amountToPay()) - Money::toCents($invoice->amount_paid)));
    }

    /**
     * How much of what's left on a bill is excused: excusals and arrears reductions (negative adjustments) made after
     * the bill; a later bill's arrears line is already lower. One that cleared the whole balance settles the bill,
     * however its payments were linked. Additions never touch bills already sent (the next bill carries them).
     */
    private function excusedCents(Invoice $invoice, int $leftCents): int
    {
        $after = fn ($query) => $query
            ->where('lease_id', $invoice->lease_id)
            ->where('invoice_id', '>=', $invoice->id)
            ->whereNull('undone_at');

        $excusals = $after(BalanceExcusal::query())->get(['amount', 'clears_balance']);
        $reductions = $after(BalanceAdjustment::query())->where('amount', '<', 0)->get(['amount', 'clears_balance']);

        return $excusals->contains('clears_balance', true) || $reductions->contains('clears_balance', true)
            ? $leftCents
            : min($leftCents, $excusals->sum(fn ($e) => Money::toCents($e->amount)) - $reductions->sum(fn ($r) => Money::toCents($r->amount)));
    }
}
