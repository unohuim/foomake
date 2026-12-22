<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Support\Billing\CommercialStripeBilling;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config([
        'services.stripe.secret' => 'sk_test_fixture',
        'services.stripe.webhook_secret' => 'whsec_test',
        'services.stripe.commercial_test_prices' => '{"cad":{"month":"price_fixture"}}',
        'services.stripe.commercial_test_portal' => 'bpc_fixture',
        'app.url' => 'https://publisher.example.test',
    ]);
    app('url')->setRequest(\Illuminate\Http\Request::create('http://internal-site-bridge.test'));
});

it('reserves one checkout and keeps product access pending until a matching payment settles', function (): void {
    $tenant = Tenant::factory()->create(['trial_ends_at' => null]);
    Http::fake([
        'api.stripe.com/v1/checkout/sessions' => Http::response([
            'id' => 'cs_test_fixture', 'livemode' => false, 'url' => 'https://checkout.stripe.com/fixture',
        ]),
        'api.stripe.com/v1/checkout/sessions/cs_test_fixture' => Http::response([
            'subscription' => 'sub_fixture', 'customer' => 'cus_fixture', 'livemode' => false,
            'invoice' => 'in_evt_paid', 'status' => 'complete', 'payment_status' => 'paid',
        ]),
    ]);
    $billing = app(CommercialStripeBilling::class);
    $checkout = $billing->start($tenant, 'cad', 'month', 3);
    expect($billing->start($tenant, 'cad', 'month', 3))->toBe($checkout);
    $agreement = DB::table('commercial_billing_agreements')->sole();
    expect($agreement->paid_through)->toBeNull();

    $pay = function (string $id, int $quantity, int $end, bool $livemode = false) use ($agreement): void {
        $body = json_encode([
            'id' => $id, 'type' => 'invoice.payment_succeeded', 'created' => now()->timestamp, 'livemode' => $livemode,
            'data' => ['object' => [
                'id' => 'in_'.$id, 'livemode' => $livemode, 'status' => 'paid', 'amount_paid' => 3700, 'currency' => 'cad',
                'billing_reason' => $id === 'evt_paid' ? 'subscription_update' : 'subscription_cycle',
                'customer' => 'cus_fixture',
                'parent' => ['subscription_details' => [
                    'subscription' => 'sub_fixture',
                    'metadata' => ['foomake_commercial_agreement' => $agreement->id],
                ]],
                'lines' => ['has_more' => false, 'data' => [[
                    'currency' => 'cad', 'quantity' => $quantity, 'amount' => 3700,
                    'pricing' => ['price_details' => ['price' => 'price_fixture']],
                    'period' => ['start' => $end - 2_000_000, 'end' => $end],
                ]]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $time = now()->timestamp;
        $signature = hash_hmac('sha256', $time.'.'.$body, 'whsec_test');
        $this->call('POST', '/billing/stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t=$time,v1=$signature",
        ], $body)->assertOk();
    };
    $end = now()->addMonth()->timestamp;
    $pay('evt_mismatch', 2, $end);
    expect(DB::table('commercial_billing_agreements')->sole()->paid_through)->toBeNull();
    $pay('evt_paid', 3, $end);
    $pay('evt_paid', 3, $end);
    $pay('evt_old', 3, $end - 10);
    $renewalEnd = $end + 2_000_000;
    $pay('evt_live', 3, $renewalEnd, true);
    expect((int) DB::table('commercial_billing_agreements')->sole()->paid_through)->toBe($end)
        ->and($tenant->fresh()->billing_provider_subscription_id)->toBeNull();

    $pay('evt_renewal', 3, $renewalEnd);
    expect((int) DB::table('commercial_billing_agreements')->sole()->paid_through)->toBe($renewalEnd);
    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/checkout/sessions')
        && $request['success_url'] === 'https://publisher.example.test/admin?tab=billing'
        && $request['cancel_url'] === $request['success_url']);
});

it('refuses commercial test checkout with live-mode credentials', function (): void {
    config(['services.stripe.secret' => 'sk_live_fixture']);
    Http::fake();
    expect(fn () => app(CommercialStripeBilling::class)->start(Tenant::factory()->create(), 'cad', 'month', 1))
        ->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

it('quotes every site at the launch volume rate and stops self-serve billing above 24 sites', function (): void {
    $tenant = Tenant::factory()->create();
    Http::fake([
        'api.stripe.com/v1/prices/price_fixture*' => Http::response([
            'id' => 'price_fixture', 'livemode' => false, 'active' => true, 'currency' => 'cad',
            'recurring' => ['interval' => 'month'], 'tiers_mode' => 'volume',
            'tiers' => [
                ['up_to' => 1, 'unit_amount' => 1500],
                ['up_to' => 4, 'unit_amount' => 1300],
                ['up_to' => 9, 'unit_amount' => 1100],
                ['up_to' => null, 'unit_amount' => 900],
            ],
        ]),
    ]);
    $billing = app(CommercialStripeBilling::class);
    expect($billing->quote('cad', 'month', 9)['amount'])->toBe(9900)
        ->and($billing->quote('cad', 'month', 10)['amount'])->toBe(9000)
        ->and($billing->quote('cad', 'month', 24)['amount'])->toBe(21600);
    expect($billing->testPriceTiers('cad', 'month')[3]['maximum_sites'])->toBe(24);
    expect(fn () => $billing->quote('cad', 'month', 25))->toThrow(RuntimeException::class);
    expect(fn () => $billing->start($tenant, 'cad', 'month', 25))->toThrow(RuntimeException::class);
    expect(fn () => $billing->previewBillingChange((object) [], 25, 'month', now()->timestamp))
        ->toThrow(RuntimeException::class);
    Http::assertSentCount(4);
    $this->assertDatabaseCount('commercial_billing_agreements', 0);
});

it('opens the configured recovery portal and schedules nonrenewal without removing paid-through access', function (): void {
    $tenant = Tenant::factory()->create();
    $end = now()->addMonth()->timestamp;
    DB::table('commercial_billing_agreements')->insert([
        'id' => 'aa40ee74-359b-4982-8165-649a5c57860b',
        'tenant_id' => $tenant->id, 'product_id' => 'foomake-referrals-pro',
        'price_id' => 'price_fixture', 'currency' => 'cad', 'interval' => 'month', 'quantity' => 3,
        'stripe_subscription_id' => 'sub_fixture', 'stripe_customer_id' => 'cus_fixture', 'paid_through' => $end,
    ]);
    Http::fake([
        'api.stripe.com/v1/billing_portal/sessions' => Http::response([
            'livemode' => false, 'customer' => 'cus_fixture', 'url' => 'https://billing.stripe.com/fixture',
        ]),
        'api.stripe.com/v1/subscriptions/sub_fixture' => Http::response([
            'livemode' => false, 'id' => 'sub_fixture', 'customer' => 'cus_fixture', 'cancel_at_period_end' => true,
        ]),
    ]);
    $billing = app(CommercialStripeBilling::class);
    expect($billing->openPortal($tenant))->toBe('https://billing.stripe.com/fixture');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/billing_portal/sessions')
        && $request['configuration'] === 'bpc_fixture' && $request['customer'] === 'cus_fixture'
        && $request['return_url'] === 'https://publisher.example.test/admin?tab=billing');
    $billing->stopRenewal($tenant);
    expect((int) DB::table('commercial_billing_agreements')->sole()->paid_through)->toBe($end)
        ->and((bool) DB::table('commercial_billing_agreements')->sole()->cancel_at_period_end)->toBeTrue();
});

it('records only an existing commercial renewal failure and clears it after verified recovery', function (): void {
    $this->freezeTime();
    $tenant = Tenant::factory()->create();
    $agreement = 'aa40ee74-359b-4982-8165-649a5c57860b';
    $oldEnd = now()->timestamp - 3600;
    $end = $oldEnd + 30 * 86400;
    DB::table('commercial_billing_agreements')->insert([
        'id' => $agreement, 'tenant_id' => $tenant->id, 'product_id' => 'foomake-referrals-pro',
        'price_id' => 'price_fixture', 'currency' => 'cad', 'interval' => 'month', 'quantity' => 3,
        'stripe_subscription_id' => 'sub_fixture', 'stripe_customer_id' => 'cus_fixture', 'paid_through' => $oldEnd,
    ]);
    $invoice = [
        'id' => 'in_renewal', 'livemode' => false, 'status' => 'open', 'billing_reason' => 'subscription_cycle',
        'currency' => 'cad', 'customer' => 'cus_fixture', 'amount_remaining' => 3700,
        'parent' => ['subscription_details' => [
            'subscription' => 'sub_fixture', 'metadata' => ['foomake_commercial_agreement' => $agreement],
        ]],
        'lines' => ['has_more' => false, 'data' => [[
            'currency' => 'cad', 'quantity' => 3, 'pricing' => ['price_details' => ['price' => 'price_fixture']],
            'period' => ['start' => $oldEnd, 'end' => $end],
        ]]],
    ];
    $send = function (string $eventId, array $data, int $created, string $type = 'invoice.payment_failed'): void {
        $body = json_encode([
            'id' => $eventId, 'type' => $type, 'created' => $created, 'livemode' => $data['livemode'],
            'data' => ['object' => $data],
        ], JSON_THROW_ON_ERROR);
        $time = now()->timestamp;
        $signature = hash_hmac('sha256', $time . '.' . $body, 'whsec_test');
        $this->call('POST', '/billing/stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t=$time,v1=$signature",
        ], $body)->assertOk();
    };
    $now = now()->timestamp;
    $send('evt_foreign', [...$invoice, 'customer' => 'cus_other'], $now);
    $send('evt_live', [...$invoice, 'livemode' => true], $now);
    $send('evt_upgrade', [...$invoice, 'billing_reason' => 'subscription_update'], $now);
    $this->assertDatabaseMissing('commercial_billing_agreements', ['id' => $agreement, 'renewal_failure_invoice_id' => 'in_renewal']);
    $send('evt_retry', $invoice, $now);
    $send('evt_first', $invoice, $now - 900);
    $send('evt_retry', $invoice, $now);
    $this->assertDatabaseHas('commercial_billing_agreements', [
        'id' => $agreement, 'paid_through' => $oldEnd, 'renewal_failure_invoice_id' => 'in_renewal',
        'renewal_failure_first_at' => $now - 900, 'renewal_failure_period_end' => $end,
    ]);
    $send('evt_other_paid', [...$invoice, 'id' => 'in_other_paid', 'status' => 'paid', 'amount_paid' => 3700],
        $now, 'invoice.payment_succeeded');
    $this->assertDatabaseHas('commercial_billing_agreements', [
        'id' => $agreement, 'paid_through' => $oldEnd, 'renewal_failure_invoice_id' => 'in_renewal',
    ]);
    Http::fake(['https://api.stripe.com/v1/subscriptions/sub_fixture' => Http::response([
        'id' => 'sub_fixture', 'livemode' => false, 'customer' => 'cus_fixture', 'status' => 'active',
        'latest_invoice' => 'in_renewal', 'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $agreement],
    ])]);
    $send('evt_paid', [...$invoice, 'status' => 'paid', 'amount_paid' => 3700,
        'status_transitions' => ['paid_at' => $now - 1]], $now, 'invoice.payment_succeeded');
    $send('evt_late', $invoice, $now);
    $this->assertDatabaseHas('commercial_billing_agreements', [
        'id' => $agreement, 'paid_through' => $end, 'renewal_failure_invoice_id' => null,
        'renewal_failure_first_at' => null, 'renewal_failure_period_end' => null,
    ]);
    expect($tenant->fresh()->billing_provider_subscription_id)->toBeNull();
});

it('leaves processing renewals pending and recovers a lost cancellation response for an isolated unpaid renewal', function (): void {
    $this->freezeTime();
    config(['services.stripe.secret' => 'sk_test_fixture', 'services.stripe.commercial_test_prices' => '{}']);
    $now = now()->timestamp;
    $tenant = Tenant::factory()->create();
    $id = (string) Str::uuid();
    $row = [
        'id' => $id, 'tenant_id' => $tenant->id, 'product_id' => 'foomake-referrals-pro',
        'price_id' => 'price_cutoff', 'currency' => 'cad', 'interval' => 'month', 'quantity' => 2,
        'stripe_subscription_id' => 'sub_cutoff', 'stripe_customer_id' => 'cus_cutoff',
        'last_paid_invoice_id' => 'in_previous', 'paid_through' => $now - 604800,
        'renewal_failure_first_at' => $now - 604800, 'renewal_failure_period_end' => $now + 2000000,
        'renewal_failure_invoice_id' => 'in_cutoff',
    ];
    DB::table('commercial_billing_agreements')->insert($row);
    $invoice = [
        'id' => 'in_cutoff', 'subscription' => 'sub_cutoff', 'customer' => 'cus_cutoff', 'livemode' => false,
        'billing_reason' => 'subscription_cycle', 'currency' => 'cad', 'amount_paid' => 0, 'status' => 'open',
        'lines' => ['has_more' => false, 'data' => [['currency' => 'cad', 'quantity' => 2, 'price' => ['id' => 'price_cutoff'],
            'period' => ['start' => $row['paid_through'], 'end' => $row['renewal_failure_period_end']]]]],
    ];
    $subscription = [
        'id' => 'sub_cutoff', 'customer' => 'cus_cutoff', 'livemode' => false, 'status' => 'past_due',
        'latest_invoice' => 'in_cutoff', 'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $id],
    ];
    $delete = 0;
    $intent = 'processing';
    Http::preventStrayRequests();
    Http::fake(function ($request) use (&$invoice, &$subscription, &$delete, &$intent) {
        if (str_contains($request->url(), '/invoice_payments?')) {
            return Http::response(['has_more' => false, 'data' => [[
                'livemode' => false, 'invoice' => 'in_cutoff', 'status' => 'open',
                'payment' => ['type' => 'payment_intent', 'payment_intent' => [
                    'livemode' => false, 'customer' => 'cus_cutoff', 'status' => $intent,
                ]],
            ]]]);
        }
        if (str_contains($request->url(), '/invoices/')) {
            return Http::response($invoice);
        }
        if (str_contains($request->url(), '/invoices?')) {
            return Http::response(['has_more' => false, 'data' => [$invoice]]);
        }
        if (str_contains($request->url(), '/subscriptions?')) {
            return Http::response(['has_more' => false, 'data' => [$subscription]]);
        }
        if ($request->method() === 'DELETE') {
            $delete++;
            expect($request['invoice_now'])->toBe('false')->and($request['prorate'])->toBe('false');
            $subscription['status'] = 'canceled';
            $subscription['canceled_at'] = now()->timestamp;

            // The provider committed the cancellation, but the first response could not be verified.
            return Http::response([], 503);
        }

        return Http::response($subscription);
    });
    $billing = app(CommercialStripeBilling::class);
    $this->travel(-1)->seconds();
    expect($billing->reconcileGraceCutoff($id))->toBe('ineligible');
    Http::assertNothingSent();
    $this->travelTo(\Illuminate\Support\Carbon::createFromTimestampUTC($now));

    expect($billing->reconcileGraceCutoff($id))->toBe('pending');
    expect($delete)->toBe(0);
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'renewal_payment_pending' => true]);
    $intent = 'requires_payment_method';
    $mrp = Tenant::factory()->create(['billing_provider_customer_id' => 'cus_cutoff']);
    expect($billing->reconcileGraceCutoff($id))->toBe('deferred');
    $mrp->forceFill(['billing_provider_customer_id' => null])->save();
    expect($billing->reconcileGraceCutoff($id))->toBe('deferred')->and($delete)->toBe(1);
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'renewal_cutoff_canceled_at' => null]);
    expect($billing->reconcileGraceCutoff($id))->toBe('canceled')
        ->and($billing->reconcileGraceCutoff($id))->toBe('ineligible')->and($delete)->toBe(1);
    $this->assertDatabaseHas('commercial_billing_agreements', [
        'id' => $id, 'paid_through' => $row['paid_through'], 'last_paid_invoice_id' => 'in_previous',
        'renewal_failure_invoice_id' => 'in_cutoff', 'renewal_cutoff_canceled_at' => $now,
    ]);
});

it('classifies cutoff recovery by settlement time and records later money once without giving access', function (
    int $settlementOffset,
    bool $restore
): void {
    $this->freezeTime();
    $canceled = now()->timestamp - 3600;
    $start = $canceled - 7 * 86400;
    $end = $start + 30 * 86400;
    $id = (string) Str::uuid();
    DB::table('commercial_billing_agreements')->insert([
        'id' => $id, 'tenant_id' => Tenant::factory()->create()->id, 'product_id' => 'foomake-referrals-pro',
        'price_id' => 'price_cutoff', 'currency' => 'cad', 'interval' => 'month', 'quantity' => 1,
        'stripe_subscription_id' => 'sub_cutoff', 'stripe_customer_id' => 'cus_cutoff',
        'paid_through' => $start, 'renewal_failure_first_at' => $start,
        'renewal_failure_invoice_id' => 'in_race', 'renewal_failure_period_end' => $end,
        'renewal_cutoff_canceled_at' => $canceled,
    ]);
    $invoice = [
        'id' => 'in_race', 'subscription' => 'sub_cutoff', 'customer' => 'cus_cutoff', 'livemode' => false,
        'status' => 'paid', 'currency' => 'cad', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1250,
        'status_transitions' => ['paid_at' => $canceled + $settlementOffset],
        'lines' => ['has_more' => false, 'data' => [[
            'price' => ['id' => 'price_cutoff'], 'currency' => 'cad', 'quantity' => 1,
            'period' => ['start' => $start, 'end' => $end],
        ]]],
    ];
    Http::preventStrayRequests();
    $billing = app(CommercialStripeBilling::class);
    DB::transaction(fn () => $billing->applyPaidInvoice($invoice, $id));
    DB::transaction(fn () => $billing->applyPaidInvoice($invoice, $id));
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id,
        'paid_through' => $restore ? $end : $start, 'renewal_cutoff_canceled_at' => $canceled]);
    $this->assertDatabaseCount('commercial_cutoff_payment_exceptions', $restore ? 0 : 1);
})->with([
    'paid before cancellation' => [-1, true],
    'settled in the same provider second' => [0, false],
    'paid after cancellation' => [1, false],
]);

it('starts fresh checkout after cutoff without dropping old assignments or accepting an old invoice as new payment', function (): void {
    $this->freezeTime();
    $tenant = Tenant::factory()->create();
    $id = (string) Str::uuid();
    $now = now()->timestamp;
    $end = $now - 604800;
    $site = (string) Str::uuid();
    DB::table('iq_installations')->insert([
        'id' => $site, 'tenant_id' => $tenant->id, 'installation_uuid' => (string) Str::uuid(),
        'site_url' => 'https://reactivation.example.test/', 'site_digest' => hash('sha256', $site),
        'environment' => 'production', 'public_key' => str_repeat('x', 44),
        'access_digest' => hash('sha256', 'reactivation-access'), 'access_expires_at' => $now + 900,
        'refresh_digest' => hash('sha256', 'reactivation-refresh'), 'refresh_expires_at' => $now + 900,
    ]);
    $quote = (object) ['id' => (string) Str::uuid(), 'price_id' => 'price_fixture', 'expires_at' => $now + 600, 'installation_id' => $site];
    DB::table('commercial_billing_agreements')->insert([
        'id' => $id, 'tenant_id' => $tenant->id, 'product_id' => 'foomake-referrals-pro',
        'currency' => 'cad', 'interval' => 'month', 'quantity' => 1, 'price_id' => 'price_fixture',
        'stripe_checkout_id' => 'cs_test_old', 'stripe_subscription_id' => 'sub_old', 'stripe_customer_id' => 'cus_old',
        'paid_through' => $end, 'last_paid_invoice_id' => 'in_old_paid', 'renewal_cutoff_canceled_at' => $now - 3600,
        'renewal_failure_invoice_id' => 'in_old_unpaid', 'renewal_failure_first_at' => $end, 'renewal_failure_period_end' => $end + 2592000,
    ]);
    DB::table('iq_commercial_allocations')->insert(['agreement_id' => $id, 'installation_id' => $site, 'issued_at' => $end]);
    Http::preventStrayRequests();
    Http::fake([
        'https://api.stripe.com/v1/checkout/sessions' => Http::response([
            'livemode' => false, 'id' => 'cs_test_new', 'url' => 'https://checkout.stripe.com/test',
        ]),
        'https://api.stripe.com/v1/invoices/in_old_unpaid' => Http::response([
            'id' => 'in_old_unpaid', 'subscription' => 'sub_old', 'customer' => 'cus_old', 'livemode' => false,
            'status' => 'open', 'currency' => 'cad', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 0,
            'lines' => ['has_more' => false, 'data' => [[
                'price' => ['id' => 'price_fixture'], 'currency' => 'cad', 'quantity' => 1,
                'period' => ['start' => $end, 'end' => $end + 2592000],
            ]]],
        ]),
    ]);
    $billing = app(CommercialStripeBilling::class);
    $wrongSite = (object) [...(array) $quote, 'installation_id' => (string) Str::uuid()];
    expect(fn () => $billing->start($tenant, 'cad', 'month', 1, $wrongSite))->toThrow(RuntimeException::class);
    $this->assertDatabaseCount('commercial_cutoff_subscriptions', 0);
    expect($billing->start($tenant, 'cad', 'month', 1, $quote))->toBe('https://checkout.stripe.com/test');
    expect($billing->start($tenant, 'cad', 'month', 1, $quote))->toBe('https://checkout.stripe.com/test');
    Http::assertSentCount(3);
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'paid_through' => null,
        'stripe_subscription_id' => null, 'stripe_checkout_id' => 'cs_test_new']);
    $this->assertDatabaseHas('commercial_cutoff_subscriptions', ['subscription_id' => 'sub_old', 'agreement_id' => $id,
        'paid_through' => $end, 'paid_invoice_id' => 'in_old_paid']);
    $invoice = [
        'id' => 'in_old_unpaid', 'subscription' => 'sub_old', 'customer' => 'cus_old', 'livemode' => false,
        'status' => 'paid', 'currency' => 'cad', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1250,
        'status_transitions' => ['paid_at' => $now - 10],
        'lines' => ['has_more' => false, 'data' => [[
            'price' => ['id' => 'price_fixture'], 'currency' => 'cad', 'quantity' => 1,
            'period' => ['start' => $end, 'end' => $end + 2592000],
        ]]],
    ];
    DB::transaction(fn () => $billing->applyPaidInvoice($invoice, $id));
    $this->assertDatabaseHas('iq_commercial_allocations', ['agreement_id' => $id, 'installation_id' => $site, 'issued_at' => $end]);
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'paid_through' => null, 'stripe_checkout_id' => 'cs_test_new']);
    $this->assertDatabaseHas('commercial_cutoff_payment_exceptions', ['invoice_id' => 'in_old_unpaid', 'subscription_id' => 'sub_old']);
});

it('returns a late sandbox collection through one invoice-linked refund and waits for settlement', function (): void {
    $canceled = now()->timestamp - 200;
    $settled = $canceled + 100;
    $agreement = (string) Str::uuid();
    DB::table('commercial_cutoff_payment_exceptions')->insert([
        'invoice_id' => 'in_late', 'agreement_id' => $agreement, 'subscription_id' => 'sub_ended',
        'currency' => 'cad', 'amount_paid' => 1250, 'settled_at' => $settled, 'canceled_at' => $canceled,
    ]);
    $note = ['id' => 'cn_late', 'livemode' => false, 'invoice' => 'in_late', 'customer' => 'cus_original',
        'currency' => 'cad', 'total' => 1250, 'post_payment_amount' => 1250, 'status' => 'issued',
        'metadata' => ['foomake_cutoff_invoice' => 'in_late'],
        'refunds' => [['refund' => 're_late', 'amount_refunded' => 1250]]];
    $created = false;
    $refundState = 'pending';
    Http::preventStrayRequests();
    Http::fake(function ($request) use (&$created, &$refundState, $note, $settled, $canceled, $agreement) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        return match ($path) {
            '/v1/invoices/in_late' => Http::response([
                'id' => 'in_late', 'livemode' => false, 'status' => 'paid', 'customer' => 'cus_original',
                'parent' => ['subscription_details' => ['subscription' => 'sub_ended']],
                'currency' => 'cad', 'total' => 1250, 'amount_paid' => 1250, 'amount_remaining' => 0,
                'total_taxes' => [], 'post_payment_credit_notes_amount' => $created ? 1250 : 0,
                'pre_payment_credit_notes_amount' => 0, 'status_transitions' => ['paid_at' => $settled],
            ]),
            '/v1/subscriptions/sub_ended' => Http::response([
                'id' => 'sub_ended', 'livemode' => false, 'customer' => 'cus_original', 'status' => 'canceled',
                'ended_at' => $canceled, 'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $agreement],
            ]),
            '/v1/invoice_payments' => Http::response(['has_more' => false, 'data' => [[
                'invoice' => 'in_late', 'livemode' => false, 'status' => 'paid', 'currency' => 'cad', 'amount_paid' => 1250,
                'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_original'],
            ]]]),
            '/v1/payment_intents/pi_original' => Http::response(['id' => 'pi_original', 'livemode' => false,
                'customer' => 'cus_original', 'currency' => 'cad', 'status' => 'succeeded', 'amount_received' => 1250,
                'latest_charge' => ['payment_intent' => 'pi_original', 'livemode' => false, 'disputed' => false,
                    'captured' => true, 'amount_captured' => 1250, 'amount_refunded' => $created ? 1250 : 0]]),
            '/v1/credit_notes' => $request->method() === 'POST'
                ? Http::response(($created = true) ? $note : []) : Http::response(['has_more' => false, 'data' => $created ? [$note] : []]),
            '/v1/refunds/re_late' => Http::response(['id' => 're_late', 'payment_intent' => 'pi_original', 'currency' => 'cad',
                'amount' => 1250, 'status' => $refundState]),
            default => throw new RuntimeException('Unexpected provider request'),
        };
    });
    $billing = app(CommercialStripeBilling::class);
    expect($billing->reimburseCutoffPayment('in_late'))->toBe('pending');
    $refundState = 'succeeded';
    $this->artisan('billing:reimburse-commercial-cutoff', ['invoiceId' => 'in_late'])
        ->expectsOutput('Sandbox cutoff reimbursements. Refunded 1, pending 0, review 0, deferred 0, skipped 0, errors 0.')
        ->assertSuccessful();
    expect($billing->reimburseCutoffPayment('in_late'))->toBe('refunded');
    expect(Http::recorded(fn ($request) => $request->method() === 'POST'))->toHaveCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['refund_amount'] === 1250
        && $request['invoice'] === 'in_late' && $request->hasHeader('Idempotency-Key'));
    $this->assertDatabaseHas('commercial_cutoff_payment_exceptions', [
        'invoice_id' => 'in_late', 'credit_note_id' => 'cn_late', 'refund_id' => 're_late', 'disposition' => 'refunded',
    ]);
});

it('holds an unresolved provider timestamp tie without requesting any refund', function (): void {
    $now = now()->timestamp;
    DB::table('commercial_cutoff_payment_exceptions')->insert([
        'invoice_id' => 'in_tie', 'agreement_id' => (string) Str::uuid(), 'subscription_id' => 'sub_ended',
        'currency' => 'cad', 'amount_paid' => 1250, 'settled_at' => $now, 'canceled_at' => $now,
    ]);
    Http::fake();
    expect(app(CommercialStripeBilling::class)->reimburseCutoffPayment('in_tie'))->toBe('review');
    Http::assertNothingSent();
});
