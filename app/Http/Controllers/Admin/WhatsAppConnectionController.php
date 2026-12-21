<?php

namespace App\Http\Controllers\Admin;

use App\Enums\NotificationChannel;
use App\Events\Commands\MessagingChannelToggleRequested;
use App\Events\Commands\WhatsAppConnectionSubmitted;
use App\Events\Commands\WhatsAppDisconnectRequested;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreWhatsAppConnectionRequest;
use App\Http\Resources\WhatsAppConnectionResource;
use App\Models\WhatsAppConnection;
use App\Services\Messaging\Senders;
use App\Services\WhatsApp\WhatsAppConnectionService;
use App\Support\CurrentAccount;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

#[Group('WhatsApp', weight: 4)]
class WhatsAppConnectionController extends Controller
{
    /**
     * Show the WhatsApp setup.
     *
     * `data` = the landlord's own WhatsApp Business number (null if none) with the webhook URL and verify token to paste
     * into the Meta app. `using` says what tenants get messages from: `own`, `default` (Rentflow's number, shown in
     * `default`), `off` (turned off by the landlord), `blocked` (turned off by Rentflow) or null (nothing set up).
     */
    public function show(WhatsAppConnectionService $connections, Senders $senders): JsonResponse
    {
        Gate::authorize('view', WhatsAppConnection::class);

        $own = $connections->current();

        return response()->json([
            'data' => $own ? new WhatsAppConnectionResource($own) : null,
            ...$senders->status(NotificationChannel::WhatsApp),
        ]);
    }

    /**
     * Turn WhatsApp on or off.
     *
     * Off = no WhatsApp messages to tenants at all (neither your own number nor Rentflow's). 422 when Rentflow has turned
     * WhatsApp off for this account.
     */
    public function status(Request $request, CurrentAccount $context): JsonResponse
    {
        Gate::authorize('update', WhatsAppConnection::class);
        $request->validate(['enabled' => ['required', 'boolean']]);
        abort_unless($context->has(), 422, 'Choose an account with the X-Account-Id header.');

        MessagingChannelToggleRequested::dispatch($context->id(), NotificationChannel::WhatsApp, $request->boolean('enabled'));

        return response()->json(['message' => $request->boolean('enabled') ? 'WhatsApp turned on.' : 'WhatsApp turned off.'], 202);
    }

    /**
     * Connect a WhatsApp number.
     *
     * Saves the landlord's WhatsApp Cloud API credentials from their own Meta app. They're checked
     * with Meta first (422 if Meta rejects them). From then on every new bill is also sent on
     * WhatsApp, using the approved `rentflow_bill_issued` template, every tenant invitation with
     * `rentflow_tenant_invitation` and every payment receipt with `rentflow_payment_receipt`
     * (see docs/WHATSAPP.md). Send it again to update;
     * leave `access_token` / `app_secret` out to keep the stored ones.
     */
    public function update(StoreWhatsAppConnectionRequest $request): JsonResponse
    {
        Gate::authorize('update', WhatsAppConnection::class);

        WhatsAppConnectionSubmitted::dispatch($request->toData());

        return response()->json(['message' => 'WhatsApp connected.'], 202);
    }

    /**
     * Disconnect your own WhatsApp number.
     *
     * Stops sending from your own number: tenants then get WhatsApp from Rentflow's default number, if there is one.
     * The credentials are kept so it can be switched back on by connecting again.
     */
    public function destroy(CurrentAccount $context): JsonResponse
    {
        Gate::authorize('update', WhatsAppConnection::class);
        abort_unless($context->has(), 422, 'Choose an account with the X-Account-Id header.');

        WhatsAppDisconnectRequested::dispatch($context->id());

        return response()->json(['message' => 'WhatsApp disconnected.'], 202);
    }
}
