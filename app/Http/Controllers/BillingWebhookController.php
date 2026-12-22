<?php

namespace App\Http\Controllers;

use App\Support\Billing\StripeWebhookHandler;
use App\Support\Billing\ReferralsProLaunchCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Receive billing-provider webhook events.
 */
class BillingWebhookController extends Controller
{
    /**
     * Apply Stripe webhook events that affect tenant billing access.
     */
    public function store(Request $request, StripeWebhookHandler $handler): JsonResponse
    {
        $handler->handle($request);

        return response()->json(['received' => true]);
    }

    /** Receive commercial events through the separately bound Stripe endpoint. */
    public function commercial(Request $request, StripeWebhookHandler $handler, ReferralsProLaunchCatalog $catalog): JsonResponse
    {
        abort_unless(app()->environment('production'), 404);
        $secret = $catalog->commercialWebhookSecret();
        abort_unless($secret !== null, 503);
        $handler->handle($request, $secret);

        return response()->json(['received' => true]);
    }
}
