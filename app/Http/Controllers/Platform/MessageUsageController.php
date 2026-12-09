<?php

namespace App\Http\Controllers\Platform;

use App\Events\Commands\WhatsAppPriceSubmitted;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\SaveWhatsAppPriceRequest;
use App\Services\Messaging\WhatsAppPrices;
use App\Services\Platform\MessageUsage;
use App\Support\UsageMonth;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Platform', weight: 20)]
class MessageUsageController extends Controller
{
    /**
     * Messages and WhatsApp cost per landlord.
     *
     * Emails and WhatsApp messages sent to tenants in a month (Nairobi time). `estimated_cost` (USD) is WhatsApp
     * messages × the price list; `reported` is what Meta says, in the landlord's Meta currency.
     */
    public function index(Request $request, MessageUsage $usage): JsonResponse
    {
        $request->validate([
            /**
             * Default: this month.
             *
             * @example 2026-11
             */
            'month' => ['nullable', 'date_format:Y-m', 'after_or_equal:2020-01'],
        ]);

        $month = $request->query('month');

        return response()->json(['data' => $usage->forMonth($month ? UsageMonth::of($month) : UsageMonth::current())]);
    }

    /**
     * WhatsApp prices.
     *
     * Meta's price per message in US dollars, by category, with the history.
     */
    public function prices(WhatsAppPrices $prices): JsonResponse
    {
        return response()->json(['data' => $prices->all()]);
    }

    /**
     * Change a WhatsApp price.
     *
     * Applies to messages sent from `effective_from`; earlier ones keep their price.
     */
    public function updatePrice(SaveWhatsAppPriceRequest $request): JsonResponse
    {
        WhatsAppPriceSubmitted::dispatch($request->string('category')->value(), (string) $request->input('price'), $request->string('effective_from')->value());

        return response()->json(['message' => 'Saved.'], 202);
    }
}
