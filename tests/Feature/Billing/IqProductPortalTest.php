<?php

declare(strict_types=1);

use App\Models\CommercialCatalogProduct;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\TenancyRolesPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

it('reports free installation inventory independently of licenses and limits it to the authorized tenant', function (): void {
    $this->withoutVite();
    $this->seed(TenancyRolesPermissionsSeeder::class);
    $owner = User::factory()->create();
    $owner->tenant->update(['trial_ends_at' => null]);
    $owner->roles()->attach(Role::query()->firstOrCreate(['name' => 'admin']));
    $other = User::factory()->create();
    $other->tenant->update(['trial_ends_at' => null]);
    $other->roles()->attach(Role::query()->firstOrCreate(['name' => 'admin']));
    $token = Str::random(32);
    $token = hash('sha256', $token);
    $id = (string) Str::uuid();
    $site = 'https://test-store.example/';
    DB::table('iq_installations')->insert([
        'id' => $id, 'tenant_id' => $owner->tenant_id, 'installation_uuid' => (string) Str::uuid(),
        'site_url' => $site, 'site_digest' => hash('sha256', $site), 'environment' => 'production',
        'public_key' => base64_encode(str_repeat(chr(1), 32)),
        'access_digest' => hash('sha256', $token), 'access_expires_at' => now()->addHour()->timestamp,
        'refresh_digest' => hash('sha256', 'refresh'), 'refresh_expires_at' => now()->addDay()->timestamp,
    ]);
    $endpoint = '/api/commercial/v1/installation/product-inventory';
    $report = ['products' => [['slug' => 'foomake-referrals', 'version' => '0.30.4', 'active' => true]]];
    $this->putJson($endpoint, $report)->assertForbidden();
    $this->withToken($token)->putJson($endpoint, $report + ['tenant_id' => $other->tenant_id])->assertUnprocessable();
    $this->withToken($token)->putJson($endpoint, $report)->assertOk();

    $this->actingAs($owner)->get('/iq')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Iq/Index')->has('portalProducts', 2)
        ->where('portalProducts.0.slug', 'foomake-iq')
        ->where('portalProducts.1.slug', 'foomake-referrals')
        ->where('portalProducts.1.installations.0.version', '0.30.4')
        ->where('portalProducts.1.installations.0.active', true));
    $this->actingAs($other)->get('/iq')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('portalProducts', 0));
    DB::table('iq_installations')->where('id', $id)->update(['revoked_at' => now()->timestamp]);
    $this->withToken($token)->putJson($endpoint, $report)->assertForbidden();
    $this->actingAs($owner)->get('/iq')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('portalProducts', 0));
});

it('shows the web application and only advertised products in Discover, and surfaces actual trials', function (): void {
    $this->withoutVite();
    $this->seed(TenancyRolesPermissionsSeeder::class);
    $owner = User::factory()->create();
    $owner->tenant->update(['trial_ends_at' => null]);
    $owner->roles()->attach(Role::query()->firstOrCreate(['name' => 'admin']));
    CommercialCatalogProduct::query()->create([
        'slug' => 'private-plugin', 'name' => 'Private plugin', 'description' => 'Still in development.',
        'visibility' => 'draft', 'images' => [], 'features' => [], 'editions' => [],
    ]);
    $this->actingAs($owner)->get('/iq/discover')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('portalProducts.0.slug', 'foomake-iq')
        ->where('portalProducts.0.visibility', 'coming_soon')
        ->where('portalProducts.1.slug', 'foomake-mrp')
        ->where('portalProducts.1.platforms.0', 'Web App'));
    $this->post('/admin/billing/mrp-trial', ['password' => 'password'])->assertRedirect('/dashboard');
    $this->actingAs($owner->fresh())->get('/iq/subscriptions')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('portalSubscriptions', 1)
        ->where('portalSubscriptions.0.slug', 'foomake-mrp')
        ->where('portalSubscriptions.0.state', 'Trial active')
        ->where('portalSubscriptions.0.trialEnds', now()->addDays(7)->toDateString()));
});

it('lists provider-confirmed purchases with renewal terms and supports multiple platform badges', function (): void {
    $this->withoutVite();
    $this->seed(TenancyRolesPermissionsSeeder::class);
    $owner = User::factory()->create();
    $owner->tenant->update(['trial_ends_at' => null]);
    $owner->roles()->attach(Role::query()->where('name', 'admin')->firstOrFail());
    CommercialCatalogProduct::query()->create([
        'slug' => 'foomake-referrals-pro', 'name' => 'Foomake Referrals Pro', 'description' => 'Approved premium product.',
        'visibility' => 'published', 'images' => [], 'features' => [], 'editions' => [],
        'platforms' => ['woocommerce', 'wordpress'],
    ]);
    DB::table('commercial_billing_agreements')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $owner->tenant_id, 'product_id' => 'foomake-referrals-pro',
        'currency' => 'cad', 'interval' => 'year', 'quantity' => 2, 'paid_through' => now()->addMonth()->timestamp,
        'price_id' => 'price_fixture', 'stripe_subscription_id' => 'sub_fixture', 'last_paid_invoice_id' => 'in_fixture',
    ]);
    $this->actingAs($owner)->get('/iq')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('portalProducts', 1)
        ->where('portalProducts.0.platforms', ['WooCommerce', 'WordPress'])
        ->where('portalProducts.0.state', 'Active')
        ->has('portalProducts.0.installations', 0));
    $this->get('/iq/subscriptions')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('portalSubscriptions.0.interval', 'year')
        ->where('portalSubscriptions.0.currency', 'CAD')
        ->where('portalSubscriptions.0.seats', 2)
        ->where('portalSubscriptions.0.periodLabel', 'Next renewal')
        ->missing('portalSubscriptions.0.stripe_subscription_id'));
});
