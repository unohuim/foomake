<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Billing\CommercialStripeBilling;
use App\Support\Billing\ReferralsProLaunchCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function launchQuote(User $user, string $schedule, int $now): object
{
    $id = (string) Str::uuid();
    DB::table('iq_checkout_quotes')->insert([
        'id' => $id, 'tenant_id' => $user->tenant_id, 'user_id' => $user->id,
        'installation_uuid' => (string) Str::uuid(), 'currency' => 'usd', 'interval' => 'month',
        'quantity' => 1, 'amount' => $schedule === 'founding' ? 1100 : 1500,
        'price_id' => $schedule === 'founding' ? 'price_FoundingFixture' : 'price_RegularFixture',
        'price_schedule' => $schedule, 'selection_digest' => hash('sha256', 'selection:' . $id),
        'idempotency_digest' => hash('sha256', 'idempotency:' . $id), 'issued_at' => $now, 'expires_at' => $now + 600,
    ]);

    return DB::table('iq_checkout_quotes')->where('id', $id)->firstOrFail();
}

it('keeps authorized founding terms after enrollment closes and rejects merely quoted or expired offers', function (): void {
    $now = now()->timestamp;
    $publisher = User::factory()->create();
    $user = User::factory()->create();
    $catalog = app(ReferralsProLaunchCatalog::class);
    $accepted = launchQuote($user, 'founding', $now);
    $unaccepted = launchQuote($user, 'founding', $now);
    expect(DB::transaction(fn () => $catalog->authorizeCheckout($accepted, $now)))->toBeTrue();
    $catalog->setFoundingEnrollment(false, $publisher->id);
    expect(DB::transaction(fn () => $catalog->authorizeCheckout($unaccepted, $now + 1)))->toBeFalse();
    expect(DB::transaction(fn () => $catalog->authorizeCheckout($accepted, $now + 1)))->toBeFalse();
    expect(DB::table('iq_checkout_quotes')->where('id', $accepted->id)->value('checkout_authorized_at'))->toBe($now);
    expect(DB::table('iq_checkout_quotes')->where('id', $accepted->id)->value('price_schedule'))->toBe('founding');
    $regular = launchQuote($user, 'regular', $now);
    expect(DB::transaction(fn () => $catalog->authorizeCheckout($regular, $now + 600)))->toBeFalse();
});

it('reconciles an authorized founding payment through the live event path after enrollment closes', function (): void {
    $this->freezeTime();
    $now = now()->timestamp;
    $user = User::factory()->create();
    $catalog = app(ReferralsProLaunchCatalog::class);
    $quote = launchQuote($user, 'founding', $now);
    expect(DB::transaction(fn () => $catalog->authorizeCheckout($quote, $now)))->toBeTrue();
    $catalog->setFoundingEnrollment(false, $user->id);
    app()->instance('env', 'production');
    config(['services.stripe.secret' => 'sk_live_fixture', 'services.stripe.commercial_live' => true,
        'services.stripe.commercial_live_sales' => false, 'services.stripe.webhook_secret' => 'whsec_live_path_fixture']);
    $agreement = (string) Str::uuid();
    DB::table('commercial_billing_agreements')->insert([
        'id' => $agreement, 'tenant_id' => $user->tenant_id, 'product_id' => 'foomake-referrals-pro',
        'price_id' => $quote->price_id, 'currency' => 'usd', 'interval' => 'month', 'quantity' => 1,
        'source_quote_id' => $quote->id, 'stripe_checkout_id' => 'cs_live_fixture',
    ]);
    Http::preventStrayRequests();
    Http::fake(['api.stripe.com/v1/checkout/sessions/cs_live_fixture' => Http::response([
        'id' => 'cs_live_fixture', 'livemode' => true, 'mode' => 'subscription', 'client_reference_id' => $agreement,
        'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $agreement],
        'status' => 'complete', 'payment_status' => 'paid', 'subscription' => 'sub_fixture',
        'customer' => 'cus_fixture', 'invoice' => 'in_fixture',
    ])]);
    $end = $now + 31 * 86400;
    $payload = json_encode([
        'id' => 'evt_fixture', 'created' => $now, 'type' => 'invoice.payment_succeeded', 'livemode' => true,
        'data' => ['object' => [
            'id' => 'in_fixture', 'livemode' => true, 'customer' => 'cus_fixture', 'currency' => 'usd',
            'status' => 'paid', 'amount_paid' => 1100,
            'parent' => ['subscription_details' => ['subscription' => 'sub_fixture',
                'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $agreement]]],
            'lines' => ['has_more' => false, 'data' => [[
                'quantity' => 1, 'amount' => 1100, 'currency' => 'usd', 'period' => ['start' => $now, 'end' => $end],
                'pricing' => ['price_details' => ['price' => $quote->price_id]],
            ]]],
        ]],
    ], JSON_THROW_ON_ERROR);
    $signature = hash_hmac('sha256', $now . '.' . $payload, 'whsec_live_path_fixture');
    foreach ([1, 2] as $retry) {
        $this->call('POST', '/billing/stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t=$now,v1=$signature",
        ], $payload)->assertOk();
    }
    Http::assertSentCount(1);
    $this->assertDatabaseHas('commercial_billing_agreements', [
        'id' => $agreement, 'price_schedule' => 'founding', 'paid_through' => $end,
    ]);
    expect($user->tenant->fresh()->billing_provider_subscription_id)->toBeNull();
});

it('releases an expired unpaid ordinary checkout without granting founding eligibility', function (): void {
    $now = now()->timestamp;
    $user = User::factory()->create();
    $quote = launchQuote($user, 'founding', $now);
    app()->instance('env', 'production');
    config(['services.stripe.secret' => 'sk_live_fixture', 'services.stripe.commercial_live' => true]);
    $agreement = (string) Str::uuid();
    DB::table('commercial_billing_agreements')->insert([
        'id' => $agreement, 'tenant_id' => $user->tenant_id, 'product_id' => 'foomake-referrals-pro',
        'price_id' => $quote->price_id, 'currency' => 'usd', 'interval' => 'month', 'quantity' => 1,
        'source_quote_id' => $quote->id, 'stripe_checkout_id' => 'cs_live_expired',
    ]);
    Http::preventStrayRequests();
    Http::fake(['api.stripe.com/v1/checkout/sessions/cs_live_expired' => Http::response([
        'id' => 'cs_live_expired', 'livemode' => true, 'status' => 'expired', 'payment_status' => 'unpaid', 'mode' => 'subscription',
        'client_reference_id' => $agreement, 'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $agreement],
        'invoice' => null, 'subscription' => null,
    ])]);
    expect(app(CommercialStripeBilling::class)->handoverCheckoutProgress($agreement, 'cs_live_expired'))->toBe('canceled');
    $this->assertDatabaseMissing('commercial_billing_agreements', ['id' => $agreement]);
    $this->assertDatabaseHas('iq_checkout_quotes', ['id' => $quote->id, 'expired_stripe_checkout_id' => 'cs_live_expired']);
});

it('keeps live payment creation closed on a configured live account without approved release prerequisites', function (): void {
    $user = User::factory()->create();
    app()->instance('env', 'production');
    config(['services.stripe.secret' => 'sk_live_fixture', 'services.stripe.commercial_live' => true,
        'services.stripe.commercial_live_sales' => true]);
    Http::fake();
    expect(fn () => app(CommercialStripeBilling::class)->start($user->tenant, 'usd', 'month', 1))
        ->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

it('reports a missing persisted seller binding without writing to Stripe', function (): void {
    app()->instance('env', 'production');
    config([
        'services.stripe.secret' => 'sk_live_fixture',
        'services.stripe.subscription_price_id' => 'price_MrpFixture',
        'filesystems.disks.commercial-private.root' => null,
    ]);
    Http::preventStrayRequests();
    Http::fake([
        'api.stripe.com/v1/account' => Http::response(['object' => 'account', 'id' => 'acct_Fixture', 'charges_enabled' => true]),
        'api.stripe.com/v1/prices/price_MrpFixture' => Http::response(['id' => 'price_MrpFixture', 'livemode' => true, 'type' => 'recurring']),
        'api.stripe.com/v1/billing_portal/configurations*' => Http::response(['data' => [], 'has_more' => false]),
        'api.stripe.com/v1/webhook_endpoints*' => Http::response(['data' => [[
            'url' => 'https://foomake.com/billing/stripe/webhook', 'enabled_events' => ['*'],
            'livemode' => true, 'status' => 'enabled',
        ]]]),
    ]);
    $report = app(ReferralsProLaunchCatalog::class)->inspectReadiness();
    expect($report['seller_binding'])->toBe('absent')
        ->and($report['stored_price_mappings'])->toBe(0)
        ->and($report['stripe_webhook_events'])->toBe('configured')
        ->and($report['stripe_matching_webhook_endpoints'])->toBe(1)
        ->and($report['private_volume_accessible'])->toBeFalse()
        ->and($report['private_volume_root_configured'])->toBeFalse()
        ->and($report['sales_enabled'])->toBeFalse();
    Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    $this->assertDatabaseHas('iq_referrals_launch_catalog', ['seller_id' => null, 'prepared_at' => null]);
});

it('prepares a restricted portal and extends the existing MRP webhook allowlist without charging', function (): void {
    app()->instance('env', 'production');
    config([
        'services.stripe.secret' => 'sk_live_fixture',
        'services.stripe.subscription_price_id' => 'price_MrpFixture',
        'services.stripe.webhook_secret' => 'whsec_fixture',
    ]);
    DB::table('iq_referrals_launch_catalog')->update(['seller_id' => 'acct_Fixture', 'verified_at' => now()]);
    $hook = [
        'id' => 'we_Fixture', 'url' => 'https://foomake.com/billing/stripe/webhook',
        'enabled_events' => ['customer.subscription.created'], 'livemode' => true, 'status' => 'enabled',
    ];
    Http::preventStrayRequests();
    Http::fake(function (Illuminate\Http\Client\Request $request) use ($hook) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        return match ($path) {
            '/v1/account' => Http::response(['object' => 'account', 'id' => 'acct_Fixture']),
            '/v1/prices/price_MrpFixture' => Http::response(['id' => 'price_MrpFixture', 'livemode' => true, 'type' => 'recurring']),
            '/v1/billing_portal/configurations' => $request->method() === 'GET'
                ? Http::response(['has_more' => false, 'data' => [[
                    'id' => 'bpc_ExistingDefault', 'is_default' => true, 'livemode' => true,
                    'metadata' => ['foomake_catalog' => 'foomake_referrals_pro'],
                ]]])
                : Http::response([
                    'id' => 'bpc_Fixture', 'active' => true, 'is_default' => false, 'livemode' => true,
                    'metadata' => ['foomake_catalog' => 'foomake_referrals_pro'], 'login_page' => ['enabled' => false],
                    'features' => [
                        'payment_method_update' => ['enabled' => true], 'invoice_history' => ['enabled' => true],
                        'subscription_update' => ['enabled' => false],
                        'subscription_cancel' => ['enabled' => true, 'mode' => 'at_period_end', 'proration_behavior' => 'none'],
                    ],
                ]),
            '/v1/webhook_endpoints' => Http::response(['has_more' => false, 'data' => [$hook]]),
            '/v1/webhook_endpoints/we_Fixture' => Http::response([...$hook, 'enabled_events' => $request['enabled_events']]),
            default => throw new RuntimeException('Unexpected Stripe endpoint.'),
        };
    });
    $result = app(ReferralsProLaunchCatalog::class)->prepareBilling();
    expect($result['commercial_portal_configured'])->toBeTrue()->and($result['stripe_webhook_events'])->toBe('configured')
        ->and($result['sales_enabled'])->toBeFalse();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/webhook_endpoints/we_Fixture')
        && array_key_exists('enabled_events', $request->data()) && in_array('customer.subscription.created', $request['enabled_events'], true)
        && in_array('checkout.session.expired', $request['enabled_events'], true)
        && array_keys($request->data()) === ['enabled_events']);
    Http::assertNotSent(fn ($request) => $request->method() === 'POST'
        && ! str_contains($request->url(), 'billing_portal/configurations') && ! str_contains($request->url(), 'webhook_endpoints/'));
    Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), 'bpc_ExistingDefault'));
});

it('disables Referrals cancellation on an unexpectedly default portal without replacing it', function (): void {
    app()->instance('env', 'production');
    config([
        'services.stripe.secret' => 'sk_live_fixture',
        'services.stripe.subscription_price_id' => 'price_MrpFixture',
    ]);
    $portal = [
        'id' => 'bpc_Fixture', 'livemode' => true, 'is_default' => true,
        'metadata' => ['foomake_catalog' => 'foomake_referrals_pro'],
        'features' => [
            'subscription_cancel' => ['enabled' => true], 'subscription_update' => ['enabled' => false],
            'payment_method_update' => ['enabled' => true], 'invoice_history' => ['enabled' => true],
        ],
    ];
    $updated = $portal;
    $updated['features']['subscription_cancel']['enabled'] = false;
    Http::preventStrayRequests();
    Http::fake([
        'api.stripe.com/v1/account' => Http::response(['object' => 'account', 'id' => 'acct_Fixture']),
        'api.stripe.com/v1/prices/price_MrpFixture' => Http::response(['id' => 'price_MrpFixture', 'livemode' => true, 'type' => 'recurring']),
        'api.stripe.com/v1/billing_portal/configurations?*' => Http::response(['data' => [$portal], 'has_more' => false]),
        'api.stripe.com/v1/billing_portal/configurations/bpc_Fixture' => Http::response($updated),
    ]);
    expect(app(ReferralsProLaunchCatalog::class)->protectDefaultPortal()['default_portal_cancellation_enabled'])->toBeFalse();
    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), 'bpc_Fixture')
        && $request->data() === ['features' => ['subscription_cancel' => ['enabled' => 'false']]]);
});

it('returns masked read and write PostgreSQL evidence without provider calls or catalog mutations', function (): void {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('The persistence probe requires PostgreSQL.');
    }
    config(['app.key' => 'local-persistence-fixture-key']);
    Http::fake();
    $catalog = app(ReferralsProLaunchCatalog::class);
    $before = DB::table('iq_referrals_launch_catalog')->sole();
    $first = $catalog->inspectPersistence();
    $second = $catalog->inspectPersistence();

    expect($first['routes'])->toBe($second['routes'])
        ->and($first['routes']['read'])->toBe($first['routes']['write'])
        ->and($first['routes']['write']['seller_bound'])->toBeFalse()
        ->and($first['routes']['write']['price_count'])->toBe(0)
        ->and(json_encode($first, JSON_THROW_ON_ERROR))->not->toContain(DB::connection()->getDatabaseName());
    expect((array) DB::table('iq_referrals_launch_catalog')->sole())->toBe((array) $before);
    Http::assertNothingSent();
});

it('commits one isolated marker and observes it from a separate PostgreSQL connection', function (): void {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('The persistence marker requires PostgreSQL.');
    }
    config(['app.key' => 'local-persistence-fixture-key']);
    $original = DB::getDefaultConnection();
    config([
        'database.connections.persistence_writer' => config('database.connections.' . $original),
        'database.connections.persistence_reader' => config('database.connections.' . $original),
    ]);
    $catalog = app(ReferralsProLaunchCatalog::class);
    try {
        DB::setDefaultConnection('persistence_writer');
        $marked = $catalog->inspectPersistence(mark: true);
        expect($marked['marker_inserted'])->toBeTrue()
            ->and($marked['routes']['write']['marker_at'])->not->toBeNull();
        expect($catalog->inspectPersistence(mark: true)['marker_inserted'])->toBeFalse();
        DB::setDefaultConnection('persistence_reader');
        $later = $catalog->inspectPersistence();
        expect($later['routes']['read']['marker_at'])->toBe($marked['routes']['write']['marker_at']);
        expect(app(App\Support\Inertia\WordPressDirectoryAnalytics::class)->portfolio())->toBe([]);
    } finally {
        DB::connection('persistence_writer')->table('iq_wordpress_directory_observations')
            ->where('plugin_slug', '_production_persistence_20261222')->where('kind', 'persistence-probe')->delete();
        DB::setDefaultConnection($original);
        DB::purge('persistence_writer');
        DB::purge('persistence_reader');
    }
});

it('provisions one dedicated Stripe webhook, encrypts its secret, and leaves MRP endpoints alone', function (): void {
    app()->instance('env', 'production');
    config([
        'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
        'services.stripe.secret' => 'sk_live_fixture', 'services.stripe.subscription_price_id' => 'price_MrpFixture',
    ]);
    DB::table('iq_referrals_launch_catalog')->update(['seller_id' => 'acct_Fixture', 'prepared_at' => now()]);
    $secret = 'whsec_' . str_repeat('s', 32);
    $endpoint = null;
    Http::preventStrayRequests();
    Http::fake(function (Illuminate\Http\Client\Request $request) use ($secret, &$endpoint) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/v1/account') {
            return Http::response(['object' => 'account', 'id' => 'acct_Fixture']);
        }
        if ($path === '/v1/prices/price_MrpFixture') {
            return Http::response(['id' => 'price_MrpFixture', 'livemode' => true, 'type' => 'recurring']);
        }
        expect($path)->toBe('/v1/webhook_endpoints');
        if ($request->method() === 'GET') {
            return Http::response(['has_more' => false, 'data' => array_filter([
                ['id' => 'we_MRP', 'url' => 'https://foomake.com/billing/stripe/webhook'], $endpoint,
            ])]);
        }
        $endpoint = [...$request->data(), 'id' => 'we_Referrals', 'livemode' => true, 'status' => 'enabled'];

        return Http::response($endpoint + ['secret' => $secret]);
    });
    $catalog = app(ReferralsProLaunchCatalog::class);
    expect($catalog->prepareCommercialWebhook())->toBe(['commercial_webhook_configured' => true, 'created' => true])
        ->and($catalog->prepareCommercialWebhook())->toBe(['commercial_webhook_configured' => true, 'created' => false])
        ->and($catalog->commercialWebhookSecret())->toBe($secret);
    $row = DB::table('iq_referrals_launch_catalog')->sole();
    expect($row->stripe_webhook_endpoint_id)->toBe('we_Referrals')
        ->and($row->encrypted_stripe_webhook_secret)->not->toContain($secret);
    expect(Http::recorded(fn ($request) => $request->method() === 'POST'))->toHaveCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request['url'] === 'https://foomake.com/billing/stripe/referrals-webhook'
        && in_array('invoice.payment_succeeded', $request['enabled_events'], true));
});

it('isolates the dedicated commercial webhook from the MRP signature and event projection', function (): void {
    $this->freezeTime();
    app()->instance('env', 'production');
    $secret = 'whsec_' . str_repeat('r', 32);
    config([
        'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
        'services.stripe.secret' => 'sk_live_fixture', 'services.stripe.commercial_live' => true,
        'services.stripe.webhook_secret' => 'whsec_mrp',
    ]);
    DB::table('iq_referrals_launch_catalog')->update([
        'stripe_webhook_endpoint_id' => 'we_Fixture',
        'encrypted_stripe_webhook_secret' => Illuminate\Support\Facades\Crypt::encryptString($secret),
    ]);
    $now = now()->timestamp;
    $payload = json_encode([
        'id' => 'evt_mrp_attempt', 'created' => $now, 'type' => 'customer.subscription.updated', 'livemode' => true,
        'data' => ['object' => ['id' => 'sub_mrp', 'livemode' => true]],
    ], JSON_THROW_ON_ERROR);
    Http::preventStrayRequests();
    foreach (['whsec_mrp' => 400, $secret => 200] as $signer => $expected) {
        $signature = hash_hmac('sha256', $now . '.' . $payload, $signer);
        $this->call('POST', '/billing/stripe/referrals-webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t=$now,v1=$signature",
        ], $payload)->assertStatus($expected);
    }
    $this->assertDatabaseMissing('stripe_webhook_events', ['event_id' => 'evt_mrp_attempt']);
    Http::assertNothingSent();
});
