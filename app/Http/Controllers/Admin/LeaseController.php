<?php

namespace App\Http\Controllers\Admin;

use App\Events\Commands\BalanceAdjustmentSubmitted;
use App\Events\Commands\BalanceAdjustmentUndoRequested;
use App\Events\Commands\BalanceExcusalSubmitted;
use App\Events\Commands\BalanceExcusalUndoRequested;
use App\Events\Commands\LeaseBillRequested;
use App\Events\Commands\LeaseChargeExclusionSubmitted;
use App\Events\Commands\LeaseChargeInclusionRequested;
use App\Events\Commands\LeaseEndRequested;
use App\Events\Commands\LeaseRentChangeSubmitted;
use App\Events\Commands\MoveInSubmitted;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdjustBalanceRequest;
use App\Http\Requests\Admin\ChangeRentRequest;
use App\Http\Requests\Admin\EndLeaseRequest;
use App\Http\Requests\Admin\ExcludeChargeRequest;
use App\Http\Requests\Admin\ExcuseBalanceRequest;
use App\Http\Requests\Admin\MoveInRequest;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Unit;
use App\Services\Leases\ChargeExclusionService;
use App\Services\Notifications\MessagePlan;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

#[Group('Tenants & leases', weight: 5)]
class LeaseController extends Controller
{
    /**
     * Move a tenant in.
     *
     * One step: creates the tenant and their lease (first bill one billing cycle after `start_date`),
     * marks the unit occupied, records an opening reading for every active meter on the move-in date,
     * and emails the tenant a portal invitation if an email is given (plus WhatsApp when connected).
     * The unit must be vacant or reserved. `messages` lists where the invitation goes, per channel
     * (empty without an email).
     */
    public function moveIn(MoveInRequest $request, Unit $unit, MessagePlan $plan): JsonResponse
    {
        Gate::authorize('create', [Lease::class, $unit]);

        MoveInSubmitted::dispatch($request->toData($unit->id));

        $tenant = $request->input('tenant.email') ? $unit->currentLease()->first()?->tenant()->first() : null;

        return response()->json(['message' => 'Tenant moved in.', 'messages' => $tenant ? $plan->forInvitation($tenant) : []], 202);
    }

    /**
     * Move a tenant out.
     *
     * Ends the lease on `end_date` and the unit becomes vacant. What the tenant still owes (or their
     * credit) stays on their statement; no more bills are created for this lease.
     */
    public function end(EndLeaseRequest $request, Lease $lease): JsonResponse
    {
        Gate::authorize('end', $lease);

        LeaseEndRequested::dispatch($lease->id, CarbonImmutable::parse($request->input('end_date')));

        return response()->json(['message' => 'Lease ended.'], 202);
    }

    /**
     * Bill now.
     *
     * Makes this tenant's due monthly bill straight away, without a full billing run: e.g. after the run
     * skipped it for a missing reading that's now entered, or the unit switched to a fixed amount. Issued
     * today, for the period that's due (e.g. 5 Nov – 4 Dec), and sent like every bill. One period at a time.
     * 422 when nothing is due yet (`bill_due` false), the tenant moved out, a reading is still missing, or
     * it's already billed. Returns the new bill's `invoice_id`; `messages` lists where it's sent.
     */
    public function bill(Request $request, Lease $lease, MessagePlan $plan): JsonResponse
    {
        Gate::authorize('bill', $lease);

        LeaseBillRequested::dispatch($lease->id, $request->user()->id);

        $invoice = Invoice::query()->where('lease_id', $lease->id)->latest('id')->firstOrFail();

        return response()->json([
            'message' => 'Bill made.',
            /** The new bill. */
            'invoice_id' => $invoice->id,
            'messages' => $plan->forTenant($lease->tenant()->firstOrFail()),
        ], 202);
    }

    /**
     * Change the rent.
     *
     * Sets a new monthly rent on a running lease. It applies from the next bill (including any
     * billing-day gap line); bills already issued keep their rent. To correct a bill that's already
     * been sent, re-bill it (`POST invoices/{id}/rebill`). Each change is kept in the rent history.
     */
    public function changeRent(ChangeRentRequest $request, Lease $lease): JsonResponse
    {
        Gate::authorize('update', $lease);

        LeaseRentChangeSubmitted::dispatch($lease->id, $request->monthlyRent(), $request->input('reason'), $request->user()->id);

        return response()->json(['message' => 'Rent changed.'], 202);
    }

    /**
     * Rent history.
     *
     * Every rent change on the lease, newest first, with who made it and why.
     */
    public function rentChanges(Lease $lease): JsonResponse
    {
        Gate::authorize('view', $lease);

        $changes = $lease->rentChanges()->with('changedBy:id,name')->get()->map(fn ($c) => [
            'id' => $c->id,
            'old_rent' => $c->old_rent,
            'new_rent' => $c->new_rent,
            'reason' => $c->reason,
            'changed_by' => $c->changedBy?->name,
            'created_at' => $c->created_at,
        ]);

        return response()->json(['data' => $changes]);
    }

    /**
     * Charges for this tenant.
     *
     * Each charge of the tenant's house at their next bill (rent not included) and whether they pay it:
     * `excluded` = excused on the next bill (`excluded_from` = the first bill it applies to), `charged_again_from`
     * = an excused spell that ends at the next bill. `history` lists every excused spell.
     */
    public function charges(Lease $lease, ChargeExclusionService $exclusions): JsonResponse
    {
        Gate::authorize('view', $lease);

        return response()->json(['data' => $exclusions->forLease($lease)]);
    }

    /**
     * Excuse from a charge.
     *
     * The tenant stops paying one of the property's charges (fixed or metered) from their next bill. A metered
     * charge then needs no readings; that first bill still carries the past month's usage if it was read. It
     * follows the tenant: the next tenant of the house pays it. To apply it to a bill already made, re-bill it.
     */
    public function excludeCharge(ExcludeChargeRequest $request, Lease $lease): JsonResponse
    {
        Gate::authorize('manageCharges', $lease);

        LeaseChargeExclusionSubmitted::dispatch($lease->id, (string) $request->input('charge_code'), $request->input('reason'), $request->user()->id);

        return response()->json(['message' => 'Tenant excused from the charge.'], 202);
    }

    /**
     * Charge again.
     *
     * Ends an excused spell from the tenant's next bill (a spell that hasn't reached a bill yet is simply
     * removed). Metered usage restarts on the bill after, from the reading at the restart.
     */
    public function includeCharge(Request $request, Lease $lease, string $chargeCode): JsonResponse
    {
        Gate::authorize('manageCharges', $lease);

        LeaseChargeInclusionRequested::dispatch($lease->id, $chargeCode, $request->user()->id);

        return response()->json(['message' => 'Tenant will be charged again.'], 202);
    }

    /**
     * Excused balances.
     *
     * Every amount excused on the lease, newest first, with who did it and why. `undone_at` set = put back.
     */
    public function balanceExcusals(Lease $lease): JsonResponse
    {
        Gate::authorize('view', $lease);

        $excusals = $lease->balanceExcusals()->with(['createdBy:id,name', 'undoneBy:id,name'])->latest('id')->get()->map(fn ($e) => [
            'id' => $e->id,
            'amount' => $e->amount,
            'reason' => $e->reason,
            'created_by' => $e->createdBy?->name,
            'created_at' => $e->created_at,
            'undone_by' => $e->undoneBy?->name,
            'undone_at' => $e->undone_at,
        ]);

        return response()->json(['data' => $excusals]);
    }

    /**
     * Excuse a balance.
     *
     * Writes off part or all of what the tenant owes, straight away (also after they moved out). It isn't a
     * payment: billed and collected stay the same; the balance, arrears and overdue amounts drop. The tenant
     * isn't messaged. 422 when they owe nothing or less than `amount`.
     */
    public function excuseBalance(ExcuseBalanceRequest $request, Lease $lease): JsonResponse
    {
        Gate::authorize('excuseBalance', $lease);

        BalanceExcusalSubmitted::dispatch($lease->id, $request->amount(), (string) $request->input('reason'), $request->user()->id);

        return response()->json(['message' => 'Balance excused.'], 202);
    }

    /**
     * Undo an excused balance.
     *
     * Puts the amount back on the tenant's balance; bills it settled are open again. Kept in the history.
     */
    public function undoBalanceExcusal(Request $request, Lease $lease, int $excusal): JsonResponse
    {
        Gate::authorize('excuseBalance', $lease);

        BalanceExcusalUndoRequested::dispatch($lease->id, $excusal, $request->user()->id);

        return response()->json(['message' => 'The amount is owed again.'], 202);
    }

    /**
     * Arrears adjustments.
     *
     * Every amount added to (+) or taken off (−) the tenant's balance by hand, newest first, with who did it and why.
     * `bill_note` = what the tenant sees on their bill; `billed_invoice` = the bill that showed it (null = not yet).
     * `undone_at` set = no longer counts.
     */
    public function balanceAdjustments(Lease $lease): JsonResponse
    {
        Gate::authorize('view', $lease);

        $adjustments = $lease->balanceAdjustments()->with(['createdBy:id,name', 'undoneBy:id,name', 'billedInvoice:id,invoice_number'])->latest('id')->get()->map(fn ($a) => [
            'id' => $a->id,
            'amount' => $a->amount,
            'reason' => $a->reason,
            'bill_note' => $a->bill_note,
            'billed_invoice' => $a->billedInvoice ? ['id' => $a->billedInvoice->id, 'invoice_number' => $a->billedInvoice->invoice_number] : null,
            'created_by' => $a->createdBy?->name,
            'created_at' => $a->created_at,
            'undone_by' => $a->undoneBy?->name,
            'undone_at' => $a->undone_at,
        ]);

        return response()->json(['data' => $adjustments]);
    }

    /**
     * Adjust arrears.
     *
     * Adds arrears to (positive `amount`) or takes them off (negative) the tenant's balance, e.g. arrears forgotten or
     * mistyped when an existing tenant was set up. Old bills never change: an addition shows as arrears on the next
     * bill; a reduction (at most what's owed) also lowers what's left on bills already sent. Works after moving out
     * too. The tenant isn't messaged. `bill_note` (additions only) is shown under the arrears on the next bill; `reason`
     * stays private. 422 for 0 or a reduction of more than is owed.
     */
    public function adjustBalance(AdjustBalanceRequest $request, Lease $lease): JsonResponse
    {
        Gate::authorize('adjustBalance', $lease);

        BalanceAdjustmentSubmitted::dispatch($lease->id, $request->amount(), (string) $request->input('reason'), $request->user()->id, $request->input('bill_note'));

        return response()->json(['message' => 'Arrears adjusted.'], 202);
    }

    /**
     * Undo an arrears adjustment.
     *
     * The amount no longer counts on the tenant's balance. Kept in the history.
     */
    public function undoBalanceAdjustment(Request $request, Lease $lease, int $adjustment): JsonResponse
    {
        Gate::authorize('adjustBalance', $lease);

        BalanceAdjustmentUndoRequested::dispatch($lease->id, $adjustment, $request->user()->id);

        return response()->json(['message' => 'Adjustment undone.'], 202);
    }
}
