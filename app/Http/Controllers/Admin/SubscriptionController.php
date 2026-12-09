<?php

namespace App\Http\Controllers\Admin;

use App\Enums\SystemRole;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionChange;
use App\Services\Subscriptions\SubscriptionService;
use App\Support\CurrentAccount;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Billing settings', weight: 6)]
class SubscriptionController extends Controller
{
    /**
     * Show the account's Rentflow subscription.
     *
     * State, price, end date and past renewals. Owners only; Rentflow changes it.
     */
    public function show(Request $request, CurrentAccount $context, SubscriptionService $subscriptions): JsonResponse
    {
        $user = $request->user();
        abort_unless($context->has(), 422, 'Choose an account (X-Account-Id).');
        abort_unless($user->isSuperAdmin() || $user->hasRole(SystemRole::Owner->value), 403, 'Only account owners can see the subscription.');

        $subscription = $subscriptions->for($context->id());

        return response()->json(['data' => [
            ...$subscriptions->state($context->id())->toArray(),
            'price' => $subscription?->price,
            'period_months' => $subscription?->period_months,
            'renewals' => $subscriptions->history($context->id(), 'renewed')->map(fn (SubscriptionChange $c) => [
                'id' => $c->id,
                'price' => $c->price,
                'starts_on' => $c->starts_on->toDateString(),
                'ends_on' => $c->ends_on->toDateString(),
                'reference' => $c->reference,
                'renewed_at' => $c->created_at,
            ])->values(),
        ]]);
    }
}
