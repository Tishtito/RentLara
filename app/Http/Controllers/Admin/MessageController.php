<?php

namespace App\Http\Controllers\Admin;

use App\Events\Commands\FailedMessageResendRequested;
use App\Events\Commands\FailedMessagesResendRequested;
use App\Events\Commands\MessageDismissalRequested;
use App\Events\Commands\MessageDismissalUndoRequested;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminDeliveryResource;
use App\Models\NotificationDelivery;
use App\Services\Notifications\FailedMessages;
use App\Services\Notifications\MessagePlan;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

#[Group('Messages', weight: 8)]
class MessageController extends Controller
{
    public function __construct(private FailedMessages $messages) {}

    /**
     * Failed messages.
     *
     * Bills, receipts and WhatsApp invitations that didn't reach the tenant and still need attention, newest first,
     * limited to the properties you can see. `failure` says why; `blocked` what to fix before it can be resent.
     */
    public function failed(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', NotificationDelivery::class);
        $filters = $request->validate([
            /** Tenant name or unit. */
            'search' => ['nullable', 'string', 'max:100'],
            /** email or whatsapp */
            'channel' => ['nullable', 'in:email,whatsapp,sms'],
        ]);

        return AdminDeliveryResource::collection($this->messages->list($request->user(), $filters));
    }

    /**
     * Show a message.
     *
     * One message with every try (`tries`) and the exact error from WhatsApp or the mail server.
     */
    public function show(Request $request, int $message): AdminDeliveryResource
    {
        Gate::authorize('viewAny', NotificationDelivery::class);

        return new AdminDeliveryResource($this->messages->find($request->user(), $message)->load('tries'));
    }

    /**
     * Resend a failed message.
     *
     * To the tenant's current email or phone. 422 (with what to fix) when it can't be sent.
     */
    public function resend(Request $request, int $message): JsonResponse
    {
        Gate::authorize('manage', NotificationDelivery::class);
        $delivery = $this->messages->find($request->user(), $message);

        FailedMessageResendRequested::dispatch($delivery->id);

        return response()->json([
            'message' => 'Resending.',
            'messages' => [MessagePlan::sending($delivery->channel, $this->messages->recipient($delivery))],
        ], 202);
    }

    /**
     * Resend all failed messages.
     *
     * Everything on the list that can be sent. `messages` gives how many go out per channel (`count`), and which are
     * skipped (`sending: false`) and why (`note`).
     */
    public function resendAll(Request $request): JsonResponse
    {
        Gate::authorize('manage', NotificationDelivery::class);
        $plan = $this->messages->plan($request->user());

        FailedMessagesResendRequested::dispatch($request->user()->id);

        return response()->json(['message' => 'Resending failed messages.', 'messages' => $plan], 202);
    }

    /**
     * Dismiss a failed message.
     *
     * Takes it off the list without sending it (e.g. the tenant was told in person).
     */
    public function dismiss(Request $request, int $message): JsonResponse
    {
        Gate::authorize('manage', NotificationDelivery::class);

        MessageDismissalRequested::dispatch($this->messages->find($request->user(), $message)->id, $request->user()->id);

        return response()->json(['message' => 'Message dismissed.'], 202);
    }

    /**
     * Undo a dismissal.
     */
    public function restore(Request $request, int $message): JsonResponse
    {
        Gate::authorize('manage', NotificationDelivery::class);

        MessageDismissalUndoRequested::dispatch($this->messages->find($request->user(), $message)->id);

        return response()->json(['message' => 'Back on the list.'], 202);
    }
}
