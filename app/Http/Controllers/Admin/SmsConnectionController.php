<?php

namespace App\Http\Controllers\Admin;

use App\Enums\NotificationChannel;
use App\Events\Commands\MessagingChannelToggleRequested;
use App\Events\Commands\SmsConnectionSubmitted;
use App\Events\Commands\SmsDisconnectRequested;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreSmsConnectionRequest;
use App\Http\Resources\SmsConnectionResource;
use App\Models\SmsConnection;
use App\Services\Messaging\Senders;
use App\Services\Sms\SmsConnectionService;
use App\Support\CurrentAccount;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

#[Group('SMS', weight: 4)]
class SmsConnectionController extends Controller
{
    /**
     * Show the SMS setup.
     *
     * `data` = the landlord's own Africa's Talking account (null if none) with the delivery report URL to paste into
     * Africa's Talking. `using` says what tenants get SMS from: `own`, `default` (Rentflow's account, sender in
     * `default`), `off` (turned off by the landlord), `blocked` (turned off by Rentflow) or null (nothing set up).
     */
    public function show(SmsConnectionService $connections, Senders $senders): JsonResponse
    {
        Gate::authorize('view', SmsConnection::class);

        $own = $connections->current();

        return response()->json([
            'data' => $own ? new SmsConnectionResource($own) : null,
            ...$senders->status(NotificationChannel::Sms),
        ]);
    }

    /**
     * Turn SMS on or off.
     *
     * Off = no SMS to tenants at all (neither your own account nor Rentflow's). 422 when Rentflow has turned SMS off
     * for this account.
     */
    public function status(Request $request, CurrentAccount $context): JsonResponse
    {
        Gate::authorize('update', SmsConnection::class);
        $request->validate(['enabled' => ['required', 'boolean']]);
        abort_unless($context->has(), 422, 'Choose an account with the X-Account-Id header.');

        MessagingChannelToggleRequested::dispatch($context->id(), NotificationChannel::Sms, $request->boolean('enabled'));

        return response()->json(['message' => $request->boolean('enabled') ? 'SMS turned on.' : 'SMS turned off.'], 202);
    }

    /**
     * Connect SMS.
     *
     * Saves the landlord's own Africa's Talking username, API key and sender ID. They're checked with Africa's
     * Talking first (422 if refused). From then on new bills, payment receipts and tenant invitations also go out by
     * SMS to tenants who get SMS (see docs/SMS.md); each SMS is paid from the landlord's Africa's Talking balance.
     * Send it again to update; leave `api_key` out to keep the stored one.
     */
    public function update(StoreSmsConnectionRequest $request): JsonResponse
    {
        Gate::authorize('update', SmsConnection::class);

        SmsConnectionSubmitted::dispatch($request->toData());

        return response()->json(['message' => 'SMS connected.'], 202);
    }

    /**
     * Disconnect your own SMS account.
     *
     * Stops sending from your own Africa's Talking account: tenants then get SMS from Rentflow's default account, if
     * there is one. The details are kept so it can be switched back on by connecting again.
     */
    public function destroy(CurrentAccount $context): JsonResponse
    {
        Gate::authorize('update', SmsConnection::class);
        abort_unless($context->has(), 422, 'Choose an account with the X-Account-Id header.');

        SmsDisconnectRequested::dispatch($context->id());

        return response()->json(['message' => 'SMS disconnected.'], 202);
    }
}
