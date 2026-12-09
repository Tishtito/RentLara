<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Subscriptions\SubscriptionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A landlord whose subscription has ended (and its grace period) can look but not change anything: writes answer 402.
 * Put it after `account`. Super admins are never limited; tenants aren't affected (not on portal routes).
 */
class EnsureSubscription
{
    /** Writes still allowed: looking after your own login. */
    private const ALLOWED = ['api/admin/auth/*'];

    public function __construct(private SubscriptionService $subscriptions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $request->isMethodSafe() && ! $request->is(...self::ALLOWED)
            && $user instanceof User && ! $user->isSuperAdmin()
            && $this->subscriptions->state((int) $user->account_id)->hasEnded()) {
            return response()->json([
                'message' => 'Your Rentflow subscription has ended, so your account is view only. Contact Rentflow to renew.',
                'code' => 'subscription_ended',
            ], 402);
        }

        return $next($request);
    }
}
