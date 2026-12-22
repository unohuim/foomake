<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use App\Support\Billing\ReferralsProLaunchCatalog;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('preserves the complete approved per-site schedule in cents', function (): void {
    $manifest = app(ReferralsProLaunchCatalog::class)->manifest();
    expect($manifest['maximum_sites'])->toBe(24);
    expect(array_map(fn (array $tier): array => [$tier['minimum'], $tier['maximum']], $manifest['tiers']))
        ->toBe([[1, 1], [2, 4], [5, 9], [10, 24]]);
    foreach ([
        'USD' => [[1500, 1100, 13200, 9600], [1300, 950, 11400, 8300], [1100, 800, 9600, 7000], [900, 650, 7900, 5700]],
        'CAD' => [[2000, 1500, 17500, 13100], [1750, 1300, 15300, 11400], [1500, 1100, 13100, 9600], [1250, 900, 11000, 7900]],
    ] as $currency => $amounts) {
        foreach ($manifest['tiers'] as $index => $tier) {
            expect([
                $tier[$currency]['regular']['month'], $tier[$currency]['founding']['month'],
                $tier[$currency]['regular']['year'], $tier[$currency]['founding']['year'],
            ])->toBe($amounts[$index]);
        }
    }
});

it('requires a verified publisher and current password to change enrollment', function (): void {
    $publisher = User::factory()->create();
    $publisher->roles()->attach(Role::query()->create(['name' => 'super-admin']));
    $url = '/admin/iq-commercial/catalog/founding-enrollment';
    $this->actingAs(User::factory()->create())->postJson($url, ['open' => false, 'password' => 'password'])
        ->assertForbidden();
    $this->actingAs($publisher)->postJson($url, ['open' => false, 'password' => 'wrong'])
        ->assertUnprocessable();
    $this->post($url, ['open' => false, 'password' => 'password'])->assertRedirect();
    $this->assertDatabaseHas('iq_referrals_launch_catalog', [
        'founding_enrollment' => false, 'founding_changed_by' => $publisher->id,
    ]);
    expect(app(ReferralsProLaunchCatalog::class)->overview()['salesEnabled'])->toBeFalse();
});

it('rejects an invalid automation credential or mode before contacting Stripe', function (): void {
    Http::fake();
    $token = str_repeat('k', 64);
    config(['services.iq.referrals_catalog_digest' => hash('sha256', $token)]);
    $endpoint = '/internal/referrals-launch-catalog';
    $this->postJson($endpoint)->assertForbidden();
    $this->withToken($token)->postJson($endpoint, [], ['X-Foomake-Catalog-Mode' => 'activate'])->assertUnprocessable();
    Http::assertNothingSent();
});

it('prepares eight inactive live schedules idempotently using the existing MRP seller', function (): void {
    app()->instance('env', 'production');
    config(['services.stripe.secret' => 'sk_live_fixture', 'services.stripe.subscription_price_id' => 'price_MrpFixture']);
    $catalog = app(ReferralsProLaunchCatalog::class);
    $account = 'acct_Fixture';
    $product = null;
    $prices = [];
    $writes = 0;
    $productId = 'prod_foomake_referrals_pro';
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use ($account, $productId, &$product, &$prices, &$writes) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/v1/account') {
            return Http::response(['object' => 'account', 'id' => $account, 'charges_enabled' => true]);
        }
        if ($path === '/v1/prices/price_MrpFixture') {
            return Http::response(['id' => 'price_MrpFixture', 'livemode' => true, 'type' => 'recurring']);
        }
        if ($path === "/v1/products/{$productId}") {
            return $product ? Http::response($product) : Http::response(['error' => ['code' => 'resource_missing']], 404);
        }
        if ($path === '/v1/products' && $request->method() === 'POST') {
            $writes++;
            expect($request['active'])->toBe('false');
            $product = [...$request->data(), 'active' => false, 'livemode' => true];

            return Http::response($product);
        }
        if ($path === '/v1/prices' && $request->method() === 'GET') {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $existing = $prices[$query['lookup_keys'][0]] ?? null;

            return Http::response(['data' => $existing ? [$existing] : [], 'has_more' => false]);
        }
        expect($path)->toBe('/v1/prices');
        expect($request->method())->toBe('POST');
        expect($request['active'])->toBe('false');
        expect($request->hasHeader('Idempotency-Key', $request['lookup_key']))->toBeTrue();
        $writes++;
        $price = [
            ...$request->data(),
            'active' => false, 'livemode' => true, 'id' => 'price_Fixture' . $writes,
            'recurring' => ['interval' => $request['recurring']['interval'], 'usage_type' => 'licensed', 'interval_count' => 1],
            'tiers' => array_map(fn (array $tier): array => [
                'unit_amount' => (int) $tier['unit_amount'],
                'up_to' => $tier['up_to'] === 'inf' ? null : (int) $tier['up_to'],
                'flat_amount' => null,
            ], $request['tiers']),
        ];
        $prices[$request['lookup_key']] = $price;

        return Http::response($price);
    });

    expect(fn () => $catalog->prepare(true))->toThrow(DomainException::class);
    expect($catalog->prepare(false)['price_schedules'])->toBe(0)
        ->and($writes)->toBe(0);
    expect($catalog->prepare(true)['price_schedules'])->toBe(8)
        ->and($writes)->toBe(9);
    expect($catalog->prepare(true)['sales_enabled'])->toBeFalse()
        ->and($writes)->toBe(9);
    expect($prices['referrals_pro_launch_v1_usd_founding_month']['tiers'][1]['unit_amount'])->toBe(950);
    expect($prices['referrals_pro_launch_v1_cad_regular_year']['tiers'][3]['unit_amount'])->toBe(11000);

    $saved = app(ReferralsProLaunchCatalog::class)->overview()['stripePrices'];
    DB::table('iq_referrals_launch_catalog')->update([
        'seller_id' => null, 'stripe_product_id' => null, 'verified_at' => null, 'prepared_at' => null,
        'stripe_prices' => json_encode(array_slice($saved, 0, 1, true), JSON_THROW_ON_ERROR), 'founding_enrollment' => false,
    ]);
    expect($catalog->recoverMappings(apply: false)['missing_price_mappings'])->toBe(7);
    expect($catalog->overview()['verifiedAt'])->toBeNull();
    expect($catalog->recoverMappings(apply: true)['catalog_write'])->toBeTrue()
        ->and($catalog->recoverMappings(apply: true)['catalog_write'])->toBeFalse()
        ->and($catalog->overview()['stripePrices'])->toBe($saved)
        ->and($catalog->overview()['foundingEnrollment'])->toBeFalse()
        ->and($writes)->toBe(9);

    unset($prices['referrals_pro_launch_v1_usd_founding_month']);
    expect(fn () => $catalog->recoverMappings(apply: true))->toThrow(DomainException::class)
        ->and($catalog->overview()['stripePrices'])->toBe($saved)
        ->and($writes)->toBe(9);
});
