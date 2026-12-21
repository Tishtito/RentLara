<?php

namespace App\Http\Controllers;

use App\Enums\NotificationChannel;
use App\Events\Commands\SmsStatusesReceived;
use App\Models\Account;
use App\Services\Messaging\DefaultSenderWebhooks;
use App\Services\Sms\SmsConnectionService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Called by Africa's Talking, not by people: one delivery report URL per landlord. */
#[Group('Webhooks', weight: 9)]
class SmsWebhookController extends Controller
{
    /**
     * SMS delivery reports.
     *
     * Africa's Talking posts each SMS's final status here (form fields `id`, `status`, `failureReason`…). The URL
     * holds the landlord's own random token (AT doesn't sign requests); a wrong token gets 404.
     *
     * @unauthenticated
     */
    public function store(Request $request, Account $account, string $token, SmsConnectionService $connections): JsonResponse
    {
        abort_unless($connections->verifyWebhookToken($account, $token), 404);

        if ($report = $this->report($request)) {
            SmsStatusesReceived::dispatch($account->id, [$report]);
        }

        return response()->json(['received' => true]);
    }

    /**
     * SMS delivery reports (Rentflow's default account).
     *
     * Like the landlord one, for Rentflow's default Africa's Talking account (URL from Platform → Messaging → Default
     * accounts). Each report is applied to the landlord whose SMS it is; a wrong token gets 404.
     *
     * @unauthenticated
     */
    public function storeDefault(Request $request, string $token, SmsConnectionService $connections, DefaultSenderWebhooks $webhooks): JsonResponse
    {
        abort_unless($connections->verifyDefaultWebhookToken($token), 404);

        if ($report = $this->report($request)) {
            foreach ($webhooks->byAccount(NotificationChannel::Sms, [$report]) as $accountId => $reports) {
                SmsStatusesReceived::dispatch($accountId, $reports);
            }
        }

        return response()->json(['received' => true]);
    }

    /** @return array{id: string, status: string, failureReason: mixed}|null */
    private function report(Request $request): ?array
    {
        $id = $request->input('id');
        $status = $request->input('status');

        return is_string($id) && $id !== '' && is_string($status)
            ? ['id' => $id, 'status' => $status, 'failureReason' => $request->input('failureReason')]
            : null;
    }
}
