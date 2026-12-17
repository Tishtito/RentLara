<?php

namespace App\Http\Resources;

use App\Models\Invoice;
use App\Models\User;
use App\Services\Ledger\LeaseLedgerService;
use App\Services\Notifications\DeliveryError;
use App\Support\Money;
use App\Support\PaymentInstructions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Invoice */
class InvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_number' => $this->invoice_number,
            /** move_in (deposit + rent up to the first billing day), monthly (billing day) or adjustment. */
            'type' => $this->type,
            'lease_id' => $this->lease_id,
            'tenant_id' => $this->tenant_id,
            'unit_id' => $this->unit_id,
            'period_start' => $this->period_start?->toDateString(),
            'period_end' => $this->period_end?->toDateString(),
            'issue_date' => $this->issue_date?->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'current_charges' => $this->current_charges,
            'balance_brought_forward' => $this->balance_brought_forward,
            /**
             * Arrears added by hand that this bill is the first to carry, with the landlord's note to the tenant
             * (shown under the arrears line). Empty for most bills.
             *
             * @var list<array{amount: string, note: string}>
             */
            'arrears_notes' => $this->arrears_notes ?? [],
            'total_due' => $this->total_due,
            'amount_paid' => $this->amount_paid,
            /** Admin only: how much of this bill was excused (tenants just see less to pay). */
            'amount_excused' => $this->when($request->user() instanceof User, fn () => $this->amount_excused ?? '0.00'),
            /** What's still owed on this bill (0 when void). */
            'balance_remaining' => match (true) {
                $this->isVoid() => '0.00',
                // Lists: total − paid − excused (same answer, no ledger query per row).
                $request->route()?->getActionMethod() === 'index' => Money::fromCents(max(0, Money::toCents($this->amountToPay()) - Money::toCents($this->amount_paid))),
                default => app(LeaseLedgerService::class)->balanceRemaining($this->resource),
            },
            'status' => $this->status,
            'voided_at' => $this->voided_at,
            'void_reason' => $this->void_reason,
            'voided_by' => $this->whenLoaded('voidedBy', fn () => $this->voidedBy?->name),
            /** The void bill this one was re-made from (re-bill), else null. */
            'replaces_invoice_id' => $this->replaces_invoice_id,
            'replaces_invoice_number' => $this->whenLoaded('replaces', fn () => $this->replaces?->invoice_number),
            /** The bill that replaced this void one (re-bill): only on GET invoices/{id}. */
            'replaced_by' => $this->whenLoaded('replacedBy', fn () => $this->replacedBy ? [
                'id' => $this->replacedBy->id,
                'invoice_number' => $this->replacedBy->invoice_number,
            ] : null),
            'sent_at' => $this->sent_at,
            'items' => InvoiceItemResource::collection($this->whenLoaded('items')),
            'tenant' => $this->whenLoaded('tenant', fn () => [
                'id' => $this->tenant->id,
                'full_name' => trim("{$this->tenant->first_name} {$this->tenant->last_name}"),
                'phone' => $this->tenant->phone,
                'email' => $this->tenant->email,
            ]),
            'unit' => $this->whenLoaded('unit', fn () => [
                'id' => $this->unit->id,
                'unit_number' => $this->unit->unit_number,
                'property_name' => $this->unit->property?->name,
            ]),
            /** How to pay, worded for this house (null when the property has no payment details): one bill only, not lists. */
            'payment_instructions' => $this->when(
                $this->relationLoaded('unit') && $this->unit?->relationLoaded('property')
                    && array_key_exists('payment_details', $this->unit->property?->getAttributes() ?? []),
                fn () => PaymentInstructions::for($this->unit->property->payment_details, $this->unit->unit_number),
            ),
            /** Every time the bill was sent (newest first): only on GET invoices/{id}. */
            'deliveries' => $this->whenLoaded('notificationDeliveries', fn () => $this->notificationDeliveries->map(fn ($d) => [
                'id' => $d->id,
                /** bill_issued (automatic) or bill_resent (sent again by hand) */
                'type' => $d->type,
                'channel' => $d->channel,
                'recipient' => $d->recipient,
                'status' => $d->status,
                'error' => $d->error === null ? null : DeliveryError::redact($d->error),
                'sent_at' => $d->sent_at,
                'delivered_at' => $d->delivered_at,
                'created_at' => $d->created_at,
            ])->values()),
        ];
    }
}
