<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Http\Controllers\IqHandoverController;
use App\Http\Controllers\IqPublisherReleaseController;
use App\Http\Controllers\IqPublisherTrustController;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use DomainException;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/** Run the first-purchase and renewal path for approved test-only commercial prices. */
final class CommercialStripeBilling
{
    public const AGREEMENT_METADATA = 'foomake_commercial_agreement';
    public const CHECKOUT_QUOTE_METADATA = 'foomake_commercial_quote';

    /** Keep the live provider adapter separate from the decision to accept new orders. */
    public static function liveMode(): bool
    {
        return app()->environment('production') && config('services.stripe.commercial_live') === true
            && preg_match('/^(?:sk|rk)_live_/', (string) config('services.stripe.secret')) === 1;
    }

    /** Allow reconciliation and lifecycle work even when new sales are paused. */
    public static function enabled(): bool
    {
        return self::liveMode() || (app()->environment(['local', 'testing'])
            && preg_match('/^(?:sk|rk)_test_/', (string) config('services.stripe.secret')) === 1
            && is_array(json_decode((string) config('services.stripe.commercial_test_prices'), true)));
    }

    /** Require explicit sales approval separately from the production billing runtime. */
    public static function liveSalesEnabled(): bool
    {
        if (! self::liveMode() || config('services.stripe.commercial_live_sales') !== true
            || ! IqPublisherReleaseController::approvedStable()) {
            return false;
        }
        $trust = app(IqPublisherTrustController::class);

        return $trust->productionKey('entitlement') !== null && $trust->productionKey('release') !== null
            && app(ReferralsProLaunchCatalog::class)->commercialWebhookSecret() !== null;
    }

    /** Reconcile the exact test Checkout without removing any paid agreement or financial history. */
    public function handoverCheckoutProgress(string $agreementId, string $checkoutId): string
    {
        $agreement = DB::table('commercial_billing_agreements')->where('id', $agreementId)
            ->where('stripe_checkout_id', $checkoutId)->first();
        if (! $agreement || ! $agreement->source_quote_id || ! str_starts_with($checkoutId, self::liveMode() ? 'cs_live_' : 'cs_test_')) {
            return 'pending';
        }
        $quote = DB::table('iq_checkout_quotes')->where('id', $agreement->source_quote_id)->first();
        if (! $quote || ($quote->handover_id === null && $quote->price_schedule === null)) {
            return 'pending';
        }
        if ($agreement->paid_through !== null) {
            return 'succeeded';
        }
        $checkout = $this->stripe()->get('checkout/sessions/' . rawurlencode($checkoutId));
        if (! $checkout->successful() || $checkout->json('livemode') !== self::liveMode() || $checkout->json('id') !== $checkoutId
            || $checkout->json('mode') !== 'subscription' || (self::liveMode()
                && ($checkout->json('client_reference_id') !== $agreementId
                    || $checkout->json('metadata.' . self::AGREEMENT_METADATA) !== $agreementId))) {
            throw new RuntimeException('Stripe could not confirm the handover Checkout.');
        }
        if ($checkout->json('status') === 'open') {
            return 'action_required';
        }
        if ($checkout->json('status') !== 'expired' || $checkout->json('payment_status') !== 'unpaid'
            || ! array_key_exists('subscription', $checkout->json()) || $checkout->json('subscription') !== null
            || ! array_key_exists('invoice', $checkout->json()) || $checkout->json('invoice') !== null) {
            return 'processing';
        }

        return DB::transaction(function () use ($agreement, $checkoutId, $quote): string {
            DB::table('tenants')->where('id', $agreement->tenant_id)->lockForUpdate()->firstOrFail();
            $quotes = DB::table('iq_checkout_quotes')->where('id', $quote->id);
            if ($quotes->lockForUpdate()->firstOrFail()->checkout_closed_at !== null) {
                return 'canceled';
            }
            $agreements = DB::table('commercial_billing_agreements')->where('id', $agreement->id)
                ->where('source_quote_id', $quote->id)->where('stripe_checkout_id', $checkoutId);
            $current = $agreements->lockForUpdate()->first();
            $transition = $quote->handover_id !== null
                ? DB::table('iq_client_handovers')->where('id', $quote->handover_id)
                    ->where('recipient_tenant_id', $agreement->tenant_id)->whereNull('paid_at')
                : null;
            if (! $current || $current->paid_through !== null || $current->stripe_subscription_id !== null
                || $current->last_paid_invoice_id !== null || ($transition && ! $transition->lockForUpdate()->first())) {
                return 'processing';
            }
            $quotes->update(['checkout_closed_at' => now()->timestamp, 'expired_stripe_checkout_id' => $checkoutId]);
            $transition?->update(['checkout_started_at' => null]);
            if (DB::table('commercial_cutoff_subscriptions')->where('agreement_id', $current->id)->exists()) {
                $agreements->update(['source_quote_id' => null, 'stripe_checkout_id' => null, 'stripe_checkout_url' => null]);
            } elseif (! DB::table('iq_commercial_allocations')->where('agreement_id', $current->id)->exists()) {
                $agreements->delete();
            } else {
                throw new RuntimeException('Unpaid Checkout unexpectedly has active allocations.');
            }

            return 'canceled';
        }, 3);
    }

    /** Recover a live Checkout reference from a verified webhook after an interrupted HTTP response. */
    public function bindLiveCheckout(array $checkout, string $agreementId): void
    {
        $id = $checkout['id'] ?? null;
        $quoteId = data_get($checkout, 'metadata.' . self::CHECKOUT_QUOTE_METADATA);
        if (! self::liveMode() || ! is_string($id) || ! str_starts_with($id, 'cs_live_') || ! is_string($quoteId)
            || ($checkout['livemode'] ?? null) !== true || ($checkout['client_reference_id'] ?? null) !== $agreementId
            || ($checkout['mode'] ?? null) !== 'subscription') {
            return;
        }
        DB::transaction(function () use ($checkout, $agreementId, $id, $quoteId): void {
            $agreements = DB::table('commercial_billing_agreements')->where('id', $agreementId)->where('source_quote_id', $quoteId);
            $agreement = (clone $agreements)->lockForUpdate()->first();
            $quote = $agreement ? DB::table('iq_checkout_quotes')->where('id', $quoteId)->where('tenant_id', $agreement->tenant_id)->first() : null;
            if (! $quote || $quote->checkout_closed_at !== null || ! $quote->checkout_authorized_at
                || (int) $quote->checkout_authorized_at >= (int) $quote->expires_at
                || ($checkout['expires_at'] ?? null) !== (int) $quote->checkout_authorized_at + 3600
                || ($checkout['currency'] ?? null) !== $agreement->currency
                || ($checkout['amount_subtotal'] ?? null) !== (int) $quote->amount) {
                return;
            }
            $agreements->whereNull('stripe_checkout_id')->update(['stripe_checkout_id' => $id]);
        }, 3);
    }

    /** Return the live product allocations in saved order, including disconnected seats. */
    public static function seatAllocations(object $agreement): Builder
    {
        return DB::table('iq_commercial_allocations as seat')
            ->join('iq_installations as site', 'site.id', '=', 'seat.installation_id')
            ->where('seat.agreement_id', $agreement->id)->where('site.tenant_id', $agreement->tenant_id)
            ->whereNull('seat.deactivated_at')->orderBy('seat.priority_position')->orderBy('seat.issued_at')->orderBy('site.id');
    }

    /** Advance the product allocation revision while holding the owning agreement lock. */
    public static function nextAllocationRevision(object $agreement): int
    {
        $latest = DB::table('iq_commercial_allocations')->where('agreement_id', $agreement->id)->max('assignment_revision');
        $revision = max((int) $agreement->allocation_revision, (int) $latest) + 1;
        DB::table('commercial_billing_agreements')->where('id', $agreement->id)->update(['allocation_revision' => $revision]);

        return $revision;
    }

    /**
     * Read the authorized upcoming reduction separately from the current paid allowance.
     *
     * @return array{quantity: int, effective_at: int}|null
     */
    public static function pendingSeatReduction(object $agreement, bool $lock = false): ?array
    {
        $query = DB::table('iq_billing_changes')->where('agreement_id', $agreement->id)
            ->whereIn('state', ['processing', 'scheduled']);
        $change = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($change === null) {
            return null;
        }
        $terms = json_decode($change->terms, true, flags: JSON_THROW_ON_ERROR);

        return ($terms['scheduled'] ?? false) && is_int($terms['quantity'] ?? null) && is_int($terms['prior_end'] ?? null)
            && $terms['quantity'] > 0 && $terms['quantity'] < (int) $agreement->quantity
            ? ['quantity' => $terms['quantity'], 'effective_at' => $terms['prior_end']] : null;
    }

    /** Apply extra production deactivations at the verified renewal boundary in saved order. */
    private function applySeatReduction(object $agreement, object $change, int $quantity, int $effectiveAt): void
    {
        $overflow = self::seatAllocations($agreement)->where('site.environment', 'production')
            ->lockForUpdate()->pluck('site.id')->slice($quantity)->values()->all();
        if ($overflow === []) {
            return;
        }
        $revision = self::nextAllocationRevision($agreement);
        DB::table('iq_commercial_allocations')->where('agreement_id', $agreement->id)->whereIn('installation_id', $overflow)
            ->update(['assignment_revision' => $revision, 'deactivated_at' => $effectiveAt]);
        DB::table('iq_billing_changes')->where('id', $change->id)
            ->update(['deactivated_site_ids' => json_encode($overflow, JSON_THROW_ON_ERROR)]);
    }

    /** Derive one bounded grace deadline from an observed unpaid next renewal. */
    public static function graceEndsAt(?object $agreement, int $now): int
    {
        if (! $agreement || ! $agreement->renewal_failure_invoice_id || (bool) $agreement->cancel_at_period_end
            || ($agreement->renewal_cutoff_canceled_at ?? null) !== null
            || (int) $agreement->paid_through <= 0 || (int) $agreement->renewal_failure_period_end <= (int) $agreement->paid_through
            || (int) $agreement->renewal_failure_first_at <= 0 || (int) $agreement->renewal_failure_first_at > $now) {
            return 0;
        }

        return min((int) $agreement->renewal_failure_period_end, (int) $agreement->renewal_failure_first_at + 7 * 86400);
    }

    /** Reserve one agreement per tenant and start Stripe-hosted Checkout. */
    public function start(Tenant $tenant, string $currency, string $interval, int $quantity, ?object $quote = null): string
    {
        $stripe = $this->stripe();
        $schedule = $quote->price_schedule ?? null;
        $authorizedAt = (int) ($quote->checkout_authorized_at ?? 0);
        if (self::liveMode()) {
            if (! self::liveSalesEnabled() || ! $quote || ! is_string($schedule) || $authorizedAt <= 0
                || $authorizedAt > now()->timestamp || $authorizedAt >= (int) $quote->expires_at) {
                throw new RuntimeException('This live Checkout is not authorized.');
            }
            $terms = $this->quote($currency, $interval, $quantity, $schedule);
            $price = $terms['price_id'];
            if ($terms['amount'] !== (int) $quote->amount) {
                throw new RuntimeException('The authorized Checkout amount changed.');
            }
        } else {
            $prices = json_decode((string) config('services.stripe.commercial_test_prices'), true);
            $price = $prices[$currency][$interval] ?? null;
        }
        if (! in_array($currency, ['cad', 'usd'], true) || ! in_array($interval, ['month', 'year'], true)
            || $quantity < 1 || $quantity > ReferralsProLaunchCatalog::MAXIMUM_SELF_SERVE_SITES
            || ! is_string($price) || ! str_starts_with($price, 'price_')) {
            throw new RuntimeException('Commercial test price is unavailable for this selection.');
        }
        if ($quote && ($quote->price_id !== $price || (int) $quote->expires_at <= now()->timestamp)) {
            throw new RuntimeException('Commercial Checkout quote changed or expired.');
        }

        $product = 'foomake-referrals-pro';
        DB::table('commercial_billing_agreements')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'product_id' => $product,
            'price_id' => $price,
            'currency' => $currency,
            'interval' => $interval,
            'quantity' => $quantity,
            'source_quote_id' => $quote->id ?? null,
        ]);
        $agreement = DB::transaction(function () use ($tenant, $product, $quote, $price, $currency, $interval, $quantity, $stripe): object {
            $query = DB::table('commercial_billing_agreements')->where('tenant_id', $tenant->id)->where('product_id', $product);
            $agreement = $query->lockForUpdate()->firstOrFail();
            if ($agreement->renewal_cutoff_canceled_at !== null && $quote && $quote->id !== $agreement->source_quote_id
                && (int) $agreement->paid_through <= now()->timestamp) {
                if ($agreement->renewal_failure_invoice_id !== null) {
                    $renewal = $stripe->get('invoices/' . rawurlencode($agreement->renewal_failure_invoice_id));
                    if (! $renewal->successful() || ! is_array($renewal->json())
                        || ! $this->matchesFailedRenewal($renewal->json(), $agreement)) {
                        throw new RuntimeException('Stripe has not confirmed the previous renewal.');
                    }
                    if ($renewal->json('status') === 'paid') {
                        $this->applyPaidInvoice($renewal->json(), $agreement->id);
                        $agreement = $query->firstOrFail();
                        if ((int) $agreement->paid_through > now()->timestamp
                            || DB::table('commercial_cutoff_payment_exceptions')->where('invoice_id', $renewal->json('id'))
                                ->where('disposition', '!=', 'refunded')->exists()) {
                            return $agreement;
                        }
                    } elseif (! in_array($renewal->json('status'), ['open', 'void'], true) || $renewal->json('amount_paid') !== 0) {
                        throw new RuntimeException('The previous renewal must be reconciled before reactivation.');
                    }
                }
                $this->reserveReactivation($agreement, $quote, $price, $currency, $interval, $quantity);
                $agreement = $query->firstOrFail();
            } elseif ($quote && $agreement->source_quote_id === null && $agreement->paid_through === null
                && $agreement->stripe_checkout_id === null && $agreement->stripe_subscription_id === null
                && DB::table('commercial_cutoff_subscriptions')->where('agreement_id', $agreement->id)->exists()) {
                $this->verifyReplacementAllocation($agreement, $quote, $quantity);
                $query->update(['source_quote_id' => $quote->id, 'price_id' => $price, 'currency' => $currency,
                    'interval' => $interval, 'quantity' => $quantity]);
                $agreement = $query->firstOrFail();
            }

            return $agreement;
        }, 3);
        if ($agreement->price_id !== $price || (int) $agreement->quantity !== $quantity || $agreement->paid_through !== null
            || $agreement->source_quote_id !== ($quote->id ?? null)) {
            throw new RuntimeException('An agreement already exists for this tenant and product.');
        }
        if ($agreement->stripe_checkout_url !== null) {
            return Crypt::decryptString($agreement->stripe_checkout_url);
        }

        $metadata = [self::AGREEMENT_METADATA => $agreement->id];
        if (self::liveMode()) {
            $metadata[self::CHECKOUT_QUOTE_METADATA] = $quote->id;
        }
        $return = $quote
            ? rtrim((string) config('app.url'), '/') . route('iq.checkout.return', absolute: false)
            : $this->billingReturnUrl();
        $verifiedBuyer = $quote && (self::liveMode() || ($quote->handover_id ?? null) !== null);
        $recipientEmail = $verifiedBuyer
            ? User::query()->where('tenant_id', $tenant->id)->whereKey($quote->user_id)->whereNotNull('email_verified_at')->value('email')
            : $tenant->users()->orderBy('id')->value('email');
        if ($verifiedBuyer && ! is_string($recipientEmail)) {
            throw new RuntimeException('Checkout requires the verified purchaser’s billing email.');
        }
        $hasPrevious = $quote && DB::table('commercial_cutoff_subscriptions')->where('agreement_id', $agreement->id)->exists();
        $session = $stripe->withHeader('Idempotency-Key', 'foomake-commercial-checkout-' . ($hasPrevious ? $quote->id : $agreement->id))
            ->post('checkout/sessions', [
                'mode' => 'subscription',
                'success_url' => $return,
                'cancel_url' => $return,
                'client_reference_id' => $agreement->id,
                'customer_email' => $recipientEmail,
                'metadata' => $metadata,
                'subscription_data' => ['metadata' => $metadata],
                'line_items' => [['price' => $price, 'quantity' => $quantity]],
            ] + (self::liveMode() ? [
                'expires_at' => $authorizedAt + 3600,
                'automatic_tax' => ['enabled' => config('services.stripe.commercial_live_tax') ? 'true' : 'false'],
            ] : []));

        $url = $session->json('url');
        $id = $session->json('id');
        if (! $session->successful() || $session->json('livemode') !== self::liveMode() || ! is_string($id)
            || ! str_starts_with($id, self::liveMode() ? 'cs_live_' : 'cs_test_')
            || ! is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_HOST) !== 'checkout.stripe.com') {
            throw new RuntimeException('Stripe did not return a verified test Checkout session.');
        }

        DB::table('commercial_billing_agreements')->where('id', $agreement->id)
            ->where(fn ($query) => $query->whereNull('stripe_checkout_id')->orWhere('stripe_checkout_id', $id))
            ->whereNull('paid_through')->update([
            'stripe_checkout_id' => $id,
            'stripe_checkout_url' => Crypt::encryptString($url),
        ]);

        return $url;
    }

    /** Retain the canceled provider subscription and preserve assignments before reserving fresh Checkout. */
    private function reserveReactivation(
        object $agreement,
        object $quote,
        string $price,
        string $currency,
        string $interval,
        int $quantity
    ): void {
        $this->verifyReplacementAllocation($agreement, $quote, $quantity);
        DB::table('commercial_cutoff_subscriptions')->insert([
            'subscription_id' => $agreement->stripe_subscription_id, 'agreement_id' => $agreement->id,
            'customer_id' => $agreement->stripe_customer_id, 'paid_invoice_id' => $agreement->last_paid_invoice_id,
            'renewal_invoice_id' => $agreement->renewal_failure_invoice_id, 'price_id' => $agreement->price_id,
            'currency' => $agreement->currency, 'quantity' => $agreement->quantity, 'paid_through' => $agreement->paid_through,
            'renewal_period_end' => $agreement->renewal_failure_period_end, 'canceled_at' => $agreement->renewal_cutoff_canceled_at,
            'price_schedule' => $agreement->price_schedule,
        ]);
        DB::table('commercial_billing_agreements')->where('id', $agreement->id)->update([
            'source_quote_id' => $quote->id, 'price_id' => $price, 'currency' => $currency, 'interval' => $interval, 'quantity' => $quantity,
            'stripe_checkout_id' => null, 'stripe_checkout_url' => null, 'stripe_subscription_id' => null, 'stripe_customer_id' => null,
            'last_paid_invoice_id' => null, 'paid_through' => null, 'cancel_at_period_end' => false, 'price_schedule' => null,
            'renewal_failure_invoice_id' => null, 'renewal_failure_first_at' => null, 'renewal_failure_period_end' => null,
            'renewal_cutoff_canceled_at' => null, 'renewal_payment_pending' => false,
        ]);
    }

    /** Check the new order can retain allocations without silently moving or releasing sites. */
    private function verifyReplacementAllocation(object $agreement, object $quote, int $quantity): void
    {
        $assignments = self::seatAllocations($agreement)->lockForUpdate()->get(['site.id', 'site.environment']);
        if (($quote->installation_id ?? null) && $assignments->isNotEmpty()
            && ! $assignments->contains('id', $quote->installation_id)) {
            throw new RuntimeException('Reconnect an assigned site before reactivating its product.');
        }
        $sites = $assignments->pluck('environment');
        $production = $sites->filter(fn (string $environment): bool => $environment === 'production')->count();
        if ($production > $quantity || $sites->count() - $production > $quantity * 10) {
            throw new RuntimeException('The new allowance cannot fit existing commercial assignments.');
        }
    }

    /** Resolve an immutable sandbox price and calculate the whole-quantity volume total. */
    public function quote(string $currency, string $interval, int $quantity, ?string $schedule = null): array
    {
        if ($quantity < 1 || $quantity > ReferralsProLaunchCatalog::MAXIMUM_SELF_SERVE_SITES) {
            throw new RuntimeException('The site quantity is outside the self-service range.');
        }
        foreach ($this->priceTiers($currency, $interval, $schedule) as $tier) {
            if ($quantity >= $tier['minimum_sites'] && $quantity <= $tier['maximum_sites']) {
                return ['price_id' => $tier['price_version'], 'amount' => $tier['unit_amount'] * $quantity];
            }
        }

        throw new RuntimeException('Commercial test price has no valid volume tier.');
    }

    /** Use the immutable launch price book for live selection and verified published prices. */
    public function priceTiers(string $currency, string $interval, ?string $schedule = null): array
    {
        if (! self::liveMode()) {
            return $this->testPriceTiers($currency, $interval);
        }
        $catalog = app(ReferralsProLaunchCatalog::class);
        try {
            $tiers = $catalog->priceTiers($currency, $interval, $schedule ?? $catalog->enrollmentSchedule());
        } catch (DomainException $exception) {
            throw new RuntimeException($exception->getMessage(), previous: $exception);
        }
        $id = $tiers[0]['price_version'];
        $price = $this->stripe()->get('prices/' . rawurlencode($id), ['expand' => ['tiers', 'product']]);
        if (! $price->successful() || $price->json('id') !== $id || $price->json('livemode') !== true
            || $price->json('active') !== true || $price->json('product.active') !== true
            || $price->json('product.id') !== 'prod_foomake_referrals_pro' || $price->json('currency') !== $currency
            || $price->json('recurring.interval') !== $interval || $price->json('recurring.interval_count') !== 1
            || $price->json('recurring.usage_type') !== 'licensed' || $price->json('billing_scheme') !== 'tiered'
            || $price->json('tiers_mode') !== 'volume' || $price->json('tax_behavior') !== 'exclusive') {
            throw new RuntimeException('The production Referrals Pro Price is unavailable.');
        }
        $expected = array_map(static fn (array $tier): array => [
            $tier['maximum_sites'] === ReferralsProLaunchCatalog::MAXIMUM_SELF_SERVE_SITES ? null : $tier['maximum_sites'],
            $tier['unit_amount'],
        ], $tiers);
        $actual = array_map(static fn (array $tier): array => [
            $tier['up_to'] ?? null, (empty($tier['flat_amount']) ? $tier['unit_amount'] ?? null : null),
        ], (array) $price->json('tiers'));
        if ($expected !== $actual) {
            throw new RuntimeException('The live Stripe tier amounts differ from the approved price book.');
        }

        return $tiers;
    }

    /** Serve the same provider-verified sandbox tiers to the test catalog and quote engine. */
    public function testPriceTiers(string $currency, string $interval): array
    {
        $stripe = $this->stripe();
        $priceId = json_decode((string) config('services.stripe.commercial_test_prices'), true)[$currency][$interval] ?? null;
        if (! is_string($priceId) || ! str_starts_with($priceId, 'price_')) {
            throw new RuntimeException('Commercial test price is unavailable.');
        }
        $price = $stripe->get('prices/' . rawurlencode($priceId), ['expand' => ['tiers']]);
        if (! $price->successful() || $price->json('id') !== $priceId || $price->json('livemode') !== false
            || $price->json('active') !== true || $price->json('currency') !== $currency
            || $price->json('recurring.interval') !== $interval || $price->json('tiers_mode') !== 'volume') {
            throw new RuntimeException('Commercial test price could not be verified.');
        }
        $minimum = 1;
        $tiers = [];
        $siteLimit = ReferralsProLaunchCatalog::MAXIMUM_SELF_SERVE_SITES;
        foreach ($price->json('tiers', []) as $tier) {
            $maximum = min($siteLimit, $tier['up_to'] ?? $siteLimit);
            if ($maximum < $minimum || ! is_int($tier['unit_amount'] ?? null) || $tier['unit_amount'] <= 0
                || $tier['unit_amount'] > intdiv(PHP_INT_MAX, $siteLimit) || ! empty($tier['flat_amount'])) {
                throw new RuntimeException('Commercial test price contains an invalid tier.');
            }
            $tiers[] = ['currency' => strtoupper($currency), 'interval' => $interval, 'minimum_sites' => $minimum,
                'maximum_sites' => $maximum, 'unit_amount' => $tier['unit_amount'], 'price_version' => $priceId];
            if ($maximum === $siteLimit) {
                return $tiers;
            }
            $minimum = $maximum + 1;
        }

        throw new RuntimeException('Commercial test price has an incomplete volume schedule.');
    }

    /**
     * Project a signed successful collection for the original price and quantity.
     *
     * @param array<string, mixed> $invoice
     */
    public function applyPaidInvoice(array $invoice, string $agreementId): void
    {
        $stripe = $this->stripe();
        $agreement = DB::table('commercial_billing_agreements')->where('id', $agreementId)->lockForUpdate()->first();
        $line = data_get($invoice, 'lines.data.0');
        $end = data_get($line, 'period.end');
        $subscription = data_get($invoice, 'parent.subscription_details.subscription') ?? $invoice['subscription'] ?? null;
        $customer = $invoice['customer'] ?? null;
        $invoiceId = $invoice['id'] ?? null;

        if ($agreement && is_string($subscription) && $subscription !== $agreement->stripe_subscription_id) {
            $old = DB::table('commercial_cutoff_subscriptions')->where('subscription_id', $subscription)
                ->where('agreement_id', $agreementId)->first();
            if ($old) {
                $this->recordArchivedRenewal($invoice, $old);

                return;
            }
        }
        if ($agreement && ($invoice['billing_reason'] ?? null) === 'subscription_update' && is_string($invoiceId)
            && ($alignment = $this->renewalAlignmentChange($agreement->id, $invoiceId)) !== null) {
            $current = $this->fetchChangeSubscription($stripe, $agreement);
            $this->reconcileRenewalAlignment($stripe, DB::table('iq_billing_changes')->where('id', $alignment->id),
                $agreement, $alignment->alignment_terms, $current, $invoice);

            return;
        }
        $scheduled = $agreement && $agreement->renewal_cutoff_canceled_at === null
            && ($invoice['status'] ?? null) === 'paid' && ($invoice['paid_out_of_band'] ?? false) === false
            && is_int($invoice['amount_paid'] ?? null) && $invoice['amount_paid'] > 0 && is_int($end)
            && $end > (int) $agreement->paid_through
            ? $this->projectScheduledTerms($stripe, $agreement, $invoice) : null;
        if (! $agreement
            || (self::liveMode() && ($invoice['livemode'] ?? null) !== true)
            || ! (is_string($invoiceId) && str_starts_with($invoiceId, 'in_'))
            || ! (is_string($subscription) && str_starts_with($subscription, 'sub_'))
            || ! (is_string($customer) && str_starts_with($customer, 'cus_'))
            || ($invoice['status'] ?? null) !== 'paid' || ! is_int($invoice['amount_paid'] ?? null) || $invoice['amount_paid'] <= 0
            || ($invoice['paid_out_of_band'] ?? false) !== false
            || ($invoice['currency'] ?? null) !== $agreement->currency || data_get($line, 'currency') !== $agreement->currency
            || data_get($invoice, 'lines.has_more') !== false || count((array) data_get($invoice, 'lines.data')) !== 1
            || (data_get($line, 'pricing.price_details.price') ?? data_get($line, 'price.id')) !== $agreement->price_id
            || data_get($line, 'quantity') !== (int) $agreement->quantity
            || ! is_int($end) || $end <= (int) $agreement->paid_through) {
            return;
        }

        $eligibility = [];
        if ($agreement->stripe_subscription_id === null) {
            if ($agreement->stripe_checkout_id === null) {
                throw new RuntimeException('Commercial Stripe Checkout reservation is not yet bound.');
            }
            $checkout = $stripe->get('checkout/sessions/' . rawurlencode($agreement->stripe_checkout_id));
            if (! $checkout->successful() || $checkout->json('livemode') !== self::liveMode()
                || $checkout->json('subscription') !== $subscription || $checkout->json('customer') !== $customer
                || $checkout->json('invoice') !== $invoiceId || $checkout->json('status') !== 'complete'
                || $checkout->json('payment_status') !== 'paid' || (self::liveMode()
                    && ($checkout->json('id') !== $agreement->stripe_checkout_id || $checkout->json('mode') !== 'subscription'
                        || $checkout->json('client_reference_id') !== $agreementId
                        || $checkout->json('metadata.' . self::AGREEMENT_METADATA) !== $agreementId))) {
                throw new RuntimeException('Commercial Stripe invoice does not match its Checkout session.');
            }
            if ($agreement->source_quote_id !== null) {
                $quote = DB::table('iq_checkout_quotes')->where('id', $agreement->source_quote_id)
                    ->where('tenant_id', $agreement->tenant_id)->firstOrFail();
                if (self::liveMode()) {
                    if (! in_array($quote->price_schedule, ['founding', 'regular'], true)
                        || $quote->checkout_closed_at !== null || (int) $quote->checkout_authorized_at <= 0
                        || (int) $quote->checkout_authorized_at >= (int) $quote->expires_at) {
                        throw new RuntimeException('The settled Checkout lacks an authorized price schedule.');
                    }
                    $eligibility['price_schedule'] = $quote->price_schedule;
                }
                if ($invoice['amount_paid'] < (int) $quote->amount || data_get($line, 'amount') !== (int) $quote->amount) {
                    throw new RuntimeException('Commercial payment did not settle the quoted amount.');
                }
                $installation = DB::table('iq_installations')->where('tenant_id', $agreement->tenant_id)
                    ->when($quote->installation_id, fn ($query) => $query->where('id', $quote->installation_id),
                        fn ($query) => $query->where('installation_uuid', $quote->installation_uuid))
                    ->lockForUpdate()->first();
                if ($quote->handover_id !== null) {
                    $settledAt = data_get($invoice, 'status_transitions.paid_at');
                    if (! is_int($settledAt) || $settledAt < (int) $quote->issued_at) {
                        throw new RuntimeException('Stripe did not confirm when the handover purchase settled.');
                    }
                    $installation = IqHandoverController::settle($quote, $agreement, $settledAt);
                }
                if ($quote->agency_connection_revision !== null && ! $this->applyPaidClientBeneficiary($quote, $installation)) {
                    $installation = null;
                }
                if ($installation) {
                    DB::table('iq_commercial_allocations')->insertOrIgnore([
                        'agreement_id' => $agreement->id, 'installation_id' => $installation->id, 'issued_at' => now()->timestamp,
                    ]);
                }
            }
        } elseif ($agreement->stripe_subscription_id !== $subscription || $agreement->stripe_customer_id !== $customer
            || (($invoice['billing_reason'] ?? null) !== 'subscription_cycle' && $scheduled === null
                && ! $this->isScheduledChangeInvoice($agreement, $invoiceId))) {
            return;
        }

        $recovery = [];
        if ($agreement->renewal_failure_invoice_id !== null) {
            if ($invoiceId !== $agreement->renewal_failure_invoice_id || data_get($line, 'period.start') !== (int) $agreement->paid_through
                || $end !== (int) $agreement->renewal_failure_period_end) {
                return;
            }
            $recovery = $this->renewalRecovery($stripe, $agreement, $invoice);
            if ($recovery === null) {
                return;
            }
        } elseif ($agreement->renewal_cutoff_canceled_at !== null) {
            return;
        }
        DB::table('commercial_billing_agreements')->where('id', $agreementId)->update([
            'stripe_subscription_id' => $subscription,
            'stripe_customer_id' => $customer,
            'last_paid_invoice_id' => $invoiceId,
            'paid_through' => $end,
            'stripe_checkout_url' => null,
        ] + $recovery + $eligibility);
        if ($scheduled !== null) {
            DB::table('iq_billing_changes')->where('id', $scheduled)->update(['state' => 'succeeded', 'stripe_invoice_id' => $invoiceId]);
        }
    }

    /** Record the beneficiary after verified settlement and keep a management installation outside client access. */
    private function applyPaidClientBeneficiary(object $quote, ?object $installation): bool
    {
        $tenant = DB::table('tenants')->where('id', $quote->tenant_id);
        $tenant->lockForUpdate()->firstOrFail();
        $clients = DB::table('iq_agency_clients');
        if ($quote->agency_new_client_name !== null) {
            $clients->insertOrIgnore(['id' => $quote->id, 'tenant_id' => $quote->tenant_id, 'name' => $quote->agency_new_client_name]);
        }
        $client = $clients->where('tenant_id', $quote->tenant_id)->where('id', $quote->agency_client_id ?? $quote->id)->first();
        if (! $client) {
            throw new RuntimeException('The verified purchase has no matching client beneficiary.');
        }
        $tenant->update(['iq_agency_enabled' => true]);
        if (! $installation || $installation->revoked_at !== null || $installation->agency_management_revision !== null
            || (int) $installation->connection_revision !== (int) $quote->agency_connection_revision
            || ($installation->agency_client_id !== null && $installation->agency_client_id !== $client->id)) {
            return false;
        }
        DB::table('iq_installations')->where('id', $installation->id)
            ->where('tenant_id', $quote->tenant_id)->update(['agency_client_id' => $client->id]);

        return true;
    }

    /** Compare provider settlement with confirmed cancellation under the agreement lock. */
    private function renewalRecovery(PendingRequest $stripe, object $agreement, array $invoice): ?array
    {
        $settledAt = data_get($invoice, 'status_transitions.paid_at');
        if (! is_int($settledAt) || $settledAt <= 0) {
            throw new RuntimeException('Stripe has not confirmed the renewal settlement time.');
        }
        $canceledAt = $this->renewalCancellationTime($stripe, $agreement);
        if ($canceledAt !== null && $settledAt >= $canceledAt) {
            DB::table('commercial_cutoff_payment_exceptions')->insertOrIgnore([
                'invoice_id' => $invoice['id'], 'agreement_id' => $agreement->id, 'subscription_id' => $agreement->stripe_subscription_id,
                'currency' => $agreement->currency, 'amount_paid' => $invoice['amount_paid'],
                'settled_at' => $settledAt, 'canceled_at' => $canceledAt,
            ]);
            DB::table('commercial_billing_agreements')->where('id', $agreement->id)
                ->update(['renewal_cutoff_canceled_at' => $canceledAt, 'renewal_payment_pending' => false]);

            return null;
        }

        return ['renewal_failure_invoice_id' => null, 'renewal_failure_first_at' => null, 'renewal_failure_period_end' => null,
            'renewal_payment_pending' => false, 'renewal_cutoff_canceled_at' => $canceledAt];
    }

    /**
     * Route a payment on the archived cycle to the unallocated ledger without touching a new subscription.
     *
     * @param array<string, mixed> $invoice
     */
    private function recordArchivedRenewal(array $invoice, object $old): void
    {
        $settledAt = data_get($invoice, 'status_transitions.paid_at');
        $record = (object) [
            'id' => $old->agreement_id,
            'stripe_subscription_id' => $old->subscription_id, 'stripe_customer_id' => $old->customer_id,
            'renewal_failure_invoice_id' => $old->renewal_invoice_id, 'price_id' => $old->price_id,
            'currency' => $old->currency, 'quantity' => $old->quantity, 'paid_through' => $old->paid_through,
            'renewal_failure_period_end' => $old->renewal_period_end,
        ];
        if (! $old->renewal_invoice_id || ! $this->matchesFailedRenewal($invoice, $record)
            || ($invoice['status'] ?? null) !== 'paid' || ($invoice['paid_out_of_band'] ?? false) !== false
            || ! is_int($invoice['amount_paid'] ?? null) || $invoice['amount_paid'] <= 0
            || ! is_int($settledAt) || $settledAt <= 0) {
            return;
        }
        DB::table('commercial_cutoff_payment_exceptions')->insertOrIgnore([
            'invoice_id' => $old->renewal_invoice_id, 'agreement_id' => $old->agreement_id, 'subscription_id' => $old->subscription_id,
            'currency' => $old->currency, 'amount_paid' => $invoice['amount_paid'],
            'settled_at' => $settledAt, 'canceled_at' => $old->canceled_at,
        ]);
    }

    /** Record failure evidence under the same agreement lock as paid renewal reconciliation. */
    public function recordFailedRenewal(array $invoice, string $agreementId, int $createdAt): void
    {
        $stripe = $this->stripe();
        $agreement = DB::table('commercial_billing_agreements')->where('id', $agreementId)->lockForUpdate()->first();
        $line = data_get($invoice, 'lines.data.0');
        $start = data_get($line, 'period.start');
        $end = data_get($line, 'period.end');
        $invoiceId = $invoice['id'] ?? null;
        $subscription = data_get($invoice, 'parent.subscription_details.subscription') ?? $invoice['subscription'] ?? null;
        if ($agreement && $agreement->renewal_cutoff_canceled_at === null && is_string($invoiceId)
            && ($invoice['billing_reason'] ?? null) === 'subscription_update'
            && ($invoice['status'] ?? null) === 'open' && is_int($invoice['amount_remaining'] ?? null) && $invoice['amount_remaining'] > 0
            && ($alignment = $this->renewalAlignmentChange($agreementId, $invoiceId)) !== null) {
            $terms = $alignment->alignment_terms;
            $debit = $this->alignmentInvoiceDebit($invoice, $agreement, $terms);
            $current = $debit ? $this->fetchChangeSubscription($stripe, $agreement) : null;
            if ($debit && $current && $createdAt >= $terms['alignment_at'] && (int) $agreement->paid_through === $terms['prior_end']
                && ($current['latest_invoice'] ?? null) === $invoiceId
                && ($current['billing_cycle_anchor'] ?? null) === $terms['alignment_at']
                && data_get($current, 'items.data.0.current_period_end') === $debit['period']['end']
                && ($current['schedule'] ?? null) === $alignment->stripe_schedule_id
                && ($agreement->renewal_failure_invoice_id === null || $agreement->renewal_failure_invoice_id === $invoiceId)) {
                $this->saveRenewalFailure($agreement, $invoiceId, $createdAt, $debit['period']['end']);
                DB::table('iq_billing_changes')->where('id', $alignment->id)->update(['stripe_invoice_id' => $invoiceId]);
            }

            return;
        }
        $scheduled = $agreement && $agreement->renewal_cutoff_canceled_at === null && ($invoice['status'] ?? null) === 'open'
            && is_int($invoice['amount_remaining'] ?? null) && $invoice['amount_remaining'] > 0
            && is_int($end) && $end > (int) $agreement->paid_through
            ? $this->projectScheduledTerms($stripe, $agreement, $invoice) : null;
        if (! $agreement || $agreement->renewal_cutoff_canceled_at !== null
            || $agreement->stripe_subscription_id === null || $agreement->stripe_customer_id === null
            || $agreement->stripe_subscription_id !== $subscription || $agreement->stripe_customer_id !== ($invoice['customer'] ?? null)
            || ! is_string($invoiceId) || ! str_starts_with($invoiceId, 'in_') || strlen($invoiceId) > 255
            || (($invoice['billing_reason'] ?? null) !== 'subscription_cycle' && $scheduled === null
                && ! $this->isScheduledChangeInvoice($agreement, $invoiceId)) || ($invoice['status'] ?? null) !== 'open'
            || ! is_int($invoice['amount_remaining'] ?? null) || $invoice['amount_remaining'] <= 0
            || ($invoice['currency'] ?? null) !== $agreement->currency || data_get($line, 'currency') !== $agreement->currency
            || data_get($invoice, 'lines.has_more') !== false || count((array) data_get($invoice, 'lines.data')) !== 1
            || (data_get($line, 'pricing.price_details.price') ?? data_get($line, 'price.id')) !== $agreement->price_id
            || data_get($line, 'quantity') !== (int) $agreement->quantity || $agreement->paid_through === null
            || $start !== (int) $agreement->paid_through || ! is_int($end) || $end <= $start
            || ($agreement->renewal_failure_invoice_id !== null
                && ($agreement->renewal_failure_invoice_id !== $invoiceId || (int) $agreement->renewal_failure_period_end !== $end))) {
            return;
        }

        $this->saveRenewalFailure($agreement, $invoiceId, $createdAt, $end);
        if ($scheduled !== null) {
            DB::table('iq_billing_changes')->where('id', $scheduled)->update(['stripe_invoice_id' => $invoiceId]);
        }
    }

    /** Preserve the earliest verified failure through callback replay and reordering. */
    private function saveRenewalFailure(object $agreement, string $invoiceId, int $createdAt, int $end): void
    {
        DB::table('commercial_billing_agreements')->where('id', $agreement->id)->update([
            'renewal_failure_invoice_id' => $invoiceId,
            'renewal_failure_first_at' => min((int) ($agreement->renewal_failure_first_at ?? $createdAt), $createdAt),
            'renewal_failure_period_end' => $end,
        ]);
    }

    /** Reconcile a failed sandbox renewal under the same agreement lock as payment projection. */
    public function reconcileGraceCutoff(string $agreementId): string
    {
        return DB::transaction(fn () => $this->reconcileLockedCutoff($agreementId));
    }

    /** Decide from current provider status before terminating the old subscription. */
    private function reconcileLockedCutoff(string $agreementId): string
    {
        $stripe = $this->stripe();
        $agreements = DB::table('commercial_billing_agreements')->where('id', $agreementId);
        $agreement = $agreements->lockForUpdate()->first();
        $now = now()->timestamp;
        $deadline = self::graceEndsAt($agreement, $now);
        if ($deadline === 0 || $deadline > $now || (int) $agreement->paid_through > $now
            || ! is_string($agreement->stripe_subscription_id) || ! str_starts_with($agreement->stripe_subscription_id, 'sub_')
            || ! is_string($agreement->stripe_customer_id) || ! str_starts_with($agreement->stripe_customer_id, 'cus_')) {
            return 'ineligible';
        }
        $invoice = $stripe->get('invoices/' . rawurlencode($agreement->renewal_failure_invoice_id));
        if (! $invoice->successful()) {
            return 'deferred';
        }
        $renewal = $invoice->json();
        if (! is_array($renewal) || ! $this->matchesFailedRenewal($renewal, $agreement)) {
            return 'deferred';
        }
        if ($invoice->json('status') === 'paid') {
            $this->applyPaidInvoice($renewal, $agreementId);

            return $agreements->value('renewal_failure_invoice_id') === null ? 'recovered' : 'deferred';
        }
        if (! in_array($invoice->json('status'), ['open', 'void'], true) || $invoice->json('amount_paid') !== 0) {
            return 'deferred';
        }
        $path = 'subscriptions/' . rawurlencode($agreement->stripe_subscription_id);
        $alignment = $this->renewalAlignmentChange($agreementId, $agreement->renewal_failure_invoice_id);
        if ($alignment && $alignment->stripe_invoice_id !== $agreement->renewal_failure_invoice_id) {
            $alignment = null;
        }
        $subscription = $stripe->get($path);
        if (! $subscription->successful() || ! $this->matchesCutoffSubscription($subscription->json(), $agreement)) {
            return 'deferred';
        }
        if ($subscription->json('status') !== 'canceled') {
            if ($invoice->json('status') === 'open') {
                $attempt = $this->openRenewalAttempt($stripe, $agreement);
                if ($attempt === 'pending') {
                    $agreements->update(['renewal_payment_pending' => true]);

                    return 'pending';
                }
                if ($attempt !== 'unpaid') {
                    return 'deferred';
                }
            }
            $agreements->update(['renewal_payment_pending' => false]);
            if (! in_array($subscription->json('status'), ['past_due', 'unpaid', 'active'], true)
                || ($subscription->json('schedule') !== null && $subscription->json('schedule') !== $alignment?->stripe_schedule_id)
                || $subscription->json('pending_update') !== null
                || ! $this->cutoffCustomerIsIsolated($stripe, $agreement, $invoice->json('status') === 'open')) {
                return 'deferred';
            }
            if ($alignment && $subscription->json('schedule') !== null) {
                $schedulePath = 'subscription_schedules/' . rawurlencode($alignment->stripe_schedule_id);
                $schedule = $stripe->get($schedulePath);
                if (! $schedule->successful() || $schedule->json('id') !== $alignment->stripe_schedule_id
                    || ! $this->matchesBillingSchedule($schedule->json(), $alignment->alignment_terms)) {
                    return 'deferred';
                }
                $ended = $stripe->withHeader('Idempotency-Key', 'foomake-alignment-cutoff-' . $alignment->id)
                    ->post($schedulePath . '/cancel', ['invoice_now' => 'false', 'prorate' => 'false']);
                if (! $ended->successful() || $ended->json('livemode') !== self::liveMode() || $ended->json('status') !== 'canceled'
                    || $ended->json('id') !== $alignment->stripe_schedule_id || $ended->json('customer') !== $agreement->stripe_customer_id) {
                    return 'deferred';
                }
                $subscription = $stripe->get($path);
            } else {
                $subscription = $stripe->delete($path, ['invoice_now' => 'false', 'prorate' => 'false']);
            }
            if (! $subscription->successful() || ! $this->matchesCutoffSubscription($subscription->json(), $agreement)) {
                return 'deferred';
            }
        }
        $canceledAt = $subscription->json('ended_at') ?? $subscription->json('canceled_at');
        if ($subscription->json('status') !== 'canceled' || ! is_int($canceledAt) || $canceledAt <= 0) {
            return 'deferred';
        }
        $updated = $agreements->where('stripe_subscription_id', $agreement->stripe_subscription_id)
            ->where('renewal_failure_invoice_id', $agreement->renewal_failure_invoice_id)
            ->where('paid_through', $agreement->paid_through)->whereNull('renewal_cutoff_canceled_at')
            ->update(['renewal_cutoff_canceled_at' => $canceledAt, 'renewal_payment_pending' => false]);

        if ($updated === 1 && $alignment) {
            DB::table('iq_billing_changes')->where('id', $alignment->id)->where('state', 'scheduled')->update(['state' => 'failed']);
        }

        return $updated === 1 ? 'canceled' : 'ineligible';
    }

    /**
     * Match the exact Stripe renewal and paid-term boundary independently of its payment status.
     *
     * @param array<string, mixed> $invoice
     */
    private function matchesFailedRenewal(array $invoice, object $agreement): bool
    {
        if (($invoice['id'] ?? null) === $agreement->renewal_failure_invoice_id
            && ($invoice['billing_reason'] ?? null) === 'subscription_update'
            && ($alignment = $this->renewalAlignmentChange($agreement->id, $invoice['id'])) !== null) {
            $debit = $this->alignmentInvoiceDebit($invoice, $agreement, $alignment->alignment_terms);

            return $alignment->stripe_invoice_id === $invoice['id'] && $debit !== null
                && $debit['period']['end'] === (int) $agreement->renewal_failure_period_end;
        }
        $subscription = data_get($invoice, 'parent.subscription_details.subscription') ?? $invoice['subscription'] ?? null;
        $line = data_get($invoice, 'lines.data.0');

        return ($invoice['livemode'] ?? null) === self::liveMode() && ($invoice['id'] ?? null) === $agreement->renewal_failure_invoice_id
            && ($invoice['customer'] ?? null) === $agreement->stripe_customer_id && $subscription === $agreement->stripe_subscription_id
            && (($invoice['billing_reason'] ?? null) === 'subscription_cycle' || $this->isScheduledChangeInvoice($agreement, $invoice['id']))
            && ($invoice['currency'] ?? null) === $agreement->currency
            && data_get($invoice, 'lines.has_more') === false && count((array) data_get($invoice, 'lines.data')) === 1
            && data_get($line, 'currency') === $agreement->currency
            && (data_get($line, 'pricing.price_details.price') ?? data_get($line, 'price.id')) === $agreement->price_id
            && data_get($line, 'quantity') === (int) $agreement->quantity
            && data_get($line, 'period.start') === (int) $agreement->paid_through
            && data_get($line, 'period.end') === (int) $agreement->renewal_failure_period_end;
    }

    /** Recognize the exact renewal invoice already correlated with an authorized schedule. */
    private function isScheduledChangeInvoice(object $agreement, string $invoiceId): bool
    {
        return DB::table('iq_billing_changes')->where('agreement_id', $agreement->id)
            ->where('stripe_invoice_id', $invoiceId)->whereNotNull('stripe_schedule_id')->exists();
    }

    /** Separate a confirmed end from an active subscription without trusting webhook arrival order. */
    private function renewalCancellationTime(PendingRequest $stripe, object $agreement): ?int
    {
        if ($agreement->renewal_cutoff_canceled_at !== null) {
            return (int) $agreement->renewal_cutoff_canceled_at;
        }
        $subscription = $stripe->get('subscriptions/' . rawurlencode($agreement->stripe_subscription_id));
        if (! $subscription->successful() || ! $this->matchesCutoffSubscription($subscription->json(), $agreement)) {
            throw new RuntimeException('Stripe has not confirmed the linked renewal subscription.');
        }
        if ($subscription->json('status') === 'canceled') {
            $ended = $subscription->json('ended_at') ?? $subscription->json('canceled_at');
            if (is_int($ended) && $ended > 0) {
                return $ended;
            }
        } elseif (in_array($subscription->json('status'), ['active', 'past_due', 'unpaid'], true)) {
            return null;
        }

        throw new RuntimeException('Stripe did not confirm whether the renewal was canceled.');
    }

    /** Inspect the exact invoice payments. Unknown or unsupported payment types cannot authorize cancellation. */
    private function openRenewalAttempt(PendingRequest $stripe, object $agreement): string
    {
        $payments = $stripe->withHeader('Stripe-Version', '2025-06-30.basil')->get('invoice_payments', [
            'invoice' => $agreement->renewal_failure_invoice_id, 'limit' => 10, 'expand' => ['data.payment.payment_intent'],
        ]);
        if (! $payments->successful() || $payments->json('has_more') !== false || ! is_array($payments->json('data'))) {
            return 'unknown';
        }
        $pending = false;
        foreach ($payments->json('data') as $payment) {
            if (($payment['livemode'] ?? null) !== self::liveMode() || ($payment['invoice'] ?? null) !== $agreement->renewal_failure_invoice_id) {
                return 'unknown';
            }
            if (($payment['status'] ?? null) === 'canceled') {
                continue;
            }
            $intent = data_get($payment, 'payment.payment_intent');
            if (data_get($payment, 'payment.type') !== 'payment_intent' || ! is_array($intent)
                || ($intent['livemode'] ?? null) !== self::liveMode() || ($intent['customer'] ?? null) !== $agreement->stripe_customer_id) {
                return 'unknown';
            }
            if (! in_array($intent['status'] ?? null, ['requires_payment_method', 'canceled'], true)) {
                $pending = true;
            }
        }

        return $pending ? 'pending' : 'unpaid';
    }

    /** Check provider mode, agreement metadata and ownership before and after cancellation. */
    private function matchesCutoffSubscription(mixed $subscription, object $agreement): bool
    {
        return is_array($subscription) && ($subscription['livemode'] ?? null) === self::liveMode()
            && ($subscription['id'] ?? null) === $agreement->stripe_subscription_id
            && ($subscription['customer'] ?? null) === $agreement->stripe_customer_id
            && ($subscription['latest_invoice'] ?? null) === $agreement->renewal_failure_invoice_id
            && data_get($subscription, 'metadata.' . self::AGREEMENT_METADATA) === $agreement->id;
    }

    /** Protect unrelated invoices from Stripe's customer-wide automatic collection side effect. */
    private function cutoffCustomerIsIsolated(PendingRequest $stripe, object $agreement, bool $open): bool
    {
        $customer = $agreement->stripe_customer_id;
        if (Tenant::query()->where('billing_provider_customer_id', $customer)->exists()
            || DB::table('commercial_billing_agreements')->where('stripe_customer_id', $customer)
                ->where('id', '!=', $agreement->id)->exists()) {
            return false;
        }
        $subscriptions = $stripe->get('subscriptions', ['customer' => $customer, 'status' => 'all', 'limit' => 2]);
        if (! $subscriptions->successful() || $subscriptions->json('has_more') !== false
            || count((array) $subscriptions->json('data')) !== 1
            || ! $this->matchesCutoffSubscription($subscriptions->json('data.0'), $agreement)) {
            return false;
        }
        $invoices = $stripe->get('invoices', ['customer' => $customer, 'status' => 'open', 'limit' => 1]);

        return $invoices->successful() && $invoices->json('has_more') === false
            && ($open ? count((array) $invoices->json('data')) === 1
                && $invoices->json('data.0.id') === $agreement->renewal_failure_invoice_id : $invoices->json('data') === []);
    }

    /** Return a verified post-cancellation collection to its original test payment. */
    public function reimburseCutoffPayment(string $invoiceId): string
    {
        $stripe = $this->stripe()->withHeader('Stripe-Version', '2025-06-30.basil');

        return DB::transaction(function () use ($stripe, $invoiceId): string {
            $query = DB::table('commercial_cutoff_payment_exceptions')->where('invoice_id', $invoiceId);
            $payment = $query->lockForUpdate()->first();
            if (! $payment || ! in_array($payment->disposition, ['unresolved', 'pending'], true)) {
                return $payment->disposition ?? 'ineligible';
            }
            $review = static function (string $reason) use ($query): string {
                $query->update(['disposition' => 'review', 'reconcile_reason' => $reason]);

                return 'review';
            };
            if ($payment->settled_at <= $payment->canceled_at) {
                return $review('settlement_order_unconfirmed');
            }
            $invoice = $stripe->get('invoices/' . rawurlencode($invoiceId));
            $subscription = $stripe->get('subscriptions/' . rawurlencode($payment->subscription_id));
            if (! $invoice->successful() || ! $subscription->successful()) {
                return 'deferred';
            }
            if (! $this->matchesReimbursement($payment, $invoice->json(), $subscription->json())) {
                return $review('invoice_or_subscription_mismatch');
            }
            $payments = $stripe->get('invoice_payments', ['invoice' => $invoiceId, 'status' => 'paid', 'limit' => 2]);
            $notes = $stripe->get('credit_notes', ['invoice' => $invoiceId, 'limit' => 2]);
            if (! $payments->successful() || ! $notes->successful()) {
                return 'deferred';
            }
            $row = $payments->json('data.0');
            $intentId = data_get($row, 'payment.payment_intent');
            if ($payments->json('has_more') !== false || count((array) $payments->json('data')) !== 1
                || ($row['invoice'] ?? null) !== $invoiceId || ($row['livemode'] ?? null) !== self::liveMode()
                || ($row['status'] ?? null) !== 'paid' || ($row['currency'] ?? null) !== $payment->currency
                || ($row['amount_paid'] ?? null) !== (int) $payment->amount_paid || data_get($row, 'payment.type') !== 'payment_intent'
                || ! is_string($intentId) || ! str_starts_with($intentId, 'pi_')) {
                return $review('payment_allocation_unconfirmed');
            }
            $intent = $stripe->get('payment_intents/' . rawurlencode($intentId), ['expand' => ['latest_charge']]);
            if (! $intent->successful()) {
                return 'deferred';
            }
            if ($intent->json('id') !== $intentId || $intent->json('livemode') !== self::liveMode() || $intent->json('status') !== 'succeeded'
                || $intent->json('customer') !== $invoice->json('customer') || $intent->json('currency') !== $payment->currency
                || $intent->json('amount_received') !== (int) $payment->amount_paid
                || $intent->json('latest_charge.payment_intent') !== $intentId
                || $intent->json('latest_charge.livemode') !== self::liveMode() || $intent->json('latest_charge.disputed') !== false
                || $intent->json('latest_charge.captured') !== true
                || $intent->json('latest_charge.amount_captured') !== (int) $payment->amount_paid) {
                return $review('charge_unconfirmed_or_disputed');
            }
            if ($notes->json('has_more') !== false || ! is_array($notes->json('data')) || count($notes->json('data')) > 1) {
                return $review('multiple_credit_notes');
            }
            $note = $notes->json('data.0');
            if ($note === null) {
                if ($payment->credit_note_id || $intent->json('latest_charge.amount_refunded') !== 0
                    || $invoice->json('post_payment_credit_notes_amount') !== 0) {
                    return $review('prior_reimbursement_unconfirmed');
                }
                $created = $stripe->withHeader('Idempotency-Key', 'foomake-cutoff-credit-' . hash('sha256', $invoiceId))
                    ->post('credit_notes', [
                        'invoice' => $invoiceId, 'amount' => (int) $payment->amount_paid, 'refund_amount' => (int) $payment->amount_paid,
                        'reason' => 'order_change', 'email_type' => 'none', 'metadata' => ['foomake_cutoff_invoice' => $invoiceId],
                    ]);
                if (! $created->successful()) {
                    return 'deferred';
                }
                $note = $created->json();
            }
            $refundId = data_get($note, 'refunds.0.refund');
            $noteId = $note['id'] ?? null;
            if (! is_string($noteId) || ! str_starts_with($noteId, 'cn_') || ($payment->credit_note_id && $payment->credit_note_id !== $noteId)
                || ($note['livemode'] ?? null) !== self::liveMode() || ($note['status'] ?? null) !== 'issued'
                || ($note['invoice'] ?? null) !== $invoiceId || ($note['customer'] ?? null) !== $invoice->json('customer')
                || ($note['currency'] ?? null) !== $payment->currency || ($note['total'] ?? null) !== (int) $payment->amount_paid
                || ($note['post_payment_amount'] ?? null) !== (int) $payment->amount_paid
                || data_get($note, 'metadata.foomake_cutoff_invoice') !== $invoiceId
                || count((array) ($note['refunds'] ?? [])) !== 1 || ! is_string($refundId) || ! str_starts_with($refundId, 're_')
                || ($payment->refund_id && $payment->refund_id !== $refundId)) {
                return $review('credit_note_unconfirmed');
            }
            $query->update(['credit_note_id' => $noteId, 'refund_id' => $refundId, 'disposition' => 'pending']);
            $refund = $stripe->get('refunds/' . rawurlencode($refundId));
            if (! $refund->successful()) {
                return 'pending';
            }
            if ($refund->json('id') !== $refundId || $refund->json('payment_intent') !== $intentId
                || $refund->json('amount') !== (int) $payment->amount_paid || $refund->json('currency') !== $payment->currency) {
                return $review('refund_unconfirmed');
            }
            if ($refund->json('status') === 'succeeded') {
                $query->update(['disposition' => 'refunded']);

                return 'refunded';
            }

            return in_array($refund->json('status'), ['pending', 'requires_action'], true) ? 'pending' : $review('refund_failed');
        });
    }

    /** Require exact provider linkage and an unambiguous, untaxed full collection before issuing a credit. */
    private function matchesReimbursement(object $payment, mixed $invoice, mixed $subscription): bool
    {
        return is_array($invoice) && is_array($subscription) && ($invoice['livemode'] ?? null) === self::liveMode()
            && ($subscription['livemode'] ?? null) === self::liveMode() && ($invoice['id'] ?? null) === $payment->invoice_id
            && (data_get($invoice, 'parent.subscription_details.subscription') ?? ($invoice['subscription'] ?? null)) === $payment->subscription_id
            && ($subscription['id'] ?? null) === $payment->subscription_id && ($subscription['status'] ?? null) === 'canceled'
            && ($subscription['ended_at'] ?? $subscription['canceled_at'] ?? null) === (int) $payment->canceled_at
            && data_get($subscription, 'metadata.' . self::AGREEMENT_METADATA) === $payment->agreement_id
            && is_string($invoice['customer'] ?? null) && $invoice['customer'] === ($subscription['customer'] ?? null)
            && ($invoice['status'] ?? null) === 'paid' && ($invoice['paid_out_of_band'] ?? false) === false
            && $payment->amount_paid > 0 && ($invoice['amount_paid'] ?? null) === (int) $payment->amount_paid
            && ($invoice['total'] ?? null) === (int) $payment->amount_paid && ($invoice['currency'] ?? null) === $payment->currency
            && ($invoice['amount_remaining'] ?? null) === 0 && ($invoice['total_taxes'] ?? null) === []
            && ($invoice['pre_payment_credit_notes_amount'] ?? null) === 0
            && data_get($invoice, 'status_transitions.paid_at') === (int) $payment->settled_at;
    }

    /**
     * Preview a supported change on the exact paid Stripe subscription.
     *
     * @return array{terms: array<string,mixed>, financials: array<string,int>}
     */
    public function previewBillingChange(object $agreement, int $quantity, string $interval, int $prorationAt): array
    {
        if ($quantity < 1 || $quantity > ReferralsProLaunchCatalog::MAXIMUM_SELF_SERVE_SITES) {
            throw new RuntimeException('The site quantity is outside the self-service range.');
        }
        $stripe = $this->stripe()->withHeader('Stripe-Version', '2025-06-30.basil');
        if ($agreement->product_id !== 'foomake-referrals-pro'
            || ! is_string($agreement->stripe_subscription_id) || ! is_string($agreement->last_paid_invoice_id)
            || $agreement->renewal_failure_invoice_id !== null || $agreement->renewal_cutoff_canceled_at !== null
            || (bool) $agreement->cancel_at_period_end || (int) $agreement->paid_through <= $prorationAt) {
            throw new RuntimeException('Only current paid agreements can be changed immediately.');
        }
        if ($quantity < (int) $agreement->quantity
            && self::seatAllocations($agreement)->where('site.environment', '!=', 'production')->count() > $quantity * 10) {
            throw new RuntimeException('Release non-production allocations above the new allowance before scheduling this change.');
        }
        $subscription = $this->fetchChangeSubscription($stripe, $agreement);
        $current = data_get($subscription, 'items.data.0');
        if (($subscription['latest_invoice'] ?? null) !== $agreement->last_paid_invoice_id
            || ($subscription['status'] ?? null) !== 'active' || ($subscription['collection_method'] ?? null) !== 'charge_automatically'
            || ($subscription['pending_update'] ?? null) !== null || ($subscription['schedule'] ?? null) !== null
            || ($subscription['cancel_at_period_end'] ?? false) !== false || ($subscription['cancel_at'] ?? null) !== null
            || ! $this->matchesChangeItem($current, $agreement->price_id, (int) $agreement->quantity, $agreement->interval, $agreement->currency)
            || data_get($current, 'current_period_end') !== (int) $agreement->paid_through) {
            throw new RuntimeException('Stripe must reconcile the existing subscription before changing it.');
        }
        if (self::liveMode() && ! in_array($agreement->price_schedule, ['founding', 'regular'], true)) {
            throw new RuntimeException('The subscription price schedule is not verified.');
        }
        $price = $interval === $agreement->interval ? $agreement->price_id
            : $this->quote($agreement->currency, $interval, $quantity, $agreement->price_schedule ?? null)['price_id'];
        $terms = [
            'subscription' => $agreement->stripe_subscription_id, 'customer' => $agreement->stripe_customer_id,
            'prior_invoice' => $agreement->last_paid_invoice_id, 'prior_price' => $agreement->price_id,
            'prior_quantity' => (int) $agreement->quantity, 'prior_interval' => $agreement->interval,
            'prior_end' => (int) $agreement->paid_through, 'currency' => $agreement->currency,
            'item' => $current['id'], 'price' => $price, 'quantity' => $quantity, 'interval' => $interval,
        ];
        if ($quantity < (int) $agreement->quantity || ($agreement->interval === 'year' && $interval === 'month')) {
            $start = data_get($current, 'current_period_start');
            $automaticTax = (bool) data_get($subscription, 'automatic_tax.enabled');
            if (! is_int($start) || $start >= $terms['prior_end'] || ! empty($subscription['discounts'])
                || ! empty($subscription['default_tax_rates']) || ! empty($current['discounts']) || ! empty($current['tax_rates'])
                || ! empty($subscription['pause_collection'])) {
                throw new RuntimeException('The existing subscription contains terms this schedule cannot copy exactly.');
            }
            $projected = $stripe->post('invoices/create_preview', [
                'customer' => $terms['customer'], 'preview_mode' => 'recurring', 'automatic_tax' => ['enabled' => $automaticTax ? 'true' : 'false'],
                'subscription_details' => ['items' => [['price' => $price, 'quantity' => $quantity]]],
            ]);
            if (! $projected->successful() || $projected->json('livemode') !== self::liveMode()
                || $projected->json('customer') !== $terms['customer'] || $projected->json('currency') !== $terms['currency']) {
                throw new RuntimeException('Stripe could not verify the next recurring invoice.');
            }
            $financials = $this->invoiceAmounts($projected->json());
            $financials['next_total'] = $financials['amount_due'];
            $financials['amount_due'] = 0;
            $terms += ['scheduled' => true, 'prior_start' => $start, 'automatic_tax' => $automaticTax];

            return ['terms' => $terms, 'financials' => $financials];
        }

        return ['terms' => $terms, 'financials' => $this->providerChangePreview($stripe, $terms, $prorationAt)];
    }

    /** Preview a future phase start on one subscription while retaining the other product's terms. */
    public function previewRenewalAlignment(object $agreement, array $selection, int $at): array
    {
        $stripe = $this->stripe()->withHeader('Stripe-Version', '2025-06-30.basil');
        $item = $this->renewalAlignmentItem($stripe, $agreement, $at);
        $peer = null;
        if ($selection['date_kind'] === 'existing_renewal') {
            $peer = DB::table('commercial_billing_agreements')->where('tenant_id', $agreement->tenant_id)
                ->where('id', $selection['subscription_id'])->where('id', '!=', $agreement->id)
                ->where('interval', $agreement->interval)->where('currency', $agreement->currency)->first();
            if (! $peer || $peer->stripe_subscription_id === $agreement->stripe_subscription_id) {
                throw new RuntimeException('The selected subscription cannot be independently aligned.');
            }
            $this->renewalAlignmentItem($stripe, $peer, $at);
        }
        $anchor = $peer ? (int) $peer->paid_through : CarbonImmutable::parse($selection['preferred_billing_at'])->timestamp;
        if ($anchor <= $at || $anchor >= (int) $agreement->paid_through) {
            throw new RuntimeException('Stripe could not preview a changed date outside the current paid term.');
        }
        $preview = $stripe->post('invoices/create_preview', ['subscription' => $agreement->stripe_subscription_id,
            'subscription_details' => ['billing_cycle_anchor' => 'now', 'proration_behavior' => 'always_invoice', 'proration_date' => $anchor]]);
        $financials = $this->alignmentInvoiceAmounts($preview->successful() ? $preview->json() : null, $agreement);
        if ($financials['amount_due'] <= 0 || $financials['amount_due'] !== $financials['total']) {
            throw new RuntimeException('The scheduled phase did not preview a supported paid renewal.');
        }
        $date = CarbonImmutable::createFromTimestampUTC($anchor)->toIso8601String();
        $terms = [
            'selection' => $selection, 'scheduled' => true, 'alignment_at' => $anchor, 'alignment_invoice' => $financials,
            'subscription' => $agreement->stripe_subscription_id, 'customer' => $agreement->stripe_customer_id,
            'prior_invoice' => $agreement->last_paid_invoice_id, 'prior_price' => $agreement->price_id, 'prior_quantity' => (int) $agreement->quantity,
            'prior_interval' => $agreement->interval, 'prior_start' => $item['current_period_start'], 'prior_end' => (int) $agreement->paid_through,
            'currency' => $agreement->currency, 'price' => $agreement->price_id, 'quantity' => (int) $agreement->quantity,
            'interval' => $agreement->interval, 'automatic_tax' => false, 'item' => $item['id'],
        ];
        $old = [['subscription_id' => $agreement->id,
            'renews_at' => CarbonImmutable::createFromTimestampUTC($terms['prior_end'])->toIso8601String()]];
        $future = [$this->alignmentChargeLine($stripe, $agreement, $date, $financials)];
        if ($peer) {
            $old[] = ['subscription_id' => $peer->id, 'renews_at' => $date];
            $future[] = $this->alignmentChargeLine($stripe, $peer, $date, ['amount_due' => 0, 'unused_time_credit' => 0, 'tax_amount' => 0]);
        }

        return ['terms' => $terms, 'financials' => ['amount_due' => 0, 'next_total' => $financials['amount_due'],
            'renewal_at' => $date, 'previous_renewals' => $old, 'future_lines' => $future, 'consolidation' => $selection] + $financials];
    }

    /** Verify exact active, separately billed Stripe terms that can be copied into the scheduled phase. */
    private function renewalAlignmentItem(PendingRequest $stripe, object $agreement, int $at): array
    {
        if (! is_string($agreement->stripe_subscription_id) || ! is_string($agreement->last_paid_invoice_id)
            || $agreement->renewal_failure_invoice_id !== null || $agreement->renewal_cutoff_canceled_at !== null
            || (bool) $agreement->cancel_at_period_end || (int) $agreement->paid_through <= $at) {
            throw new RuntimeException('Renewal alignment requires a current paid subscription.');
        }
        $subscription = $this->fetchChangeSubscription($stripe, $agreement);
        $item = data_get($subscription, 'items.data.0');
        if (($subscription['status'] ?? null) !== 'active' || ($subscription['collection_method'] ?? null) !== 'charge_automatically'
            || ($subscription['latest_invoice'] ?? null) !== $agreement->last_paid_invoice_id || ! empty($subscription['schedule'])
            || ! empty($subscription['pending_update']) || ! empty($subscription['pause_collection']) || ! empty($subscription['cancel_at'])
            || ! empty($subscription['cancel_at_period_end']) || ! empty($subscription['discounts']) || ! empty($item['discounts'])
            || ! empty($subscription['default_tax_rates']) || ! empty($item['tax_rates']) || data_get($subscription, 'automatic_tax.enabled') === true
            || ! $this->matchesChangeItem($item, $agreement->price_id, (int) $agreement->quantity, $agreement->interval, $agreement->currency)
            || ! is_int($item['current_period_start'] ?? null) || $item['current_period_start'] > $at
            || ($item['current_period_end'] ?? null) !== (int) $agreement->paid_through) {
            throw new RuntimeException('The existing Stripe subscription cannot be copied into an independent schedule.');
        }

        return $item;
    }

    /** Verify a Stripe alignment or recurring preview uses the intended subscription's customer and currency. */
    private function alignmentInvoiceAmounts(mixed $invoice, object $agreement): array
    {
        if (! is_array($invoice) || ($invoice['livemode'] ?? null) !== self::liveMode() || ($invoice['customer'] ?? null) !== $agreement->stripe_customer_id
            || ($invoice['currency'] ?? null) !== $agreement->currency) {
            throw new RuntimeException('Stripe did not confirm the renewal alignment amounts.');
        }

        return $this->invoiceAmounts($invoice);
    }

    /** Show the scheduled charge and the normal future total independently for each product. */
    private function alignmentChargeLine(PendingRequest $stripe, object $agreement, string $date, array $financials): array
    {
        $recurring = $stripe->post('invoices/create_preview', ['subscription' => $agreement->stripe_subscription_id, 'preview_mode' => 'recurring']);
        $future = $this->alignmentInvoiceAmounts($recurring->successful() ? $recurring->json() : null, $agreement);

        return ['subscription_id' => $agreement->id, 'product_id' => $agreement->product_id, 'currency' => strtoupper($agreement->currency),
            'charge' => $financials['amount_due'], 'credit' => $financials['unused_time_credit'], 'tax' => $financials['tax_amount'],
            'renewal_at' => $date, 'future_total' => $future['amount_due']];
    }

    /**
     * Re-read the exact financial preview and subscription before an approval is consumed.
     *
     * @param array<string,mixed> $terms
     * @param array<string,int> $financials
     */
    public function verifyBillingChange(object $agreement, array $terms, array $financials, int $prorationAt): bool
    {
        $preview = match (true) {
            ($terms['annual_refund'] ?? false) => $this->previewAnnualRefund($agreement, now()->timestamp),
            isset($terms['alignment_at']) => $this->previewRenewalAlignment($agreement, $terms['selection'], now()->timestamp),
            default => $this->previewBillingChange($agreement, $terms['quantity'], $terms['interval'], $prorationAt),
        };
        // Accept an unchanged single-invoice quote saved by the earlier settlement format.
        if (($terms['annual_refund'] ?? false) && ! isset($terms['allocations']) && count($preview['terms']['allocations']) === 1) {
            $keys = array_flip(['invoice', 'intent', 'refund', 'tax', 'credit_detail']);
            $legacy = $preview['terms'];
            $legacy += array_intersect_key($legacy['allocations'][0], $keys);
            unset($legacy['allocations']);
            $preview['terms'] = $legacy;
        }

        return $preview['terms'] == $terms && $preview['financials'] == $financials;
    }

    /** Send or reconcile exactly one approved subscription change. */
    public function advanceBillingChange(string $id, bool $sendAuthorized = true): string
    {
        $stripe = $this->stripe()->withHeader('Stripe-Version', '2025-06-30.basil');

        return DB::transaction(function () use ($id, $stripe, $sendAuthorized): string {
            $query = DB::table('iq_billing_changes')->where('id', $id);
            $change = $query->firstOrFail();
            $agreement = DB::table('commercial_billing_agreements')->where('id', $change->agreement_id)->lockForUpdate()->firstOrFail();
            $change = $query->lockForUpdate()->firstOrFail();
            if (! in_array($change->state, ['processing', 'action_required', 'scheduled'], true)) {
                return $change->state;
            }
            $terms = json_decode($change->terms, true, flags: JSON_THROW_ON_ERROR);
            $financials = json_decode($change->financials, true, flags: JSON_THROW_ON_ERROR);
            if ($agreement->stripe_subscription_id !== $terms['subscription'] || $agreement->stripe_customer_id !== $terms['customer']
                || $agreement->last_paid_invoice_id !== $terms['prior_invoice'] || $agreement->renewal_cutoff_canceled_at !== null) {
                return 'processing';
            }
            if ($terms['annual_refund'] ?? false) {
                try {
                    return $this->advanceAnnualRefund($stripe, $query, $agreement, $change, $terms, $sendAuthorized);
                } catch (ConnectionException) {
                    // Commit any recorded provider attempt so reconciliation can recover a lost response.
                    return 'processing';
                }
            }
            if ($terms['scheduled'] ?? false) {
                return $this->advanceScheduledChange($stripe, $query, $agreement, $change, $terms, $sendAuthorized);
            }
            $invoiceId = $change->stripe_invoice_id;
            if ($invoiceId === null) {
                if (! $sendAuthorized || (int) $change->expires_at <= now()->timestamp) {
                    return 'processing';
                }
                $update = $stripe->withHeader('Idempotency-Key', 'foomake-billing-change-' . $change->id)
                    ->post('subscriptions/' . rawurlencode($terms['subscription']), $this->stripeChangeTerms($terms, (int) $change->proration_at)
                        + ['payment_behavior' => 'pending_if_incomplete']);
                $invoiceId = $update->json('latest_invoice');
                if (! $update->successful() || ! $this->matchesChangeSubscription($update->json(), $agreement)
                    || ! is_string($invoiceId) || ! str_starts_with($invoiceId, 'in_') || $invoiceId === $terms['prior_invoice']) {
                    return 'processing';
                }
                $query->update(['stripe_invoice_id' => $invoiceId]);
            }
            $invoice = $stripe->get('invoices/' . rawurlencode($invoiceId));
            if (! $invoice->successful() || $invoice->json('id') !== $invoiceId || $invoice->json('livemode') !== self::liveMode()
                || $invoice->json('customer') !== $terms['customer'] || $invoice->json('currency') !== $terms['currency']
                || ($invoice->json('parent.subscription_details.subscription') ?? $invoice->json('subscription')) !== $terms['subscription']
                || $invoice->json('billing_reason') !== 'subscription_update') {
                return 'processing';
            }
            if ($invoice->json('status') === 'void') {
                $query->update(['state' => 'failed']);

                return 'failed';
            }
            if ($invoice->json('status') === 'open') {
                $state = $this->changePaymentState($stripe, $invoiceId, $terms['customer']);
                $query->update(['state' => $state]);

                return $state;
            }
            if ($invoice->json('status') !== 'paid' || $invoice->json('paid_out_of_band', false) !== false
                || $invoice->json('amount_paid') !== $financials['amount_due']
                || $this->invoiceAmounts($invoice->json()) != $financials) {
                return 'processing';
            }
            $subscription = $this->fetchChangeSubscription($stripe, $agreement);
            $item = data_get($subscription, 'items.data.0');
            $end = data_get($item, 'current_period_end');
            if (($subscription['status'] ?? null) !== 'active' || ($subscription['pending_update'] ?? null) !== null
                || ($subscription['latest_invoice'] ?? null) !== $invoiceId || data_get($item, 'id') !== $terms['item']
                || ! $this->matchesChangeItem($item, $terms['price'], $terms['quantity'], $terms['interval'], $terms['currency'])
                || ! is_int($end) || $end < $terms['prior_end']) {
                return 'processing';
            }
            DB::table('commercial_billing_agreements')->where('id', $agreement->id)->update([
                'quantity' => $terms['quantity'], 'price_id' => $terms['price'], 'interval' => $terms['interval'],
                'paid_through' => $end, 'last_paid_invoice_id' => $invoiceId,
            ]);
            $query->update(['state' => 'succeeded']);

            return 'succeeded';
        });
    }

    /**
     * Quote annual cancellation against one verified paid invoice and its original capture.
     *
     * @return array{terms: array<string,mixed>, financials: array<string,mixed>}
     */
    public function previewAnnualRefund(object $agreement, int $at): array
    {
        $stripe = $this->stripe()->withHeader('Stripe-Version', '2025-06-30.basil');
        if ($agreement->product_id !== 'foomake-referrals-pro' || $agreement->interval !== 'year'
            || ! is_string($agreement->stripe_subscription_id) || ! is_string($agreement->last_paid_invoice_id)
            || $agreement->renewal_failure_invoice_id !== null || $agreement->renewal_cutoff_canceled_at !== null
            || (int) $agreement->paid_through <= $at) {
            throw new RuntimeException('Annual refunds require a current paid annual term.');
        }
        $subscription = $this->fetchChangeSubscription($stripe, $agreement);
        $item = data_get($subscription, 'items.data.0');
        $start = data_get($item, 'current_period_start');
        $end = data_get($item, 'current_period_end');
        if (($subscription['status'] ?? null) !== 'active' || ($subscription['pending_update'] ?? null) !== null
            || ($subscription['schedule'] ?? null) !== null
            || ($subscription['latest_invoice'] ?? null) !== $agreement->last_paid_invoice_id
            || ! $this->matchesChangeItem($item, $agreement->price_id, (int) $agreement->quantity, 'year', $agreement->currency)
            || ! is_int($start) || $start > $at || $end !== (int) $agreement->paid_through
            || CarbonImmutable::createFromTimestampUTC($start)->addYearNoOverflow()->timestamp !== $end) {
            throw new RuntimeException('The provider annual payment period requires reconciliation.');
        }
        $term = CarbonImmutable::createFromTimestampUTC($start);
        $consumed = 0;
        while ($consumed < 12 && $term->addMonthsNoOverflow($consumed)->timestamp <= $at) {
            $consumed++;
        }
        $unused = 12 - $consumed;
        if ($unused === 0) {
            throw new RuntimeException('There are no complete unused anniversary months.');
        }
        $sources = $this->annualPaidInvoices($stripe, $agreement, $start, $end);
        $allocations = [];
        $captures = [];
        $paid = $prior = $tax = $refund = $unusedPaid = $excess = 0;
        foreach ($sources as $source) {
            if ($source['service_start'] > $at) {
                throw new RuntimeException('A paid annual adjustment starts after the quote time.');
            }
            [$months, $unit] = $this->annualPaidMonths($term, $source['service_start']);
            $allocation = $this->quoteAnnualAllocation($stripe, $agreement, $source, $unused, $months, $unit);
            if (isset($captures[$allocation['intent']])) {
                throw new RuntimeException('One payment was attributed to multiple historical invoices.');
            }
            $captures[$allocation['intent']] = true;
            $paid += $source['amount_paid'];
            $prior += $allocation['prior'];
            $unusedPaid += $allocation['unused_paid'];
            $tax += $allocation['tax'];
            $refund += $allocation['refund'];
            $excess += $allocation['excess'];
            if ($allocation['refund'] > 0) {
                $allocations[] = $allocation;
            }
        }
        if ($excess > 0 && $refund > 0) {
            if ($tax !== 0 || array_filter($sources, static fn (array $source): bool => $source['total_taxes'] !== [])) {
                throw new RuntimeException('A previous refund cannot be reallocated across taxable annual sources.');
            }
            foreach ($allocations as $index => $allocation) {
                $offset = min($excess, $allocation['refund']);
                $refund -= $offset;
                $excess -= $offset;
                $allocation['refund'] -= $offset;
                $allocation['credit_detail'] = ['amount' => $allocation['refund']];
                if ($allocation['refund'] === 0) {
                    unset($allocations[$index]);
                } else {
                    if (! $this->verifyAnnualCreditPreview($stripe, $agreement, $allocation)) {
                        throw new RuntimeException('Stripe could not confirm the remaining reimbursement across annual sources.');
                    }
                    $allocations[$index] = $allocation;
                }
                if ($excess === 0) {
                    break;
                }
            }
        }
        if ($refund === 0) {
            throw new RuntimeException('There is no remaining refundable amount for the unused months.');
        }
        $terms = [
            'annual_refund' => true, 'subscription' => $agreement->stripe_subscription_id, 'customer' => $agreement->stripe_customer_id,
            'prior_invoice' => $agreement->last_paid_invoice_id, 'prior_end' => $end,
            'currency' => $agreement->currency, 'price' => $agreement->price_id, 'allocations' => array_values($allocations),
        ];
        $financials = ['base_amount' => $paid, 'discount_amount' => 0, 'unused_time_credit' => 0, 'amount_due' => 0,
            'credit_or_refund_amount' => $refund, 'refund' => [
                'term_start' => $term->toIso8601String(), 'term_end' => CarbonImmutable::createFromTimestampUTC($end)->toIso8601String(),
                'consumed_months' => $consumed, 'unused_full_months' => $unused, 'unused_net_paid' => $unusedPaid,
                'refund_rate_bps' => 7000, 'prior_refund_adjustment' => $prior, 'refundable_tax_adjustment' => $tax,
                'refund_total' => $refund, 'currency' => strtoupper($agreement->currency),
            ],
        ];

        return ['terms' => $terms, 'financials' => $financials];
    }

    /** Allocate a paid invoice over its funded anniversary months, including its original partial billing month. */
    private function annualPaidMonths(CarbonImmutable $term, int $from): array
    {
        for ($index = 0; $index < 12; $index++) {
            $start = $term->addMonthsNoOverflow($index)->timestamp;
            $end = $term->addMonthsNoOverflow($index + 1)->timestamp;
            if ($from === $start) {
                return [12 - $index, 1];
            }
            if ($from < $end && $from > $start) {
                $seconds = $end - $start;

                return [(11 - $index) * $seconds + $end - $from, $seconds];
            }
        }

        throw new RuntimeException('The paid invoice does not cover any months of the annual term.');
    }

    /** Quote one original capture, with a provider-verified credit-note breakout where tax applies. */
    private function quoteAnnualAllocation(
        PendingRequest $stripe,
        object $agreement,
        array $invoice,
        int $unused,
        int $months,
        int $unit
    ): array {
        $capture = $this->annualRefundCapture($stripe, $agreement, $invoice);
        $paid = $invoice['amount_paid'];
        $prior = $capture['refunded'];
        $netPaid = $invoice['total_excluding_tax'] ?? $paid;
        if ($unused * $unit > $months) {
            throw new RuntimeException('The annual invoice does not fund the quoted remaining months.');
        }
        $unusedPaid = intdiv($netPaid * $unused * $unit + intdiv($months, 2), $months);
        $netRefund = intdiv($netPaid * $unused * $unit * 7 + $months * 5, $months * 10);
        $tax = 0;
        $excess = max(0, $prior - $netRefund);
        $detail = ['amount' => max(0, $netRefund - $prior)];
        $refund = $detail['amount'];
        $taxLines = [];
        if ($this->requiresPairedAnnualTax($invoice)) {
            [$detail, $taxLines, $tax] = $this->pairedAnnualTax($invoice, $unused * $unit * 7, $months * 10);
            if ($prior !== 0) {
                [$detail, $taxLines, $previousNet, $previousTax] = $this->remainingPairedAnnualTax(
                    $stripe, $agreement, $invoice, $taxLines, $capture['settled_refunds']
                );
                $netRefund -= $previousNet;
                $tax -= $previousTax;
            }
            $refund = $netRefund + $tax;
            $excess = 0;
            if ($refund < 0 || $refund > $paid - $prior || $netRefund < 0) {
                throw new RuntimeException('The signed adjustment does not match the refundable capture balance.');
            }
        } elseif ($invoice['total_taxes'] !== []) {
            $multiline = count($invoice['lines']['data']) > 1;
            $original = $multiline ? $this->taxedAnnualProrationDebit($invoice) : $invoice['lines']['data'][0];
            $previous = $prior === 0 ? ['net' => 0, 'line_amount' => 0]
                : $this->annualTaxedReimbursements($stripe, $agreement, $invoice, $original, $capture['settled_refunds']);
            $netRefund -= $previous['net'];
            if ($netRefund > 0) {
                $proportional = $multiline
                    ? intdiv($original['amount'] * $netRefund + intdiv($original['net_amount'], 2), $original['net_amount'])
                    : intdiv($original['amount'] * $unused * 7 + 60, 120) - $previous['line_amount'];
                [$line, $refund] = $this->previewTaxedAnnualCredit($stripe, $agreement, $invoice, $original, $proportional, $netRefund, $prior);
                $tax = $refund - $netRefund;
                $detail = ['lines' => [$line]];
                $excess = 0;
            } else {
                $refund = 0;
                $excess = max(0, -$netRefund);
            }
        }
        $allocation = ['invoice' => $invoice['id'], 'intent' => $capture['intent'], 'refund' => $refund,
            'tax' => $tax, 'credit_detail' => $detail, 'prior' => $prior, 'unused_paid' => $unusedPaid, 'excess' => $excess];
        if ($taxLines !== []) {
            $allocation['tax_lines'] = $taxLines;
        }
        if ($refund > 0 && ! $this->verifyAnnualCreditPreview($stripe, $agreement, $allocation)) {
            throw new RuntimeException('Stripe could not verify the exact annual credit note.');
        }

        return $allocation;
    }

    /** Identify linked adjustments whose negative line must appear in the credit note. */
    private function requiresPairedAnnualTax(array $invoice): bool
    {
        $lines = data_get($invoice, 'lines.data', []);
        if (count($lines) !== 2 || ($invoice['total_taxes'] ?? []) === []) {
            return false;
        }
        $keys = [];
        foreach ($lines as $line) {
            $rates = $this->annualProrationTaxByRate($line['taxes'] ?? []);
            $keys[] = array_map(static fn (array $rate): string => $rate['behavior'], $rates);
            $net = $line['amount'] - array_sum(array_column(array_filter($rates,
                static fn (array $rate): bool => $rate['behavior'] === 'inclusive'), 'amount'));
            foreach ($rates as $rate) {
                if ($rate['taxable'] !== $net) {
                    return true;
                }
            }
        }

        return $keys[0] !== $keys[1] || array_filter($invoice['total_taxes'], static fn (array $tax): bool => $tax['amount'] < 0) !== [];
    }

    /** Preserve the historical signed lines and accept only an exactly representable tax split. */
    private function pairedAnnualTax(array $invoice, int $numerator, int $denominator): array
    {
        [$first, $second] = $invoice['lines']['data'];
        [$debit, $credit] = $first['amount'] > 0 ? [$first, $second] : [$second, $first];
        $scale = static function (int $value) use ($numerator, $denominator): int {
            if (abs($value) > 99999999 || ($value * $numerator) % $denominator !== 0) {
                throw new RuntimeException('Stripe cannot reproduce this mixed adjustment in exact minor units.');
            }

            return intdiv($value * $numerator, $denominator);
        };
        if ($debit['amount'] <= 0 || $credit['amount'] >= 0 || ($invoice['billing_reason'] ?? null) !== 'subscription_update') {
            throw new RuntimeException('The mixed adjustment does not contain two linked signed lines.');
        }
        $detail = [];
        $taxLines = [];
        $mapped = [];
        $net = 0;
        foreach ([$debit, $credit] as $line) {
            if (! is_string($line['id'] ?? null) || ! str_starts_with($line['id'], 'il_')
                || array_sum(array_column($line['discount_amounts'] ?? [], 'amount')) !== 0) {
                throw new RuntimeException('The mixed adjustment has an unattributed discount or invoice line.');
            }
            $net += $line['amount'];
            $taxes = $this->annualProrationTaxByRate($line['taxes'] ?? []);
            foreach ($taxes as $rate => &$tax) {
                if (! is_int($tax['taxable']) || ($tax['taxable'] !== 0 && ($tax['taxable'] > 0) !== ($line['amount'] > 0))
                    || ($tax['amount'] !== 0 && ($tax['amount'] > 0) !== ($line['amount'] > 0))) {
                    throw new RuntimeException('Stripe did not identify the historical taxable basis of both lines.');
                }
                if ($tax['behavior'] === 'inclusive') {
                    $net -= $tax['amount'];
                }
                if (isset($mapped[$rate]) && $mapped[$rate]['behavior'] !== $tax['behavior']) {
                    throw new RuntimeException('The same Stripe rate has conflicting tax behavior.');
                }
                $mapped[$rate] = ['behavior' => $tax['behavior'], 'amount' => ($mapped[$rate]['amount'] ?? 0) + $tax['amount']];
                $tax['amount'] = $scale($tax['amount']);
                $tax['taxable'] = $scale($tax['taxable']);
            }
            unset($tax);
            $amount = $scale($line['amount']);
            $detail[] = ['type' => 'invoice_line_item', 'invoice_line_item' => $line['id'], 'amount' => $amount];
            $taxLines[$line['id']] = ['amount' => $amount, 'rates' => $taxes];
        }
        ksort($mapped);
        $totals = $this->annualProrationTaxByRate($invoice['total_taxes']);
        foreach ($totals as &$total) {
            unset($total['taxable']);
        }
        unset($total);
        if ($net !== $invoice['total_excluding_tax'] || $mapped != $totals) {
            throw new RuntimeException('The signed lines did not reconcile to the historical invoice total.');
        }

        return [['lines' => $detail], $taxLines, array_sum(array_map(static fn (array $rate): int => $scale($rate['amount']), $mapped))];
    }

    /** Deduct only previous reimbursements that Stripe ties to the same exact signed lines and taxable bases. */
    private function remainingPairedAnnualTax(
        PendingRequest $stripe,
        object $agreement,
        array $invoice,
        array $remaining,
        array $settled,
    ): array {
        $response = $stripe->get('credit_notes', ['invoice' => $invoice['id'], 'limit' => 100]);
        if (! $response->successful() || $response->json('has_more') !== false || ! is_array($response->json('data'))) {
            throw new RuntimeException('Stripe could not identify the earlier mixed-tax reimbursements.');
        }
        $debit = collect($invoice['lines']['data'])->first(static fn (array $line): bool => $line['amount'] > 0);
        $net = $tax = 0;
        foreach ($response->json('data') as $note) {
            if (($note['status'] ?? null) === 'void') {
                continue;
            }
            $refunds = $note['refunds'] ?? null;
            $lines = data_get($note, 'lines.data');
            $total = $note['total'] ?? null;
            $offset = is_array($lines) ? collect($lines)->firstWhere('invoice_line_item', $debit['id']) : null;
            $amount = $offset['amount'] ?? null;
            if (($note['status'] ?? null) !== 'issued' || ! is_int($amount) || $amount <= 0 || $amount > $debit['amount']
                || ! is_int($total) || $total <= 0 || ! is_array($refunds) || $refunds === []) {
                throw new RuntimeException('An earlier mixed-tax credit has incomplete source evidence.');
            }
            [, $linkedLines, $noteTax] = $this->pairedAnnualTax($invoice, $amount, $debit['amount']);
            $numerator = $invoice['total_excluding_tax'] * $amount;
            if ($numerator % $debit['amount'] !== 0 || intdiv($numerator, $debit['amount']) + $noteTax !== $total
                || ! $this->matchesAnnualCredit($note, $invoice['id'], $agreement, $total, $noteTax, $linkedLines)) {
                throw new RuntimeException('A previous mixed-tax credit changed the original taxable basis.');
            }
            $refunded = 0;
            foreach ($refunds as $refund) {
                $id = $refund['refund'] ?? null;
                if (! is_string($id) || ! isset($settled[$id]) || $settled[$id] > $total - $refunded) {
                    throw new RuntimeException('A previous mixed-tax credit did not match settled cash refunds.');
                }
                $refunded += $settled[$id];
                unset($settled[$id]);
            }
            if ($refunded !== $total) {
                throw new RuntimeException('A previous mixed-tax credit included amounts outside the paid capture.');
            }
            foreach ($linkedLines as $id => $line) {
                if (abs($line['amount']) > abs($remaining[$id]['amount'])) {
                    throw new RuntimeException('A previous mixed-tax refund exhausted one of the eligible lines.');
                }
                $remaining[$id]['amount'] -= $line['amount'];
                foreach ($line['rates'] as $rate => $values) {
                    $remaining[$id]['rates'][$rate]['taxable'] -= $values['taxable'];
                    $remaining[$id]['rates'][$rate]['amount'] -= $values['amount'];
                }
            }
            $net += $total - $noteTax;
            $tax += $noteTax;
        }
        if ($settled !== []) {
            throw new RuntimeException('An earlier mixed-tax refund did not match a verified invoice credit note.');
        }
        $detail = [];
        foreach ($remaining as $id => $line) {
            if ($line['amount'] !== 0) {
                $detail[] = ['type' => 'invoice_line_item', 'invoice_line_item' => $id, 'amount' => $line['amount']];
            }
        }

        return [['lines' => $detail], $remaining, $net, $tax];
    }

    /** Net a linked seat-upgrade debit and credit with matching provider tax treatment. */
    private function taxedAnnualProrationDebit(array $invoice): array
    {
        [$first, $second] = $invoice['lines']['data'];
        [$debit, $credit] = $first['amount'] > 0 ? [$first, $second] : [$second, $first];
        if (count($invoice['lines']['data']) !== 2 || $debit['amount'] <= 0 || $credit['amount'] >= 0
            || ($invoice['billing_reason'] ?? null) !== 'subscription_update'
            || array_sum(array_column($debit['discount_amounts'] ?? [], 'amount')) !== 0
            || array_sum(array_column($credit['discount_amounts'] ?? [], 'amount')) !== 0) {
            throw new RuntimeException('The taxed historical debit and credit could not be attributed.');
        }
        $debitTax = $this->annualProrationTaxByRate($debit['taxes'] ?? []);
        $creditTax = $this->annualProrationTaxByRate($credit['taxes'] ?? []);
        $invoiceTax = $this->annualProrationTaxByRate($invoice['total_taxes']);
        if ($debitTax === [] || array_keys($debitTax) !== array_keys($creditTax) || array_keys($debitTax) !== array_keys($invoiceTax)) {
            throw new RuntimeException('The historical debit and credit have different tax treatment.');
        }
        $debitNet = $this->annualProrationLineNet($debit, $debitTax);
        $creditNet = $this->annualProrationLineNet($credit, $creditTax);
        if ($debitNet <= 0 || $creditNet >= 0 || $debitNet + $creditNet !== ($invoice['total_excluding_tax'] ?? null)) {
            throw new RuntimeException('Stripe could not reconcile the net historical proration.');
        }
        foreach ($debitTax as $rate => $tax) {
            if ($tax['behavior'] !== $creditTax[$rate]['behavior'] || $tax['behavior'] !== $invoiceTax[$rate]['behavior']
                || $tax['amount'] + $creditTax[$rate]['amount'] !== $invoiceTax[$rate]['amount']) {
                throw new RuntimeException('Stripe could not reconcile tax on the settled annual adjustment.');
            }
        }

        return $debit + ['net_amount' => $debitNet];
    }

    /** Read Stripe's individual rate breakdown without losing signed credit amounts. */
    private function annualProrationTaxByRate(array $taxes): array
    {
        $rates = [];
        foreach ($taxes as $tax) {
            $rate = data_get($tax, 'tax_rate_details.tax_rate');
            if (! is_string($rate) || ! str_starts_with($rate, 'txr_') || isset($rates[$rate])
                || ! is_int($tax['amount'] ?? null) || abs($tax['amount']) > 99999999
                || ! in_array($tax['tax_behavior'] ?? null, ['inclusive', 'exclusive'], true)) {
                throw new RuntimeException('Stripe did not provide attributable proration tax evidence.');
            }
            $rates[$rate] = ['amount' => $tax['amount'], 'behavior' => $tax['tax_behavior'], 'taxable' => $tax['taxable_amount'] ?? null];
        }
        ksort($rates);

        return $rates;
    }

    /** Back out tax contained in a line and verify every rate uses the proven net amount. */
    private function annualProrationLineNet(array $line, array $rates): int
    {
        $net = $line['amount'];
        foreach ($rates as $rate) {
            if ($rate['behavior'] === 'inclusive') {
                $net -= $rate['amount'];
            }
        }
        foreach ($rates as $rate) {
            if ($rate['taxable'] !== $net || ($net > 0 ? $rate['amount'] < 0 : $rate['amount'] > 0)) {
                throw new RuntimeException('Stripe did not report a common net tax basis for this line.');
            }
        }

        return $net;
    }

    /** Verify that the exact approved provider refund still fits this invoice. */
    private function verifyAnnualCreditPreview(PendingRequest $stripe, object $agreement, array $allocation): bool
    {
        $credit = $stripe->get('credit_notes/preview', [
            'invoice' => $allocation['invoice'], 'refund_amount' => $allocation['refund'],
        ] + $allocation['credit_detail']);

        return $credit->successful() && $this->matchesAnnualCredit(
            $credit->json(), $allocation['invoice'], $agreement, $allocation['refund'], $allocation['tax'], $allocation['tax_lines'] ?? []
        );
    }

    /** Ask Stripe to attribute and round tax on the original discounted invoice line. */
    private function previewTaxedAnnualCredit(
        PendingRequest $stripe,
        object $agreement,
        array $invoice,
        array $line,
        int $proportional,
        int $netRefund,
        int $refunded
    ): array {
        if (! is_string($line['id'] ?? null) || ! str_starts_with($line['id'], 'il_')
            || $line['amount'] > intdiv(PHP_INT_MAX - 60, 84) || $netRefund <= 0) {
            throw new RuntimeException('The original taxed line cannot be allocated.');
        }
        foreach ([0, 1, -1, 2, -2] as $offset) {
            $amount = $proportional + $offset;
            if ($amount <= 0 || $amount > $line['amount']) {
                continue;
            }
            $detail = ['type' => 'invoice_line_item', 'invoice_line_item' => $line['id'], 'amount' => $amount];
            $preview = $stripe->get('credit_notes/preview', ['invoice' => $invoice['id'], 'lines' => [$detail]]);
            $gross = $preview->json('total');
            if ($preview->successful() && is_int($gross) && $gross >= $netRefund && $gross <= $invoice['amount_paid'] - $refunded
                && $preview->json('total_excluding_tax') === $netRefund
                && $this->matchesAnnualCredit($preview->json(), $invoice['id'], $agreement, $gross, $gross - $netRefund)) {
                return [$detail, $gross];
            }
        }

        throw new RuntimeException('Stripe could not match the annual tax and rounding to the settled payment.');
    }

    /** Allocate prior cash reimbursements to the exact taxed line using issued Stripe credit notes. */
    private function annualTaxedReimbursements(PendingRequest $stripe, object $agreement, array $invoice, array $original, array $settled): array
    {
        $response = $stripe->get('credit_notes', ['invoice' => $invoice['id'], 'limit' => 100]);
        if (! $response->successful() || $response->json('has_more') !== false || ! is_array($response->json('data'))) {
            throw new RuntimeException('Stripe could not identify the tax attributes of earlier reimbursements.');
        }

        $net = 0;
        $lineAmount = 0;
        foreach ($response->json('data') as $note) {
            if (($note['status'] ?? null) === 'void') {
                continue;
            }
            $refunds = $note['refunds'] ?? null;
            $lines = data_get($note, 'lines.data');
            $total = $note['total'] ?? null;
            $netAmount = $note['total_excluding_tax'] ?? null;
            $creditLine = $lines[0] ?? [];
            $amount = $creditLine['amount'] ?? null;
            if (($note['status'] ?? null) !== 'issued' || ! is_int($total) || ! is_int($netAmount)
                || $total <= 0 || $netAmount < 0 || $netAmount > $total || ! is_array($refunds) || $refunds === []
                || data_get($note, 'lines.has_more') !== false || ! is_array($lines) || count($lines) !== 1
                || ($creditLine['type'] ?? null) !== 'invoice_line_item' || ($creditLine['invoice_line_item'] ?? null) !== $original['id']
                || ! is_int($amount) || $amount <= 0 || $amount > $original['amount'] - $lineAmount
                || ! $this->matchesAnnualCredit($note, $invoice['id'], $agreement, $total, $total - $netAmount)) {
                throw new RuntimeException('A previous reimbursement cannot be allocated to the original taxed line.');
            }
            $linked = 0;
            foreach ($refunds as $refund) {
                $id = $refund['refund'] ?? null;
                if (! is_string($id) || ! isset($settled[$id]) || $settled[$id] > $total - $linked) {
                    throw new RuntimeException('A previous credit note did not match the settled annual refunds.');
                }
                $linked += $settled[$id];
                unset($settled[$id]);
            }
            if ($linked !== $total) {
                throw new RuntimeException('A previous credit note included funds outside the paid capture.');
            }
            $net += $netAmount;
            $lineAmount += $amount;
        }
        if ($settled !== []) {
            throw new RuntimeException('An earlier cash reimbursement has no verified tax allocation.');
        }

        return ['net' => $net, 'line_amount' => $lineAmount];
    }

    /** Match paid term invoices chronologically and preserve Stripe's source links for each upgrade credit. */
    private function annualPaidInvoices(PendingRequest $stripe, object $agreement, int $start, int $end): array
    {
        $history = $stripe->get('invoices', ['subscription' => $agreement->stripe_subscription_id, 'status' => 'paid',
            'created' => ['gte' => $start], 'limit' => 100]);
        $rows = $history->json('data');
        if (! $history->successful() || $history->json('has_more') !== false || ! is_array($rows) || $rows === []
            || ($rows[0]['id'] ?? null) !== $agreement->last_paid_invoice_id) {
            throw new RuntimeException('The settled annual invoice history is incomplete.');
        }

        $sources = [];
        $previous = null;
        foreach (array_reverse($rows) as $row) {
            $this->assertAnnualInvoice($row, $agreement);
            $lines = data_get($row, 'lines.data');
            $debits = array_values(array_filter($lines, static fn (array $line): bool => $line['amount'] > 0));
            $debit = $debits[0] ?? null;
            $serviceStart = data_get($debit, 'period.start');
            $quantity = $debit['quantity'] ?? null;
            if (isset($sources[$row['id']]) || count($debits) !== 1 || ! is_int($serviceStart)
                || data_get($debit, 'period.end') !== $end || ! is_string($debit['id'] ?? null)
                || (data_get($debit, 'pricing.price_details.price') ?? data_get($debit, 'price.id')) !== $agreement->price_id
                || ! is_int($quantity) || $quantity < 1 || $quantity > (int) $agreement->quantity) {
                throw new RuntimeException('A paid annual invoice line could not be allocated to the approved terms.');
            }
            if ($previous === null ? $serviceStart !== $start : ! $this->matchesAnnualSeatProration($row, $debit, $previous, $end)) {
                throw new RuntimeException('The annual upgrade credit did not match its original service period and paid allocation.');
            }
            $sources[$row['id']] = $row + ['service_start' => $serviceStart];
            $previous = ['invoice' => $row['id'], 'line' => $debit['id'], 'quantity' => $quantity, 'start' => $serviceStart];
        }
        if ($previous['quantity'] !== (int) $agreement->quantity) {
            throw new RuntimeException('The current annual seats do not match the final paid allocation.');
        }

        return $sources;
    }

    /** Reject incomplete, foreign or externally funded invoices before allocating paid service. */
    private function assertAnnualInvoice(array $row, object $agreement): void
    {
        if (! is_string($row['id'] ?? null) || ! str_starts_with($row['id'], 'in_')
            || ($row['livemode'] ?? null) !== self::liveMode() || ($row['status'] ?? null) !== 'paid'
            || ($row['paid_out_of_band'] ?? false) !== false || ($row['customer'] ?? null) !== $agreement->stripe_customer_id
            || (data_get($row, 'parent.subscription_details.subscription') ?? ($row['subscription'] ?? null)) !== $agreement->stripe_subscription_id
            || ($row['currency'] ?? null) !== $agreement->currency || ! is_int($row['amount_paid'] ?? null) || $row['amount_paid'] <= 0
            || $row['amount_paid'] > 99999999 || $row['amount_paid'] !== ($row['total'] ?? null)
            || ($row['amount_remaining'] ?? null) !== 0 || ! is_array($row['total_taxes'] ?? null)
            || ($row['pre_payment_credit_notes_amount'] ?? null) !== 0 || data_get($row, 'lines.has_more') !== false
            || ! is_array(data_get($row, 'lines.data'))) {
            throw new RuntimeException('The original paid annual invoice cannot be matched without further allocation.');
        }
        $net = $row['total_excluding_tax'] ?? $row['total'];
        foreach ($row['lines']['data'] as $line) {
            if (! is_int($line['amount'] ?? null) || abs($line['amount']) > 99999999
                || ($line['currency'] ?? null) !== $agreement->currency) {
                throw new RuntimeException('An annual invoice line cannot be allocated.');
            }
        }
        $paired = $this->requiresPairedAnnualTax($row);
        if (! is_int($net) || $net <= 0 || ($net > $row['total'] && ! $paired)
            || ! $this->matchesAnnualTax($row, $row['total'] - $net, $paired)) {
            throw new RuntimeException('The invoice tax breakdown could not be reconciled.');
        }
    }

    /** Match a paid seat increase to its two Stripe proration lines and the exact credited prior debit. */
    private function matchesAnnualSeatProration(array $invoice, array $debit, array $previous, int $end): bool
    {
        $lines = data_get($invoice, 'lines.data');
        $credit = $debit['id'] === $lines[0]['id'] ? ($lines[1] ?? []) : $lines[0];
        $start = data_get($debit, 'period.start');
        $debitParent = data_get($debit, 'parent.subscription_item_details');
        $creditParent = data_get($credit, 'parent.subscription_item_details');
        $subtotal = $debit['amount'] + ($credit['amount'] ?? 0);

        return ($invoice['billing_reason'] ?? null) === 'subscription_update' && count($lines) === 2
            && ($credit['amount'] ?? 0) < 0
            && ($invoice['total_taxes'] !== [] || $subtotal === ($invoice['total_excluding_tax'] ?? $invoice['total']))
            && ($debitParent['proration'] ?? null) === true && ($creditParent['proration'] ?? null) === true
            && ($debitParent['subscription'] ?? null) === ($creditParent['subscription'] ?? null)
            && is_string($debitParent['subscription_item'] ?? null)
            && $debitParent['subscription_item'] === ($creditParent['subscription_item'] ?? null)
            && (data_get($credit, 'pricing.price_details.price') ?? data_get($credit, 'price.id')) ===
                (data_get($debit, 'pricing.price_details.price') ?? data_get($debit, 'price.id'))
            && $start > $previous['start'] && data_get($credit, 'period.start') === $start && data_get($credit, 'period.end') === $end
            && ($credit['quantity'] ?? null) === $previous['quantity'] && $debit['quantity'] > $previous['quantity']
            && data_get($creditParent, 'proration_details.credited_items.invoice') === $previous['invoice']
            && data_get($creditParent, 'proration_details.credited_items.invoice_line_items') === [$previous['line']];
    }

    /** Verify the original paid Stripe capture and account for an observable previous reimbursement. */
    private function annualRefundCapture(PendingRequest $stripe, object $agreement, array $invoice): array
    {
        $payments = $stripe->get('invoice_payments', ['invoice' => $invoice['id'], 'status' => 'paid', 'limit' => 2]);
        $id = $payments->json('data.0.payment.payment_intent');
        if (! $payments->successful() || $payments->json('has_more') !== false || count((array) $payments->json('data')) !== 1
            || $payments->json('data.0.invoice') !== $invoice['id'] || $payments->json('data.0.livemode') !== self::liveMode()
            || $payments->json('data.0.status') !== 'paid' || $payments->json('data.0.currency') !== $agreement->currency
            || $payments->json('data.0.payment.type') !== 'payment_intent' || $payments->json('data.0.amount_paid') !== $invoice['amount_paid']
            || ! is_string($id) || ! str_starts_with($id, 'pi_')) {
            throw new RuntimeException('The annual payment cannot be allocated to one verified capture.');
        }
        $intent = $stripe->get('payment_intents/' . rawurlencode($id), ['expand' => ['latest_charge']]);
        $charge = $intent->json('latest_charge.id');
        $prior = $intent->json('latest_charge.amount_refunded');
        $credited = $invoice['post_payment_credit_notes_amount'] ?? null;
        if (! $intent->successful() || $intent->json('id') !== $id || $intent->json('livemode') !== self::liveMode()
            || $intent->json('customer') !== $agreement->stripe_customer_id || $intent->json('currency') !== $agreement->currency
            || $intent->json('status') !== 'succeeded' || $intent->json('amount_received') !== $invoice['amount_paid']
            || $intent->json('latest_charge.payment_intent') !== $id || $intent->json('latest_charge.livemode') !== self::liveMode()
            || $intent->json('latest_charge.captured') !== true || $intent->json('latest_charge.disputed') !== false
            || $intent->json('latest_charge.amount_captured') !== $invoice['amount_paid'] || ! is_int($prior) || $prior < 0
            || $prior > $invoice['amount_paid'] || ! is_int($credited) || $credited < 0 || ($credited !== 0 && $credited !== $prior)
            || ! is_string($charge) || ! str_starts_with($charge, 'ch_')) {
            throw new RuntimeException('Existing credits or refunds on the annual capture are not fully reconciled.');
        }
        $refunds = $stripe->get('refunds', ['charge' => $charge, 'limit' => 100]);
        if (! $refunds->successful() || $refunds->json('has_more') !== false || ! is_array($refunds->json('data'))) {
            throw new RuntimeException('Existing reimbursements on the annual capture could not be verified.');
        }
        $refunded = 0;
        $seen = [];
        $settled = [];
        foreach ($refunds->json('data') as $refund) {
            $refundId = $refund['id'] ?? null;
            $amount = $refund['amount'] ?? null;
            $status = $refund['status'] ?? null;
            if (! is_string($refundId) || ! str_starts_with($refundId, 're_') || isset($seen[$refundId])
                || ($refund['charge'] ?? null) !== $charge || ($refund['payment_intent'] ?? null) !== $id
                || ($refund['currency'] ?? null) !== $agreement->currency || ! is_int($amount) || $amount <= 0
                || ! in_array($status, ['succeeded', 'failed', 'canceled'], true)) {
                throw new RuntimeException('A previous annual reimbursement is unsettled or could not be allocated.');
            }
            $seen[$refundId] = true;
            if ($status === 'succeeded') {
                if ($amount > $prior - $refunded) {
                    throw new RuntimeException('A previous annual reimbursement exceeds the verified refund total.');
                }
                $refunded += $amount;
                $settled[$refundId] = $amount;
            }
        }
        if ($refunded !== $prior) {
            throw new RuntimeException('The verified annual reimbursements do not match the original capture.');
        }

        return ['intent' => $id, 'refunded' => $refunded, 'settled_refunds' => $settled];
    }

    /** Compare the exact Stripe credit-note amount before and after the confirmed action. */
    private function matchesAnnualCredit(mixed $credit, string $invoiceId, object $agreement, int $amount, int $tax, array $taxLines = []): bool
    {
        return is_array($credit) && ($credit['livemode'] ?? null) === self::liveMode()
            && ($credit['invoice'] ?? null) === $invoiceId && ($credit['customer'] ?? null) === $agreement->stripe_customer_id
            && ($credit['currency'] ?? null) === $agreement->currency && ($credit['total'] ?? null) === $amount
            && ($credit['post_payment_amount'] ?? null) === $amount && ($credit['pre_payment_amount'] ?? 0) === 0
            && (($tax === 0 && $taxLines === []) || ($credit['total_excluding_tax'] ?? null) === $amount - $tax)
            && $this->matchesAnnualTax($credit, $tax, $taxLines !== [])
            && ($taxLines === [] || $this->matchesPairedCreditLines($credit, $taxLines));
    }

    /** Compare the issued and previewed line IDs, signed amounts, rates and taxable bases. */
    private function matchesPairedCreditLines(array $document, array $expected): bool
    {
        $lines = data_get($document, 'lines.data');
        if (! is_array($lines) || data_get($document, 'lines.has_more') !== false || count($lines) !== count($expected)) {
            return false;
        }
        $actual = [];
        try {
            foreach ($lines as $line) {
                $id = $line['invoice_line_item'] ?? null;
                if (! is_string($id) || isset($actual[$id]) || ($line['type'] ?? null) !== 'invoice_line_item'
                    || ! is_int($line['amount'] ?? null)) {
                    return false;
                }
                $actual[$id] = ['amount' => $line['amount'], 'rates' => $this->annualProrationTaxByRate($line['taxes'] ?? [])];
            }
        } catch (RuntimeException) {
            return false;
        }
        // MySQL JSON columns do not preserve the insertion order of nested object keys.
        foreach ($expected as &$line) {
            $rates = array_map(static fn (array $tax): array => [
                'amount' => $tax['amount'], 'behavior' => $tax['behavior'], 'taxable' => $tax['taxable'],
            ], $line['rates']);
            ksort($rates);
            $line = ['amount' => $line['amount'], 'rates' => $rates];
        }
        unset($line);
        ksort($actual);
        ksort($expected);

        return $actual === $expected;
    }

    /** Require the provider tax total to match the difference between the gross and net amounts. */
    private function matchesAnnualTax(array $document, int $expected, bool $signed = false): bool
    {
        $taxes = $document['total_taxes'] ?? [];
        if (! is_array($taxes)) {
            return false;
        }
        $total = 0;
        foreach ($taxes as $tax) {
            $amount = $tax['amount'] ?? null;
            if (! is_int($amount) || abs($amount) > 99999999 || (! $signed && ($amount < 0 || $amount > $expected - $total))) {
                return false;
            }
            $total += $amount;
        }

        return $total === $expected;
    }

    /** Reconcile one confirmed invoice-linked refund, then terminate only the refunded subscription. */
    private function advanceAnnualRefund(
        PendingRequest $stripe,
        Builder $query,
        object $agreement,
        object $change,
        array $terms,
        bool $sendAuthorized
    ): string {
        $allocations = $terms['allocations'] ?? [$terms];
        $multiple = count($allocations) > 1;
        $sources = $change->stripe_refund_sources === null
            ? [] : json_decode($change->stripe_refund_sources, true, flags: JSON_THROW_ON_ERROR);
        $started = false;
        $allSettled = true;
        foreach ($allocations as $allocation) {
            $invoice = $allocation['invoice'];
            $amount = $allocation['refund'];
            $credit = $stripe->get('credit_notes', ['invoice' => $invoice, 'limit' => 100]);
            if (! $credit->successful() || $credit->json('has_more') !== false || ! is_array($credit->json('data'))) {
                return 'processing';
            }
            $matching = array_values(array_filter($credit->json('data'), fn ($entry) => data_get($entry, 'metadata.foomake_annual_operation') === $change->id));
            if (count($matching) > 1) {
                return 'processing';
            }
            $note = $matching[0] ?? null;
            if ($note === null) {
                if (! $sendAuthorized || (! $started && (int) $change->expires_at <= now()->timestamp)
                    || isset($sources[$invoice]) || (! $multiple && $change->stripe_credit_note_id !== null)
                    || ! $this->annualCancellationIsIsolated($stripe, $agreement)) {
                    return 'processing';
                }
                if (! $started) {
                    $financials = json_decode($change->financials, true, flags: JSON_THROW_ON_ERROR);
                    if (! $this->verifyBillingChange($agreement, $terms, $financials, (int) $change->proration_at)) {
                        return 'processing';
                    }
                } else {
                    $subscription = $this->fetchChangeSubscription($stripe, $agreement);
                    if (($subscription['latest_invoice'] ?? null) !== $terms['prior_invoice']
                        || data_get($subscription, 'items.data.0.current_period_end') !== $terms['prior_end']
                        || ! $this->unchangedAnnualAllocation($stripe, $agreement, $allocation)) {
                        return 'processing';
                    }
                }
                $query->update(['stripe_credit_note_attempted_at' => now()->timestamp]);
                $key = 'foomake-annual-credit-' . $change->id . ($multiple ? '-' . hash('sha256', $invoice) : '');
                $new = $stripe->withHeader('Idempotency-Key', $key)->post('credit_notes', [
                    'invoice' => $invoice, 'refund_amount' => $amount, 'reason' => 'order_change',
                    'email_type' => 'none', 'metadata' => ['foomake_annual_operation' => $change->id],
                ] + $allocation['credit_detail']);
                if (! $new->successful()) {
                    return 'processing';
                }
                $note = $new->json();
            }
            $noteId = $note['id'] ?? null;
            $refundId = data_get($note, 'refunds.0.refund');
            if (! $this->matchesAnnualCredit($note, $invoice, $agreement, $amount, $allocation['tax'] ?? 0, $allocation['tax_lines'] ?? []) || ($note['status'] ?? null) !== 'issued'
                || data_get($note, 'metadata.foomake_annual_operation') !== $change->id
                || ! is_string($noteId) || ! str_starts_with($noteId, 'cn_') || ! is_string($refundId) || ! str_starts_with($refundId, 're_')
                || count((array) ($note['refunds'] ?? [])) !== 1) {
                return 'processing';
            }
            if (! $multiple) {
                if (($change->stripe_credit_note_id && $change->stripe_credit_note_id !== $noteId)
                    || ($change->stripe_refund_id && $change->stripe_refund_id !== $refundId)) {
                    return 'processing';
                }
                $query->update(['stripe_credit_note_id' => $noteId, 'stripe_refund_id' => $refundId]);
            }
            $source = ['credit_note' => $noteId, 'refund' => $refundId];
            if (isset($sources[$invoice]) && $sources[$invoice] != $source) {
                return 'processing';
            }
            $sources[$invoice] = $source;
            $query->update(['stripe_refund_sources' => json_encode($sources, JSON_THROW_ON_ERROR)]);
            $refund = $stripe->get('refunds/' . rawurlencode($refundId));
            if (! $refund->successful() || $refund->json('id') !== $refundId || $refund->json('payment_intent') !== $allocation['intent']
                || $refund->json('currency') !== $terms['currency'] || $refund->json('amount') !== $amount
                || ! in_array($refund->json('status'), ['succeeded', 'pending', 'requires_action'], true)) {
                return 'processing';
            }
            $started = true;
            $allSettled = $allSettled && $refund->json('status') === 'succeeded';
        }
        if (! $allSettled) {
            return 'processing';
        }
        $subscription = $this->fetchChangeSubscription($stripe, $agreement);
        if (($subscription['status'] ?? null) !== 'canceled') {
            if (! $sendAuthorized || ($subscription['latest_invoice'] ?? null) !== $terms['prior_invoice']
                || data_get($subscription, 'items.data.0.current_period_end') !== $terms['prior_end']
                || ! $this->annualCancellationIsIsolated($stripe, $agreement)) {
                return 'processing';
            }
            $ended = $stripe->delete('subscriptions/' . rawurlencode($terms['subscription']), ['invoice_now' => 'false', 'prorate' => 'false']);
            if (! $ended->successful() || ! $this->matchesChangeSubscription($ended->json(), $agreement)) {
                return 'processing';
            }
            $subscription = $ended->json();
        }
        $endedAt = $subscription['ended_at'] ?? $subscription['canceled_at'] ?? null;
        if (($subscription['status'] ?? null) !== 'canceled' || ! is_int($endedAt) || $endedAt <= 0) {
            return 'processing';
        }
        DB::table('commercial_billing_agreements')->where('id', $agreement->id)->update([
            'paid_through' => min($endedAt, (int) $agreement->paid_through), 'renewal_cutoff_canceled_at' => $endedAt,
            'renewal_payment_pending' => false,
        ]);
        $query->update(['state' => 'succeeded']);

        return 'succeeded';
    }

    /** Recheck the remaining original capture when an earlier allocation has already been issued. */
    private function unchangedAnnualAllocation(PendingRequest $stripe, object $agreement, array $allocation): bool
    {
        $invoice = $stripe->get('invoices/' . rawurlencode($allocation['invoice']));
        if (! $invoice->successful() || $invoice->json('id') !== $allocation['invoice']) {
            return false;
        }
        $this->assertAnnualInvoice($invoice->json(), $agreement);
        $capture = $this->annualRefundCapture($stripe, $agreement, $invoice->json());

        return $capture['intent'] === $allocation['intent'] && $capture['refunded'] === $allocation['prior']
            && $this->verifyAnnualCreditPreview($stripe, $agreement, $allocation);
    }

    /** Screen customer-wide collection side effects before refunding and canceling. */
    private function annualCancellationIsIsolated(PendingRequest $stripe, object $agreement): bool
    {
        $customer = $agreement->stripe_customer_id;
        if (Tenant::query()->where('billing_provider_customer_id', $customer)->exists()
            || DB::table('commercial_billing_agreements')->where('stripe_customer_id', $customer)
                ->where('id', '!=', $agreement->id)->exists()) {
            return false;
        }
        $subscriptions = $stripe->get('subscriptions', ['customer' => $customer, 'status' => 'all', 'limit' => 2]);
        $invoices = $stripe->get('invoices', ['customer' => $customer, 'status' => 'open', 'limit' => 1]);

        return $subscriptions->successful() && $subscriptions->json('has_more') === false && count((array) $subscriptions->json('data')) === 1
            && $subscriptions->json('data.0.id') === $agreement->stripe_subscription_id
            && $subscriptions->json('data.0.customer') === $customer && $subscriptions->json('data.0.livemode') === self::liveMode()
            && $invoices->successful() && $invoices->json('has_more') === false && $invoices->json('data') === [];
    }

    /** Show a merchant action only when Stripe identifies a declined or interactive payment. */
    private function changePaymentState(PendingRequest $stripe, string $invoiceId, string $customer): string
    {
        $payments = $stripe->get('invoice_payments', ['invoice' => $invoiceId, 'status' => 'open',
            'limit' => 2, 'expand' => ['data.payment.payment_intent']]);
        $intent = $payments->json('data.0.payment.payment_intent');
        if ($payments->successful() && $payments->json('has_more') === false && count((array) $payments->json('data')) === 1
            && $payments->json('data.0.invoice') === $invoiceId && $payments->json('data.0.livemode') === self::liveMode()
            && is_array($intent) && ($intent['livemode'] ?? null) === self::liveMode() && ($intent['customer'] ?? null) === $customer
            && in_array($intent['status'] ?? null, ['requires_action', 'requires_payment_method'], true)) {
            return 'action_required';
        }

        return 'processing';
    }

    /**
     * Confirm a Stripe schedule separately from reconciling its eventual renewal payment.
     *
     * @param array<string,mixed> $terms
     */
    private function advanceScheduledChange(
        PendingRequest $stripe,
        Builder $query,
        object $agreement,
        object $change,
        array $terms,
        bool $sendAuthorized
    ): string {
        $boundary = $terms['alignment_at'] ?? $terms['prior_end'];
        $alignment = isset($terms['alignment_at']);
        if ($change->state === 'scheduled') {
            if (now()->timestamp >= $boundary) {
                $current = $this->fetchChangeSubscription($stripe, $agreement);
                $latest = $current['latest_invoice'] ?? null;
                if (is_string($latest) && str_starts_with($latest, 'in_') && $latest !== $terms['prior_invoice']) {
                    $invoice = $stripe->get('invoices/' . rawurlencode($latest));
                    if ($alignment) {
                        return $this->reconcileRenewalAlignment($stripe, $query, $agreement, $terms, $current, $invoice->successful() ? $invoice->json() : null);
                    }
                    if ($invoice->successful() && $invoice->json('status') === 'paid') {
                        $this->applyPaidInvoice($invoice->json(), $agreement->id);
                    }
                }
                if ($alignment) {
                    return 'processing';
                }
            }

            return 'succeeded';
        }
        if (! $sendAuthorized || now()->timestamp >= (int) $change->expires_at) {
            return 'processing';
        }
        $scheduleId = $change->stripe_schedule_id;
        if (! $alignment && $terms['quantity'] < (int) $agreement->quantity
            && self::seatAllocations($agreement)->where('site.environment', '!=', 'production')
                ->lockForUpdate()->pluck('site.id')->count() > $terms['quantity'] * 10) {
            $query->update(['state' => 'failed']);

            return 'failed';
        }
        if ($scheduleId === null) {
            $schedule = $stripe->withHeader('Idempotency-Key', 'foomake-schedule-create-' . $change->id)
                ->post('subscription_schedules', ['from_subscription' => $terms['subscription']]);
            $scheduleId = $schedule->json('id');
            if (! $schedule->successful() || ! is_string($scheduleId) || ! str_starts_with($scheduleId, 'sub_sched_')
                || ! $this->matchesBillingSchedule($schedule->json(), $terms)
                || $schedule->json('current_phase.start_date') !== $terms['prior_start']
                || $schedule->json('current_phase.end_date') !== $terms['prior_end']) {
                return 'processing';
            }
            $query->update(['stripe_schedule_id' => $scheduleId]);
        }
        $proration = $alignment ? 'always_invoice' : 'none';
        $nextPhase = ['start_date' => $boundary, 'duration' => ['interval' => $terms['interval'], 'interval_count' => 1],
            'proration_behavior' => $proration, 'items' => [['price' => $terms['price'], 'quantity' => $terms['quantity']]]];
        if ($alignment) {
            $nextPhase['billing_cycle_anchor'] = 'phase_start';
        }
        $schedule = $stripe->withHeader('Idempotency-Key', 'foomake-schedule-terms-' . $change->id)
            ->post('subscription_schedules/' . rawurlencode($scheduleId), [
                'end_behavior' => 'release', 'proration_behavior' => 'none',
                'default_settings' => ['automatic_tax' => ['enabled' => $terms['automatic_tax'] ? 'true' : 'false']],
                'phases' => [
                    ['start_date' => $terms['prior_start'], 'end_date' => $boundary,
                        'items' => [['price' => $terms['prior_price'], 'quantity' => $terms['prior_quantity']]]],
                    $nextPhase,
                ],
            ]);
        if (! $schedule->successful() || $schedule->json('id') !== $scheduleId || ! $this->matchesBillingSchedule($schedule->json(), $terms)
            || $schedule->json('end_behavior') !== 'release' || $schedule->json('phases.0.start_date') !== $terms['prior_start']
            || $schedule->json('phases.0.end_date') !== $boundary || $schedule->json('phases.1.start_date') !== $boundary
            || $schedule->json('phases.0.items.0.price') !== $terms['prior_price'] || $schedule->json('phases.0.items.0.quantity') !== $terms['prior_quantity']
            || $schedule->json('phases.1.items.0.price') !== $terms['price'] || $schedule->json('phases.1.items.0.quantity') !== $terms['quantity']
            || $schedule->json('phases.1.proration_behavior') !== $proration
            || ($alignment && $schedule->json('phases.1.billing_cycle_anchor') !== 'phase_start')) {
            return 'processing';
        }
        $query->update(['state' => 'scheduled', 'effective_at' => $boundary]);

        return 'succeeded';
    }

    /** Project a phase-anchor change only from the exact paid Stripe invoice and unchanged product terms. */
    private function reconcileRenewalAlignment(
        PendingRequest $stripe,
        Builder $query,
        object $agreement,
        array $terms,
        array $subscription,
        mixed $invoice
    ): string {
        $debit = is_array($invoice) ? $this->alignmentInvoiceDebit($invoice, $agreement, $terms) : null;
        if (! $debit || $invoice['id'] !== ($subscription['latest_invoice'] ?? null)
            || (int) $agreement->paid_through !== $terms['prior_end']
            || ($agreement->renewal_failure_invoice_id !== null && $agreement->renewal_failure_invoice_id !== $invoice['id'])) {
            return 'processing';
        }
        $canceled = ($subscription['status'] ?? null) === 'canceled';
        if (! $canceled) {
            $item = data_get($subscription, 'items.data.0');
            if (($subscription['billing_cycle_anchor'] ?? null) !== $terms['alignment_at']
                || ! $this->matchesChangeItem($item, $terms['price'], $terms['quantity'], $terms['interval'], $terms['currency'])
                || $item['id'] !== $terms['item'] || ($item['current_period_start'] ?? null) !== $terms['alignment_at']
                || ($item['current_period_end'] ?? null) !== $debit['period']['end']) {
                return 'processing';
            }
        }
        if (! $canceled && ($invoice['status'] ?? null) === 'open') {
            return $this->changePaymentState($stripe, $invoice['id'], $terms['customer']);
        }
        if (($invoice['status'] ?? null) !== 'paid' || ($invoice['paid_out_of_band'] ?? false) !== false
            || ($invoice['amount_remaining'] ?? 0) !== 0 || ($invoice['amount_paid'] ?? null) !== $terms['alignment_invoice']['amount_due']
            || (! $canceled && ($subscription['status'] ?? null) !== 'active')) {
            return 'processing';
        }
        $recovery = [];
        if ($agreement->renewal_failure_invoice_id !== null) {
            $recovery = $this->renewalRecovery($stripe, $agreement, $invoice);
            if ($recovery === null) {
                return 'failed';
            }
        } elseif ($canceled || $agreement->renewal_cutoff_canceled_at !== null) {
            return 'processing';
        }
        DB::table('commercial_billing_agreements')->where('id', $agreement->id)->update([
            'last_paid_invoice_id' => $invoice['id'], 'paid_through' => $debit['period']['end'],
        ] + $recovery);
        $query->update(['state' => 'succeeded', 'stripe_invoice_id' => $invoice['id']]);

        return 'succeeded';
    }

    /** Match an authorized alignment and retain the source operation for later provider callbacks. */
    private function renewalAlignmentChange(string $agreementId, string $invoiceId): ?object
    {
        $changes = DB::table('iq_billing_changes')->where('agreement_id', $agreementId)->whereNotNull('stripe_schedule_id');
        $change = (clone $changes)->where('stripe_invoice_id', $invoiceId)->first()
            ?? $changes->where('state', 'scheduled')->whereNull('stripe_invoice_id')->first();
        if (! $change) {
            return null;
        }
        $terms = json_decode($change->terms, true, flags: JSON_THROW_ON_ERROR);
        if (! isset($terms['alignment_at'])) {
            return null;
        }
        $change->alignment_terms = $terms;

        return $change;
    }

    /** Verify ownership, financial preview and the exact positive line for an independent alignment invoice. */
    private function alignmentInvoiceDebit(array $invoice, object $agreement, array $terms): ?array
    {
        $invoiceId = $invoice['id'] ?? null;
        if (! is_string($invoiceId) || ! str_starts_with($invoiceId, 'in_') || $invoiceId === $terms['prior_invoice']
            || ($invoice['livemode'] ?? null) !== self::liveMode() || ($invoice['customer'] ?? null) !== $agreement->stripe_customer_id
            || ($invoice['currency'] ?? null) !== $agreement->currency
            || (data_get($invoice, 'parent.subscription_details.subscription') ?? ($invoice['subscription'] ?? null)) !== $agreement->stripe_subscription_id
            || $agreement->stripe_subscription_id !== $terms['subscription'] || ($invoice['billing_reason'] ?? null) !== 'subscription_update'
            || $this->alignmentInvoiceAmounts($invoice, $agreement) != $terms['alignment_invoice']) {
            return null;
        }
        $debit = array_values(array_filter($invoice['lines']['data'], static fn (array $line): bool => $line['amount'] > 0));
        $end = data_get($debit, '0.period.end');

        return count($debit) === 1 && data_get($debit[0], 'period.start') === $terms['alignment_at']
            && is_int($end) && $end > $terms['prior_end']
            && (data_get($debit[0], 'pricing.price_details.price') ?? data_get($debit[0], 'price.id')) === $terms['price']
            && ($debit[0]['quantity'] ?? null) === $terms['quantity'] ? $debit[0] : null;
    }

    /** Scope both Stripe schedule requests to the original subscription. */
    private function matchesBillingSchedule(mixed $schedule, array $terms): bool
    {
        return is_array($schedule) && ($schedule['livemode'] ?? null) === self::liveMode() && ($schedule['status'] ?? null) === 'active'
            && ($schedule['customer'] ?? null) === $terms['customer'] && ($schedule['subscription'] ?? null) === $terms['subscription'];
    }

    /**
     * Match the approved downgrade against exact Stripe terms before handling the new cycle invoice.
     *
     * @param array<string,mixed> $invoice
     */
    private function projectScheduledTerms(PendingRequest $stripe, object $agreement, array $invoice): ?string
    {
        $subscription = data_get($invoice, 'parent.subscription_details.subscription') ?? ($invoice['subscription'] ?? null);
        if (($invoice['livemode'] ?? null) !== self::liveMode()
            || ! in_array($invoice['billing_reason'] ?? null, ['subscription_cycle', 'subscription_update'], true)
            || $subscription !== $agreement->stripe_subscription_id || ($invoice['customer'] ?? null) !== $agreement->stripe_customer_id) {
            return null;
        }
        $change = DB::table('iq_billing_changes')->where('agreement_id', $agreement->id)->where('state', 'scheduled')->first();
        if (! $change) {
            return null;
        }
        $terms = json_decode($change->terms, true, flags: JSON_THROW_ON_ERROR);
        if (isset($terms['alignment_at']) || now()->timestamp < $terms['prior_end']
            || ! is_string($invoice['id'] ?? null) || ! str_starts_with($invoice['id'], 'in_')) {
            return null;
        }
        $line = data_get($invoice, 'lines.data.0');
        if (($change->stripe_invoice_id !== null && $change->stripe_invoice_id !== ($invoice['id'] ?? null))
            || ($invoice['billing_reason'] === 'subscription_update' && $terms['prior_interval'] === $terms['interval'])
            || ($invoice['currency'] ?? null) !== $terms['currency'] || data_get($invoice, 'lines.has_more') !== false
            || count((array) data_get($invoice, 'lines.data')) !== 1 || data_get($line, 'currency') !== $terms['currency']
            || (data_get($line, 'pricing.price_details.price') ?? data_get($line, 'price.id')) !== $terms['price']
            || data_get($line, 'quantity') !== $terms['quantity'] || data_get($line, 'period.start') !== $terms['prior_end']
            || (int) $agreement->paid_through !== $terms['prior_end']) {
            return null;
        }
        $current = $this->fetchChangeSubscription($stripe, $agreement);
        $item = data_get($current, 'items.data.0');
        if (($current['latest_invoice'] ?? null) !== ($invoice['id'] ?? null)
            || ! $this->matchesChangeItem($item, $terms['price'], $terms['quantity'], $terms['interval'], $terms['currency'])
            || data_get($item, 'current_period_end') !== data_get($line, 'period.end')) {
            return null;
        }
        if ((int) $agreement->quantity > $terms['quantity']) {
            $this->applySeatReduction($agreement, $change, $terms['quantity'], $terms['prior_end']);
        }
        DB::table('commercial_billing_agreements')->where('id', $agreement->id)
            ->update(['quantity' => $terms['quantity'], 'price_id' => $terms['price'], 'interval' => $terms['interval']]);
        $agreement->quantity = $terms['quantity'];
        $agreement->price_id = $terms['price'];
        $agreement->interval = $terms['interval'];

        return $change->id;
    }

    /** Retrieve a subscription without accepting an ID supplied by the customer. */
    private function fetchChangeSubscription(PendingRequest $stripe, object $agreement): array
    {
        $reply = $stripe->get('subscriptions/' . rawurlencode($agreement->stripe_subscription_id));
        if (! $reply->successful() || ! $this->matchesChangeSubscription($reply->json(), $agreement)) {
            throw new RuntimeException('Stripe subscription ownership could not be verified.');
        }

        return $reply->json();
    }

    /** Check merchant agreement metadata and the provider customer and mode. */
    private function matchesChangeSubscription(mixed $subscription, object $agreement): bool
    {
        return is_array($subscription) && ($subscription['id'] ?? null) === $agreement->stripe_subscription_id
            && ($subscription['livemode'] ?? null) === self::liveMode() && ($subscription['customer'] ?? null) === $agreement->stripe_customer_id
            && data_get($subscription, 'metadata.' . self::AGREEMENT_METADATA) === $agreement->id
            && data_get($subscription, 'items.has_more') === false && count((array) data_get($subscription, 'items.data')) === 1;
    }

    /** Verify the single recurring subscription item's exact provider terms. */
    private function matchesChangeItem(mixed $item, string $price, int $quantity, string $interval, string $currency): bool
    {
        return is_array($item) && is_string($item['id'] ?? null) && str_starts_with($item['id'], 'si_')
            && ($item['quantity'] ?? null) === $quantity && data_get($item, 'price.id') === $price
            && data_get($item, 'price.recurring.interval') === $interval && data_get($item, 'price.currency') === $currency;
    }

    /**
     * Build identical changed items and proration settings for the preview and charge.
     *
     * @param array<string,mixed> $terms
     * @return array<string,mixed>
     */
    private function stripeChangeTerms(array $terms, int $prorationAt): array
    {
        return ['items' => [['id' => $terms['item'], 'price' => $terms['price'], 'quantity' => $terms['quantity']]],
            'proration_date' => $prorationAt, 'proration_behavior' => 'always_invoice'];
    }

    /**
     * Read the provider's charge including credits and tax for the fixed proration time.
     *
     * @param array<string,mixed> $terms
     * @return array<string,int>
     */
    private function providerChangePreview(PendingRequest $stripe, array $terms, int $prorationAt): array
    {
        $preview = $stripe->post('invoices/create_preview', ['subscription' => $terms['subscription'],
            'subscription_details' => $this->stripeChangeTerms($terms, $prorationAt)]);
        if (! $preview->successful() || $preview->json('livemode') !== self::liveMode() || $preview->json('customer') !== $terms['customer']
            || $preview->json('currency') !== $terms['currency'] || ! is_int($preview->json('amount_due'))
            || $preview->json('amount_due') <= 0) {
            throw new RuntimeException('Stripe could not produce a positive, fully scoped charge preview.');
        }

        return $this->invoiceAmounts($preview->json());
    }

    /**
     * Compare actual invoice minor units with the merchant's exact preview.
     *
     * @param array<string,mixed> $invoice
     * @return array<string,int>
     */
    private function invoiceAmounts(array $invoice): array
    {
        $lines = data_get($invoice, 'lines.data');
        if (data_get($invoice, 'lines.has_more') !== false || ! is_array($lines) || $lines === []
            || ! is_int($invoice['total'] ?? null) || ! is_int($invoice['amount_due'] ?? null)) {
            throw new RuntimeException('Stripe did not report complete invoice amounts.');
        }
        $base = $credit = 0;
        foreach ($lines as $line) {
            $amount = $line['amount'] ?? null;
            if (! is_int($amount) || ($line['currency'] ?? null) !== $invoice['currency']) {
                throw new RuntimeException('Stripe reported an invalid proration line.');
            }
            $base += max($amount, 0);
            $credit += max(-$amount, 0);
        }

        return ['amount_due' => $invoice['amount_due'], 'base_amount' => $base, 'unused_time_credit' => $credit,
            'discount_amount' => (int) array_sum(array_column($invoice['total_discount_amounts'] ?? [], 'amount')),
            'tax_amount' => (int) array_sum(array_column($invoice['total_taxes'] ?? [], 'amount')), 'total' => $invoice['total']];
    }

    /**
     * Merge Stripe invoice pages across current and archived commercial subscriptions without exposing MRP invoices.
     *
     * @return array{items:list<array<string,mixed>>,next_cursor?:string}
     */
    public function invoiceHistory(int $tenant, int $actor, int $limit, ?string $cursor): array
    {
        $stripe = $this->stripe()->withHeader('Stripe-Version', '2025-06-30.basil');
        $sources = DB::table('commercial_billing_agreements')->where('tenant_id', $tenant)->whereNotNull('stripe_subscription_id')
            ->whereNotNull('stripe_customer_id')
            ->select('id as agreement', 'stripe_subscription_id as subscription', 'stripe_customer_id as customer')
            ->unionAll(DB::table('commercial_cutoff_subscriptions as historic')
                ->join('commercial_billing_agreements as agreements', 'agreements.id', '=', 'historic.agreement_id')
                ->where('agreements.tenant_id', $tenant)
                ->select('agreements.id as agreement', 'historic.subscription_id as subscription', 'historic.customer_id as customer'))
            ->orderBy('subscription')->get()->keyBy('subscription');
        $indices = $sources->keys()->all();
        $snapshot = hash('sha256', json_encode($sources, JSON_THROW_ON_ERROR));
        $positions = array_fill(0, count($indices), null);
        if ($cursor !== null) {
            try {
                $page = json_decode(Crypt::decryptString($cursor), true, flags: JSON_THROW_ON_ERROR);
            } catch (DecryptException | JsonException) {
                throw new InvalidArgumentException('Invalid commercial invoice cursor.');
            }
            if (($page['tenant'] ?? null) !== $tenant || ($page['actor'] ?? null) !== $actor || ($page['sources'] ?? null) !== $snapshot
                || ($page['expires_at'] ?? 0) <= now()->timestamp || ! is_array($page['positions'] ?? null)
                || count($page['positions']) !== count($indices)) {
                throw new InvalidArgumentException('Stale commercial invoice cursor.');
            }
            $positions = $page['positions'];
        }
        $buffer = [];
        $remaining = [];
        foreach ($indices as $index => $subscription) {
            if ($positions[$index] === false) {
                continue;
            }
            $parameters = ['subscription' => $subscription, 'customer' => $sources[$subscription]->customer, 'limit' => min(100, $limit + 1)];
            if (is_string($positions[$index])) {
                $parameters['starting_after'] = $positions[$index];
            }
            $invoices = $stripe->get('invoices', $parameters);
            $rows = $invoices->json('data');
            $hasMore = $invoices->json('has_more');
            if (! $invoices->successful() || ! is_array($rows) || ! is_bool($hasMore) || ($rows === [] && $hasMore)) {
                throw new RuntimeException('Stripe invoice history was incomplete.');
            }
            $remaining[$index] = count($rows);
            if ($rows === []) {
                $positions[$index] = false;
            }
            foreach ($rows as $order => $row) {
                $id = $row['id'] ?? null;
                if (! is_string($id) || ! str_starts_with($id, 'in_') || ! is_int($row['created'] ?? null)
                    || ($row['livemode'] ?? null) !== self::liveMode() || ($row['customer'] ?? null) !== $sources[$subscription]->customer
                    || (data_get($row, 'parent.subscription_details.subscription') ?? ($row['subscription'] ?? null)) !== $subscription) {
                    throw new RuntimeException('An unexpected Stripe invoice crossed the commercial boundary.');
                }
                $buffer[] = ['source' => $index, 'order' => $order, 'more' => $hasMore, 'row' => $row];
            }
        }
        usort($buffer, static fn ($a, $b): int => ($b['row']['created'] <=> $a['row']['created'])
            ?: ($a['source'] <=> $b['source']) ?: ($a['order'] <=> $b['order']));
        $items = [];
        foreach ($buffer as $entry) {
            $index = $entry['source'];
            $row = $entry['row'];
            $remaining[$index]--;
            $positions[$index] = $remaining[$index] > 0 || $entry['more'] ? $row['id'] : false;
            if (($row['status'] ?? null) !== 'draft' && in_array($row['currency'] ?? null, ['cad', 'usd'], true)
                && is_int($row['total'] ?? null) && $row['total'] >= 0) {
                $items[] = $this->invoiceDocument($row, $sources[$indices[$index]]->agreement);
                if (count($items) === $limit) {
                    break;
                }
            }
            // An unseen item from this Stripe source may precede any remaining buffered item.
            if ($remaining[$index] === 0 && $entry['more']) {
                break;
            }
        }
        $result = ['items' => $items];
        if (in_array(null, $positions, true) || array_filter($positions, 'is_string')) {
            $result['next_cursor'] = Crypt::encryptString(json_encode([
                'tenant' => $tenant, 'actor' => $actor, 'sources' => $snapshot, 'positions' => $positions,
                'expires_at' => now()->timestamp + 900,
            ], JSON_THROW_ON_ERROR));
        }

        return $result;
    }

    /** Expose only the invoice's safe hosted Stripe destination and scoped public fields. */
    private function invoiceDocument(array $invoice, string $agreement): array
    {
        $document = [
            'id' => hash('sha256', 'commercial-invoice:' . $invoice['id']), 'subscription_ids' => [$agreement],
            'kind' => 'invoice', 'currency' => strtoupper($invoice['currency']), 'total' => $invoice['total'],
            'recorded_at' => CarbonImmutable::createFromTimestampUTC($invoice['created'])->toIso8601String(),
        ];
        $url = $invoice['hosted_invoice_url'] ?? null;
        if (is_string($url) && strlen($url) <= 2048 && str_starts_with($url, 'https://invoice.stripe.com/i/')
            && parse_url($url, PHP_URL_HOST) === 'invoice.stripe.com') {
            $document['hosted_url'] = $url;
        }

        return $document;
    }

    /** Schedule nonrenewal for the linked test subscription and retain paid access. */
    public function stopRenewal(Tenant $tenant): void
    {
        $stripe = $this->stripe();
        $agreement = DB::table('commercial_billing_agreements')->where('tenant_id', $tenant->id)
            ->where('product_id', 'foomake-referrals-pro')->whereNotNull('stripe_subscription_id')->firstOrFail();
        $subscription = $stripe->withHeader('Idempotency-Key', 'foomake-commercial-nonrenewal-' . $agreement->id)
            ->post('subscriptions/' . rawurlencode($agreement->stripe_subscription_id), ['cancel_at_period_end' => 'true']);
        if (! $subscription->successful() || $subscription->json('livemode') !== self::liveMode()
            || $subscription->json('id') !== $agreement->stripe_subscription_id
            || $subscription->json('customer') !== $agreement->stripe_customer_id
            || $subscription->json('cancel_at_period_end') !== true) {
            throw new RuntimeException('Stripe did not confirm test subscription nonrenewal.');
        }
        DB::table('commercial_billing_agreements')->where('id', $agreement->id)->update(['cancel_at_period_end' => true]);
    }

    /** Project provider-confirmed paid-through cancellation without changing settled terms. */
    public function reconcileLiveNonrenewal(string $agreementId, string $subscriptionId): void
    {
        $query = DB::table('commercial_billing_agreements')->where('id', $agreementId)
            ->where('stripe_subscription_id', $subscriptionId)->whereNotNull('price_schedule')->whereNotNull('paid_through');
        DB::transaction(function () use ($query, $agreementId, $subscriptionId): void {
            $agreement = $query->lockForUpdate()->first();
            if (! $agreement || $agreement->renewal_cutoff_canceled_at !== null) {
                return;
            }
            $reply = $this->stripe()->get('subscriptions/' . rawurlencode($subscriptionId));
            if (! $reply->successful() || $reply->json('livemode') !== true || $reply->json('id') !== $subscriptionId
                || $reply->json('metadata.' . self::AGREEMENT_METADATA) !== $agreementId
                || $reply->json('customer') !== $agreement->stripe_customer_id) {
                throw new RuntimeException('Stripe could not verify the commercial subscription.');
            }
            $end = $reply->json('ended_at');
            $paidThrough = (int) $agreement->paid_through;
            if ($reply->json('status') === 'canceled' && is_int($end) && $end >= $paidThrough && $end <= now()->timestamp
                && $agreement->renewal_failure_invoice_id === null) {
                $query->update(['cancel_at_period_end' => true, 'renewal_cutoff_canceled_at' => $end, 'renewal_payment_pending' => false]);
            } elseif ($reply->json('status') === 'active' && is_bool($reply->json('cancel_at_period_end'))
                && ($reply->json('cancel_at') === null || $reply->json('cancel_at') === $paidThrough)) {
                $query->update(['cancel_at_period_end' => $reply->json('cancel_at_period_end')]);
            }
        }, 3);
    }

    /** Open the restricted test portal for the tenant's reconciled Stripe customer. */
    public function openPortal(Tenant $tenant, ?string $idempotency = null): string
    {
        $stripe = $this->stripe();
        $configuration = (string) config(self::liveMode() ? 'services.stripe.commercial_live_portal' : 'services.stripe.commercial_test_portal');
        if (self::liveMode() && $configuration === '') {
            try {
                $configuration = (string) app(ReferralsProLaunchCatalog::class)->livePortalId();
            } catch (DomainException $exception) {
                throw new RuntimeException($exception->getMessage(), previous: $exception);
            }
        }
        if (! str_starts_with($configuration, 'bpc_')) {
            throw new RuntimeException('Commercial Stripe test portal is not configured.');
        }
        if (self::liveMode()) {
            $settings = $stripe->get('billing_portal/configurations/' . rawurlencode($configuration));
            $canCancel = $settings->json('features.subscription_cancel.enabled');
            if (! $settings->successful() || $settings->json('livemode') !== true || $settings->json('active') !== true
                || $settings->json('features.subscription_update.enabled') !== false
                || ($canCancel !== false && ($canCancel !== true
                    || $settings->json('features.subscription_cancel.mode') !== 'at_period_end'
                    || $settings->json('features.subscription_cancel.proration_behavior') !== 'none'))) {
                throw new RuntimeException('The production billing portal permits unapproved subscription changes.');
            }
        }
        $agreement = DB::table('commercial_billing_agreements')->where('tenant_id', $tenant->id)
            ->where('product_id', 'foomake-referrals-pro')->whereNotNull('stripe_customer_id')->firstOrFail();
        if (Tenant::query()->where('billing_provider_customer_id', $agreement->stripe_customer_id)->exists()
            || DB::table('commercial_billing_agreements')->where('stripe_customer_id', $agreement->stripe_customer_id)
                ->where('tenant_id', '!=', $tenant->id)->exists()) {
            throw new RuntimeException('Commercial portal customer is shared.');
        }
        $request = $idempotency === null ? $stripe : $stripe->withHeader('Idempotency-Key', 'foomake-commercial-portal-' . $idempotency);
        $portal = $request->post('billing_portal/sessions', [
            'configuration' => $configuration,
            'customer' => $agreement->stripe_customer_id,
            'return_url' => $this->billingReturnUrl(),
        ]);
        $url = $portal->json('url');
        if (! $portal->successful() || $portal->json('livemode') !== self::liveMode()
            || $portal->json('customer') !== $agreement->stripe_customer_id || ! is_string($url)
            || parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_HOST) !== 'billing.stripe.com') {
            throw new RuntimeException('Stripe did not return a verified test portal session.');
        }

        return $url;
    }

    /** Use the configured publisher base URL for navigation from provider-hosted pages. */
    private function billingReturnUrl(): string
    {
        return rtrim((string) config('app.url'), '/') . route('admin.index', ['tab' => 'billing'], absolute: false);
    }

    /** Use only the configured Stripe mode and existing account credentials. */
    private function stripe(): PendingRequest
    {
        $key = (string) config('services.stripe.secret');
        if (! self::enabled()) {
            throw new RuntimeException('Commercial Stripe is unavailable in this runtime.');
        }

        return Http::baseUrl('https://api.stripe.com/v1/')->withToken($key)->asForm()
            ->acceptJson()->withoutRedirecting()->timeout(15);
    }
}
