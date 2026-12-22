<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

it('shows scoped publisher aggregates from paid access and retained first enrollments', function (): void {
    $this->withoutVite();
    $this->travelTo(now('UTC')->setDate(2026, 12, 19)->startOfDay());
    $owner = User::factory()->create();
    $owner->roles()->attach(Role::query()->create(['name' => 'super-admin']));
    $merchant = User::factory()->create();

    $site = (string) Str::uuid();
    $website = 'https://store.example.test/';
    DB::table('iq_installations')->insert([
        'id' => $site, 'tenant_id' => $merchant->tenant_id, 'installation_uuid' => (string) Str::uuid(),
        'site_url' => $website, 'site_digest' => hash('sha256', $website), 'environment' => 'production',
        'public_key' => base64_encode(str_repeat(chr(1), 32)),
        'access_digest' => hash('sha256', 'fixture-access'), 'access_expires_at' => now()->addHour()->timestamp,
        'refresh_digest' => hash('sha256', 'fixture-refresh'), 'refresh_expires_at' => now()->addDay()->timestamp,
    ]);

    foreach (['enrolled', 'reconnected'] as $action) {
        DB::table('iq_installation_audits')->insert([
            'installation_id' => $site, 'action' => $action, 'occurred_at' => now()->subDay()->timestamp,
            'actor_id' => $merchant->id,
        ]);
    }

    $agreement = (string) Str::uuid();
    foreach ([[1, $agreement, 'referrals-pro', now()->addMonth()->timestamp],
        [2, (string) Str::uuid(), 'example-pro', now()->subDay()->timestamp]] as [$number, $id, $product, $end]) {
        DB::table('commercial_billing_agreements')->insert([
            'id' => $id, 'tenant_id' => $merchant->tenant_id, 'product_id' => $product,
            'price_id' => 'price_fixture', 'currency' => 'cad', 'interval' => 'month', 'quantity' => 1,
            'stripe_subscription_id' => 'sub_fixture_' . $number, 'last_paid_invoice_id' => 'in_fixture_' . $number,
            'paid_through' => $end,
        ]);
    }
    DB::table('iq_commercial_allocations')->insert([
        'agreement_id' => $agreement, 'installation_id' => $site, 'issued_at' => now()->subDay()->timestamp,
    ]);

    $this->actingAs($merchant)->get('/admin/iq-commercial')->assertForbidden();
    $this->get('/admin/iq-commercial/installations/' . $site)->assertForbidden();
    $this->actingAs($owner)->get('/admin/iq-commercial')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Iq/Commercial')
        ->where('summary.subscriptions', 1)
        ->where('summary.customers', 1)
        ->where('summary.sites', 1)
        ->where('summary.subscriptionGroups.0.currency', 'cad')
        ->where('summary.siteInventory.0.site_url', $website)
        ->where('summary.enrollmentTrend.26.count', 1)
        ->where('summary.enrollmentTrend.27.count', 0)
        ->missing('summary.siteInventory.0.access_digest')
        ->missing('summary.recurringRevenue'));
    $this->get('/admin/iq-commercial/installations?scope=paid')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Iq/Installations')->where('installations.total', 1));
    $this->get('/admin/iq-commercial/installations/' . $site)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selected.domain', 'store.example.test')
            ->where('selected.accountEmail', $merchant->email)
            ->where('selected.assignments.0.state', 'Paid through')
            ->where('selected.connection', 'Authorized')
            ->missing('selected.assignments.0.stripe_subscription_id')
            ->missing('selected.access_digest'));
});
