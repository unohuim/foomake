<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->withoutVite();
    $this->publisher = User::factory()->create();
    $this->publisher->roles()->attach(Role::query()->create(['name' => 'super-admin']));
    $this->catalogInput = [
        'password' => 'password',
        'slug' => 'foomake-referrals',
        'name' => 'Foomake Referrals',
        'description' => 'Run a referral program.',
        'features' => [],
        'images' => [],
        'visibility' => 'draft',
        'editions' => [[
            'slug' => 'foomake-referrals',
            'distribution' => 'directory',
            'commercial' => false,
            'dependency_slugs' => ['woocommerce'],
            'compatibility' => ['php' => '7.4', 'wp' => '7.1', 'wc' => '11.3'],
            'directory_url' => 'https://wordpress.org/plugins/foomake-referrals/',
        ]],
    ];
});

it('serves catalog JSON without authentication', function (): void {
    $this->getJson('/api/commercial/v1/catalog')->assertOk()->assertExactJson(['items' => []]);
});

it('requires login for the publisher editor', function (): void {
    $this->get('/admin/iq-commercial/catalog')->assertRedirect('/?auth=login');
});

it('rejects a tenant member reading the publisher catalog', function (): void {
    $this->actingAs(User::factory()->create())->get('/admin/iq-commercial/catalog')->assertForbidden();
});

it('rejects a tenant member creating a catalog record', function (): void {
    $this->actingAs(User::factory()->create())->postJson('/admin/iq-commercial/catalog', $this->catalogInput)
        ->assertForbidden();
});

it('requires a verified publisher even during the general verification grace period', function (): void {
    $this->publisher->forceFill(['email_verified_at' => null])->save();
    $this->actingAs($this->publisher)->get('/admin/iq-commercial/catalog')
        ->assertRedirect(route('verification.notice'));
    $this->postJson('/admin/iq-commercial/catalog', $this->catalogInput)->assertForbidden();
    $this->assertDatabaseCount('commercial_catalog_products', 0);
});

it('persists a draft from an authorized publisher', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', $this->catalogInput)->assertRedirect();
    $this->assertDatabaseHas('commercial_catalog_products', ['slug' => 'foomake-referrals', 'visibility' => 'draft']);
});

it('shows drafts in the publisher inventory', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', $this->catalogInput);
    $this->get('/admin/iq-commercial/catalog')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Iq/Catalog')->where('products.0.visibility', 'draft'));
});

it('excludes drafts from the public list', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', $this->catalogInput);
    $this->getJson('/api/commercial/v1/catalog')->assertExactJson(['items' => []]);
});

it('hides a draft by exact slug', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', $this->catalogInput);
    $this->getJson('/api/commercial/v1/catalog/foomake-referrals')->assertNotFound();
});

it('lists an explicitly published product', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', [
        ...$this->catalogInput, 'visibility' => 'published',
    ])->assertRedirect();
    $this->getJson('/api/commercial/v1/catalog?currency=CAD')->assertOk()
        ->assertJsonPath('items.0.slug', 'foomake-referrals')
        ->assertJsonPath('items.0.prices', []);
});

it('returns published edition requirements', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', [
        ...$this->catalogInput, 'visibility' => 'published',
    ]);
    $this->getJson('/api/commercial/v1/catalog/foomake-referrals')->assertOk()
        ->assertJsonPath('editions.0.dependency_slugs.0', 'woocommerce')
        ->assertJsonPath('editions.0.compatibility.php', '7.4');
});

it('returns coming soon products as visible without prices', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', [
        ...$this->catalogInput, 'visibility' => 'coming_soon',
    ]);
    $this->getJson('/api/commercial/v1/catalog/foomake-referrals')->assertOk()
        ->assertJsonPath('visibility', 'coming_soon')->assertJsonPath('prices', []);
});

it('does not expose a retired product publicly', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', [
        ...$this->catalogInput, 'visibility' => 'retired',
    ]);
    $this->getJson('/api/commercial/v1/catalog/foomake-referrals')->assertNotFound();
});

it('rejects an unknown currency', function (): void {
    $this->getJson('/api/commercial/v1/catalog?currency=EUR')->assertUnprocessable()->assertJsonPath('code', 'invalid_request');
});

it('rejects an unknown product status', function (): void {
    $this->actingAs($this->publisher)->postJson('/admin/iq-commercial/catalog', [
        ...$this->catalogInput, 'visibility' => 'paid',
    ])->assertUnprocessable()->assertJsonValidationErrors('visibility');
});

it('rejects a malformed slug', function (): void {
    $this->actingAs($this->publisher)->postJson('/admin/iq-commercial/catalog', [
        ...$this->catalogInput, 'slug' => '../referrals',
    ])->assertUnprocessable()->assertJsonValidationErrors('slug');
});

it('rejects duplicates of an existing product slug', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', $this->catalogInput);
    $this->postJson('/admin/iq-commercial/catalog', $this->catalogInput)
        ->assertUnprocessable()->assertJsonValidationErrors('slug');
});

it('rejects an external origin for a directory listing', function (): void {
    $input = $this->catalogInput;
    $input['editions'][0]['directory_url'] = 'https://example.test/plugins/referrals/';
    $this->actingAs($this->publisher)->postJson('/admin/iq-commercial/catalog', $input)
        ->assertUnprocessable()->assertJsonValidationErrors('editions.0.directory_url');
});

it('rejects a public directory link for a private edition', function (): void {
    $input = $this->catalogInput;
    $input['editions'][0]['distribution'] = 'private';
    $this->actingAs($this->publisher)->postJson('/admin/iq-commercial/catalog', $input)
        ->assertUnprocessable()->assertJsonValidationErrors('editions.0.directory_url');
});

it('rejects a paid directory edition', function (): void {
    $input = $this->catalogInput;
    $input['editions'][0]['commercial'] = true;
    $this->actingAs($this->publisher)->postJson('/admin/iq-commercial/catalog', $input)
        ->assertUnprocessable()->assertJsonValidationErrors('editions.0.commercial');
});

it('rejects catalog edits based on a stale version', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', $this->catalogInput);
    $this->putJson('/admin/iq-commercial/catalog/foomake-referrals', [
        ...$this->catalogInput, 'expected_revision' => 2,
    ])->assertConflict();
    $this->assertDatabaseHas('commercial_catalog_products', ['slug' => 'foomake-referrals', 'revision' => 0]);
});

it('makes a versioned edit visible in the next authorized read', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', $this->catalogInput);
    $this->put('/admin/iq-commercial/catalog/foomake-referrals', [
        ...$this->catalogInput, 'name' => 'Updated Referrals', 'visibility' => 'published', 'expected_revision' => 0,
    ])->assertRedirect();
    $this->getJson('/api/commercial/v1/catalog/foomake-referrals')->assertJsonPath('name', 'Updated Referrals');
    $this->assertDatabaseHas('commercial_catalog_products', ['slug' => 'foomake-referrals', 'revision' => 1]);
});

it('stores a publisher price draft without advertising it to IQ consumers', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', [
        ...$this->catalogInput, 'visibility' => 'published',
    ]);
    $this->post('/admin/iq-commercial/catalog/foomake-referrals/price-drafts', [
        'password' => 'password', 'expected_revision' => 0, 'tiers' => [[
            'currency' => 'CAD', 'interval' => 'month', 'minimum_sites' => 1,
            'maximum_sites' => null, 'unit_amount' => 2999,
        ]],
    ])->assertRedirect();

    $this->assertDatabaseHas('commercial_catalog_price_drafts', ['annual_suggested_discount_bps' => 2700]);
    $this->getJson('/api/commercial/v1/catalog/foomake-referrals')->assertJsonPath('prices', []);
});

it('opens a saved Pro price draft in the production publisher without exposing purchasing', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', [
        ...$this->catalogInput, 'visibility' => 'published',
    ])->assertRedirect();
    $this->post('/admin/iq-commercial/catalog', [
        ...$this->catalogInput,
        'slug' => 'foomake-referrals-pro',
        'name' => 'Foomake Referrals Pro',
        'editions' => [[
            'slug' => 'foomake-referrals-pro', 'distribution' => 'private', 'commercial' => true,
            'dependency_slugs' => ['foomake-referrals'],
            'compatibility' => ['php' => '7.4', 'wp' => '7.1', 'wc' => '11.3'],
        ]],
    ])->assertRedirect();
    $this->post('/admin/iq-commercial/catalog/foomake-referrals-pro/price-drafts', [
        'password' => 'password', 'expected_revision' => 0,
        'tiers' => [[
            'currency' => 'CAD', 'interval' => 'month', 'minimum_sites' => 1,
            'maximum_sites' => null, 'unit_amount' => 1000,
        ]],
    ])->assertRedirect();

    app()->instance('env', 'production');
    config(['services.stripe.commercial_test_prices' => '{"cad":{"month":"price_test_fixture"}}']);
    Http::preventStrayRequests();

    $this->get('/admin/iq-commercial/catalog?product=foomake-referrals-pro')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Iq/Catalog')
            ->where('selectedProductSlug', 'foomake-referrals-pro')
            ->where('sandboxPriceMode', false)
            ->where('products.1.priceDraft.tiers.0.currency', 'CAD'));
    foreach (['CAD', 'USD'] as $currency) {
        $this->getJson('/api/commercial/v1/catalog/foomake-referrals?currency=' . $currency)
            ->assertOk()->assertJsonPath('prices', []);
    }
    Http::assertNothingSent();
});

it('rejects overlapping pricing tiers within the same currency and interval', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', $this->catalogInput);
    $this->postJson('/admin/iq-commercial/catalog/foomake-referrals/price-drafts', [
        'password' => 'password', 'expected_revision' => 0, 'tiers' => [
            ['currency' => 'CAD', 'interval' => 'month', 'minimum_sites' => 1, 'maximum_sites' => 5, 'unit_amount' => 2900],
            ['currency' => 'CAD', 'interval' => 'month', 'minimum_sites' => 5, 'maximum_sites' => 10, 'unit_amount' => 2500],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors('tiers');
    $this->assertDatabaseCount('commercial_catalog_price_drafts', 0);
});

it('keeps independent currencies and intervals and calculates lower-total volume warnings', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', $this->catalogInput);
    $this->post('/admin/iq-commercial/catalog/foomake-referrals/price-drafts', [
        'password' => 'password', 'expected_revision' => 0, 'annual_suggested_discount_bps' => 2600,
        'tiers' => [
            ['currency' => 'CAD', 'interval' => 'month', 'minimum_sites' => 1, 'maximum_sites' => 4, 'unit_amount' => 2500],
            ['currency' => 'CAD', 'interval' => 'month', 'minimum_sites' => 5, 'maximum_sites' => null, 'unit_amount' => 1800],
            ['currency' => 'CAD', 'interval' => 'year', 'minimum_sites' => 1, 'maximum_sites' => null, 'unit_amount' => 21000],
            ['currency' => 'USD', 'interval' => 'month', 'minimum_sites' => 1, 'maximum_sites' => null, 'unit_amount' => 2400],
        ],
    ])->assertRedirect();

    $this->get('/admin/iq-commercial/catalog')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('products.0.priceDraft.tiers', 4)
        ->where('products.0.priceDraft.annual_suggested_discount_bps', 2600)
        ->where('products.0.priceDraft.warnings.0.previous_total', 10000)
        ->where('products.0.priceDraft.warnings.0.next_total', 9000));
});

it('does not overwrite an existing price draft when its revision is stale', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', $this->catalogInput);
    $payload = ['password' => 'password', 'expected_revision' => 0, 'tiers' => [
        ['currency' => 'USD', 'interval' => 'year', 'minimum_sites' => 1, 'maximum_sites' => null, 'unit_amount' => 21600],
    ]];
    $this->post('/admin/iq-commercial/catalog/foomake-referrals/price-drafts', $payload)->assertRedirect();
    $this->postJson('/admin/iq-commercial/catalog/foomake-referrals/price-drafts', $payload)->assertConflict();
    $this->assertDatabaseCount('commercial_catalog_price_drafts', 1);
});

it('rejects a cursor with no catalog ordering key', function (): void {
    $cursor = rtrim(strtr(base64_encode(json_encode(['_pointsToNextItems' => true], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    $this->getJson('/api/commercial/v1/catalog?cursor=' . $cursor)->assertUnprocessable()
        ->assertJsonPath('code', 'invalid_request');
});

it('rejects malformed catalog cursor payloads', function (): void {
    foreach (['true', '{"id":1}', '{"id":1,"_pointsToNextItems":"yes"}', '{"id":[1],"_pointsToNextItems":true}'] as $payload) {
        $cursor = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        $this->getJson('/api/commercial/v1/catalog?cursor=' . $cursor)->assertUnprocessable()
            ->assertJsonPath('code', 'invalid_request');
    }
});

it('returns a continuation cursor for the next advertised product', function (): void {
    $this->actingAs($this->publisher)->post('/admin/iq-commercial/catalog', [
        ...$this->catalogInput, 'visibility' => 'published',
    ]);
    $this->post('/admin/iq-commercial/catalog', [
        ...$this->catalogInput, 'slug' => 'foomake-iq', 'visibility' => 'coming_soon',
    ])->assertRedirect();
    $cursor = $this->getJson('/api/commercial/v1/catalog?limit=1')->assertOk()
        ->assertJsonPath('items.0.slug', 'foomake-referrals')->json('next_cursor');
    expect($cursor)->not->toBeNull();
    $this->getJson('/api/commercial/v1/catalog?limit=1&cursor=' . rawurlencode($cursor))
        ->assertOk()->assertJsonPath('items.0.slug', 'foomake-iq');
});

it('keeps public machine catalog requests out of visitor attribution', function (): void {
    $this->getJson('/api/commercial/v1/catalog')->assertOk()
        ->assertCookieMissing('foomake_visitor_id');
    $this->assertDatabaseCount('visitor_attributions', 0);
});
