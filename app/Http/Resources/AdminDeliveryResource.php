<?php

namespace App\Http\Resources;

use App\Models\Invoice;
use App\Models\NotificationAttempt;
use App\Models\Payment;
use App\Services\Notifications\DeliveryError;
use App\Services\Notifications\FailedMessages;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One message to a tenant as the landlord sees it. Never `payload` (invitation tokens). @mixin \App\Models\NotificationDelivery */
class AdminDeliveryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $messages = app(FailedMessages::class);
        $about = $this->notifiable;
        $unit = match (true) {
            $about instanceof Invoice => $about->unit,
            $about instanceof Payment => $about->lease?->unit,
            default => $this->tenant?->activeLease?->unit,
        };
        $failed = $this->status === 'failed';
        $last = $failed && $this->latestAttempt?->status === 'failed' ? $this->latestAttempt : null;
        // Failed before tries were recorded (or never tried): all there is is the one line.
        $stored = $failed && ! $last && $this->error ? DeliveryError::fromStored($this->error, $this->channel) : null;

        return [
            'id' => $this->id,
            /** bill_issued, bill_resent, payment_receipt or tenant_invitation */
            'type' => $this->type,
            'channel' => $this->channel,
            /** Where it was sent. */
            'recipient' => $this->recipient,
            /** Where a resend would go: the tenant's email / phone now. */
            'send_to' => $messages->recipient($this->resource),
            /** queued, sent, delivered or failed */
            'status' => $this->status,
            'tenant' => $this->tenant ? ['id' => $this->tenant->id, 'full_name' => trim("{$this->tenant->first_name} {$this->tenant->last_name}")] : null,
            'unit_number' => $unit?->unit_number,
            'property_name' => $unit?->property?->name,
            /** Bill or receipt number. */
            'reference' => match (true) {
                $about instanceof Invoice => $about->invoice_number,
                $about instanceof Payment => $about->receipt_number,
                default => null,
            },
            'invoice_id' => $about instanceof Invoice ? $about->id : null,
            /** Why it failed: who refused it (whatsapp, email or rentflow), their code and their words. */
            'failure' => $failed ? [
                'source' => $last?->source ?? $stored?->source ?? 'rentflow',
                'code' => $last?->error_code ?? $stored?->code,
                'message' => $last?->message ?? $stored?->message ?? DeliveryError::UNEXPECTED,
            ] : null,
            /** Why it can't be resent and what to fix first (status, void, invitation, whatsapp or contact), else null. */
            'blocked' => $messages->blocked($this->resource),
            'attempts' => $this->attempts,
            'created_at' => $this->created_at,
            /** When it last changed (failed). */
            'updated_at' => $this->updated_at,
            'dismissed_at' => $this->dismissed_at,
            /** Every try, newest first: only on GET messages/{id}. */
            'tries' => $this->whenLoaded('tries', fn () => $this->tries->map(fn (NotificationAttempt $a) => [
                'id' => $a->id,
                /** sent or failed */
                'status' => $a->status,
                'recipient' => $a->recipient,
                'source' => $a->source,
                'code' => $a->error_code,
                'http_status' => $a->http_status,
                'message' => $a->message,
                /** WhatsApp's other fields: type, subcode, details, trace_id… */
                'details' => (object) ($a->details ?? []),
                'created_at' => $a->created_at,
            ])->values()),
        ];
    }
}
