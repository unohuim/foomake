<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use App\Support\Billing\CommercialStripeBilling;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('fulfills a client purchase once without turning the client installation into an agency workspace', function (): void {
    $this->freezeTime();
    config(['services.stripe.secret' => 'sk_test_fixture', 'services.stripe.webhook_secret' => 'whsec_agency_fixture',
        'services.stripe.commercial_test_prices' => '{"cad":{"month":"price_fixture"}}']);
    $owner = User::factory()->create();
    $owner->roles()->attach(Role::firstOrCreate(['name' => 'admin']));
    $another = User::factory()->create();
    $foreign = (string) Str::uuid();
    DB::table('iq_agency_clients')->insert(['id' => $foreign, 'tenant_id' => $another->tenant_id, 'name' => 'Foreign client']);
    $now = now()->timestamp;
    $site = (string) Str::uuid();
    $uuid = (string) Str::uuid();
    $url = 'https://client-shop.example.test/';
    DB::table('iq_installations')->insert(['id' => $site, 'installation_uuid' => $uuid, 'tenant_id' => $owner->tenant_id,
        'site_url' => $url, 'site_digest' => hash('sha256', $url), 'environment' => 'production', 'public_key' => str_repeat('x', 44),
        'access_digest' => hash('sha256', 'agency-site'), 'access_expires_at' => $now + 900,
        'refresh_digest' => hash('sha256', 'agency-refresh'), 'refresh_expires_at' => $now + 900]);
    $proof = bin2hex(random_bytes(32));
    $actor = static function (?string $quote = null) use ($owner, $now, $url, $uuid, $proof): string {
        $token = bin2hex(random_bytes(32));
        DB::table('iq_human_sessions')->insert(['challenge_id' => (string) Str::uuid(), 'tenant_id' => $owner->tenant_id,
            'user_id' => $owner->id, 'installation_uuid' => $uuid, 'site_url' => $url, 'token_digest' => hash('sha256', $token),
            'expires_at' => $now + 900, 'sensitive_action' => $quote ? 'startCheckout' : null, 'sensitive_target' => $quote,
            'sensitive_digest' => $quote ? hash('sha256', $proof) : null, 'sensitive_expires_at' => $quote ? $now + 600 : null]);

        return $token;
    };
    Http::preventStrayRequests();
    Http::fake([
        'https://api.stripe.com/v1/prices/price_fixture*' => Http::response(['id' => 'price_fixture', 'livemode' => false,
            'active' => true, 'currency' => 'cad', 'recurring' => ['interval' => 'month'], 'tiers_mode' => 'volume',
            'tiers' => [['up_to' => null, 'unit_amount' => 1250]]]),
        'https://api.stripe.com/v1/checkout/sessions/cs_test_agency' => Http::response(['livemode' => false, 'customer' => 'cus_test',
            'subscription' => 'sub_test', 'invoice' => 'in_test', 'status' => 'complete', 'payment_status' => 'paid']),
        'https://api.stripe.com/v1/checkout/sessions' => Http::response(['livemode' => false, 'id' => 'cs_test_agency',
            'url' => 'https://checkout.stripe.com/c/pay/cs_test_agency']),
    ]);
    $base = '/api/commercial/v1/checkout';
    $selection = ['product_id' => 'foomake-referrals', 'edition_slug' => 'foomake-referrals-pro', 'currency' => 'CAD',
        'interval' => 'month', 'production_sites' => 2, 'intended_for' => 'client'];
    $key = ['Idempotency-Key' => 'first-client-agency-quote'];
    $this->withToken($actor())->postJson($base . '/quotes', $selection + ['client_id' => $foreign], $key)->assertForbidden();
    $quote = $this->postJson($base . '/quotes', $selection + ['new_client' => ['name' => 'Orchard Workshop']], $key)
        ->assertCreated()->assertJsonPath('amount_due', 2500)->json('id');
    $this->postJson($base . '/quotes', $selection + ['new_client' => ['name' => 'Changed']], $key)->assertConflict();
    $this->withToken($actor($quote))->postJson($base . '/quotes/' . $quote . '/session', [], [
        'Idempotency-Key' => 'first-client-agency-start', 'X-Commercial-Authorization' => $proof,
    ])->assertCreated();
    $this->assertDatabaseHas('tenants', ['id' => $owner->tenant_id, 'iq_agency_enabled' => false]);
    $this->assertDatabaseCount('iq_agency_clients', 1);
    $agreement = DB::table('commercial_billing_agreements')->where('tenant_id', $owner->tenant_id)->firstOrFail();
    $invoice = ['id' => 'in_test', 'livemode' => false, 'status' => 'paid', 'amount_paid' => 2500, 'currency' => 'cad',
        'customer' => 'cus_test', 'parent' => ['subscription_details' => ['subscription' => 'sub_test',
            'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $agreement->id]]],
        'lines' => ['has_more' => false, 'data' => [['currency' => 'cad', 'quantity' => 2, 'amount' => 2500,
            'pricing' => ['price_details' => ['price' => 'price_fixture']], 'period' => ['end' => $now + 86400]]]]];
    $event = ['id' => 'evt_paid_agency', 'created' => $now, 'type' => 'invoice.payment_succeeded', 'livemode' => false, 'data' => ['object' => $invoice]];
    $payload = json_encode($event, JSON_THROW_ON_ERROR);
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't=' . $now . ',v1='
        . hash_hmac('sha256', $now . '.' . $payload, 'whsec_agency_fixture')];
    foreach (range(1, 2) as $attempt) {
        $this->call('POST', '/billing/stripe/webhook', [], [], [], $headers, $payload)->assertOk();
    }
    $client = DB::table('iq_agency_clients')->where('tenant_id', $owner->tenant_id)->firstOrFail();
    expect($client->name)->toBe('Orchard Workshop');
    $this->assertDatabaseCount('iq_agency_clients', 2);
    $this->assertDatabaseHas('tenants', ['id' => $owner->tenant_id, 'iq_agency_enabled' => true]);
    $this->assertDatabaseHas('iq_installations', ['id' => $site, 'agency_client_id' => $client->id, 'agency_management_revision' => null]);
    $this->assertDatabaseHas('iq_commercial_allocations', ['agreement_id' => $agreement->id, 'installation_id' => $site]);
    $this->getJson($base . '/operations/' . $quote)->assertOk()->assertExactJson(['id' => $quote, 'state' => 'succeeded']);
    $this->getJson('/api/commercial/v1/iq/agency/clients')->assertForbidden();
    $this->postJson($base . '/quotes', $selection + ['new_client' => ['name' => 'Other client']], $key)->assertForbidden();
});
