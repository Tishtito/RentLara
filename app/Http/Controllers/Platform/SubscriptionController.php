<?php

namespace App\Http\Controllers\Platform;

use App\Events\Commands\SubscriptionNoticeResendRequested;
use App\Events\Commands\SubscriptionRemovalRequested;
use App\Events\Commands\SubscriptionRenewalSubmitted;
use App\Events\Commands\SubscriptionSubmitted;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\RenewSubscriptionRequest;
use App\Http\Requests\Platform\SaveSubscriptionRequest;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A landlord's subscription is read with its account (`GET platform/accounts/{id}`). */
#[Group('Platform', weight: 20)]
class SubscriptionController extends Controller
{
    /**
     * Set up or edit a landlord's subscription.
     *
     * Their own price, length, dates and grace days. After the end date and the grace days the landlord's account
     * is view only. Sends no email.
     */
    public function update(SaveSubscriptionRequest $request, int $account): JsonResponse
    {
        SubscriptionSubmitted::dispatch($request->toData($account));

        return response()->json(['message' => 'Saved.'], 202);
    }

    /**
     * Renew a landlord's subscription.
     *
     * Records what they paid and the new dates, restores full access and emails the landlord.
     */
    public function renew(RenewSubscriptionRequest $request, int $account): JsonResponse
    {
        SubscriptionRenewalSubmitted::dispatch($request->toData($account));

        return response()->json(['message' => 'Renewed. The landlord is being emailed.'], 202);
    }

    /**
     * Remove a landlord's subscription.
     *
     * The landlord is no longer limited and gets no more subscription emails. The history stays.
     */
    public function destroy(Request $request, int $account): JsonResponse
    {
        SubscriptionRemovalRequested::dispatch($account, $request->user()->id);

        return response()->json(['message' => 'Removed.'], 202);
    }

    /** Send a subscription email again. */
    public function resendNotice(int $account, int $notice): JsonResponse
    {
        SubscriptionNoticeResendRequested::dispatch($account, $notice);

        return response()->json(['message' => 'Sending.'], 202);
    }
}
