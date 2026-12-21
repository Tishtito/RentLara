<?php

namespace App\Http\Controllers\Platform;

use App\Enums\NotificationChannel;
use App\Events\Commands\AccountMessagingBlockRequested;
use App\Events\Commands\SmsConnectionSubmitted;
use App\Events\Commands\SmsDisconnectRequested;
use App\Events\Commands\WhatsAppConnectionSubmitted;
use App\Events\Commands\WhatsAppDisconnectRequested;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\SaveDefaultSmsRequest;
use App\Http\Requests\Platform\SaveDefaultWhatsAppRequest;
use App\Http\Resources\DefaultSmsResource;
use App\Http\Resources\DefaultWhatsAppResource;
use App\Models\Account;
use App\Services\Sms\SmsConnectionService;
use App\Services\WhatsApp\WhatsAppConnectionService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Rentflow's default WhatsApp number and Africa's Talking account, used by every landlord who hasn't connected their
 * own (Rentflow pays for those messages), and turning WhatsApp / SMS off for one landlord.
 */
#[Group('Platform: messaging', weight: 20)]
class MessagingDefaultController extends Controller
{
    /**
     * Show the default WhatsApp number.
     *
     * `data` is null when none is set up. Never includes the token or app secret.
     */
    public function whatsapp(WhatsAppConnectionService $connections): JsonResponse
    {
        $default = $connections->default();

        return response()->json(['data' => $default ? new DefaultWhatsAppResource($default) : null]);
    }

    /**
     * Set the default WhatsApp number.
     *
     * Same fields as a landlord's own number (checked with Meta, 422 if refused). Leave `access_token` / `app_secret`
     * out to keep the stored ones. Landlords without their own number send from it straight away.
     */
    public function updateWhatsApp(SaveDefaultWhatsAppRequest $request): JsonResponse
    {
        WhatsAppConnectionSubmitted::dispatch($request->toData());

        return response()->json(['message' => "Rentflow's WhatsApp number saved."], 202);
    }

    /**
     * Turn the default WhatsApp number off.
     *
     * Landlords without their own number stop sending WhatsApp. Saving it again turns it back on.
     */
    public function destroyWhatsApp(): JsonResponse
    {
        WhatsAppDisconnectRequested::dispatch(null);

        return response()->json(['message' => "Rentflow's WhatsApp number turned off."], 202);
    }

    /**
     * Show the default SMS account.
     *
     * `data` is null when none is set up. Never includes the API key.
     */
    public function sms(SmsConnectionService $connections): JsonResponse
    {
        $default = $connections->default();

        return response()->json(['data' => $default ? new DefaultSmsResource($default) : null]);
    }

    /**
     * Set the default SMS account.
     *
     * Same fields as a landlord's own Africa's Talking account (checked with AT, 422 if refused). Leave `api_key` out
     * to keep the stored one. Landlords without their own account send from it straight away.
     */
    public function updateSms(SaveDefaultSmsRequest $request): JsonResponse
    {
        SmsConnectionSubmitted::dispatch($request->toData());

        return response()->json(['message' => "Rentflow's SMS account saved."], 202);
    }

    /**
     * Turn the default SMS account off.
     *
     * Landlords without their own account stop sending SMS. Saving it again turns it back on.
     */
    public function destroySms(): JsonResponse
    {
        SmsDisconnectRequested::dispatch(null);

        return response()->json(['message' => "Rentflow's SMS account turned off."], 202);
    }

    /**
     * Turn WhatsApp / SMS off or on for a landlord.
     *
     * Off = nothing goes out on that channel for this landlord (their own account or Rentflow's), and the landlord
     * can't turn it back on. On = back to the landlord's own choice.
     */
    public function block(Request $request, Account $account): JsonResponse
    {
        $data = $request->validate([
            /** whatsapp or sms */
            'channel' => ['required', Rule::in([NotificationChannel::WhatsApp->value, NotificationChannel::Sms->value])],
            'enabled' => ['required', 'boolean'],
        ]);

        AccountMessagingBlockRequested::dispatch(
            $account->id,
            NotificationChannel::from($data['channel']),
            $request->boolean('enabled'),
            $request->user()?->id,
        );

        $label = $data['channel'] === 'sms' ? 'SMS' : 'WhatsApp';

        return response()->json(['message' => $request->boolean('enabled') ? "{$label} turned back on." : "{$label} turned off for this landlord."], 202);
    }
}
