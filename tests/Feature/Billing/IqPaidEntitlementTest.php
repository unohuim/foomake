<?php

declare(strict_types=1);

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('issues a bounded sandbox receipt only for the installation on the paid quote', function (): void {
    $seed = random_bytes(32);
    $public = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));
    config([
        'services.stripe.secret' => 'sk_test_fixture', 'services.stripe.webhook_secret' => 'whsec_test',
        'services.stripe.commercial_test_prices' => '{"cad":{"month":"price_fixture"}}',
        'services.iq.sandbox_receipt_seed' => base64_encode($seed),
    ]);
    $tenant = Tenant::factory()->create();
    $user = App\Models\User::factory()->create(['tenant_id' => $tenant->id]);
    $site = 'https://store.example.test/shop/';
    $uuid = (string) Str::uuid();
    $installation = (string) Str::uuid();
    $quote = (string) Str::uuid();
    $agreement = (string) Str::uuid();
    $now = now()->timestamp;
    $token = bin2hex(random_bytes(32));
    DB::table('iq_installations')->insert([
        'id' => $installation, 'tenant_id' => $tenant->id, 'installation_uuid' => $uuid,
        'site_url' => $site, 'site_digest' => hash('sha256', $site), 'environment' => 'production',
        'public_key' => base64_encode($public), 'access_digest' => hash('sha256', $token),
        'access_expires_at' => $now + 900, 'refresh_digest' => hash('sha256', 'refresh-fixture'),
        'refresh_expires_at' => $now + 900,
    ]);
    DB::table('iq_checkout_quotes')->insert([
        'installation_id' => $installation, 'id' => $quote, 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'installation_uuid' => $uuid,
        'idempotency_digest' => hash('sha256', 'id'), 'selection_digest' => hash('sha256', 'selection'),
        'price_id' => 'price_fixture', 'currency' => 'cad', 'interval' => 'month', 'quantity' => 1,
        'amount' => 1000, 'issued_at' => $now, 'expires_at' => $now + 600,
    ]);
    DB::table('commercial_billing_agreements')->insert([
        'id' => $agreement, 'tenant_id' => $tenant->id, 'product_id' => 'foomake-referrals-pro',
        'price_id' => 'price_fixture', 'currency' => 'cad', 'interval' => 'month', 'quantity' => 1,
        'stripe_checkout_id' => 'cs_test_fixture', 'source_quote_id' => $quote,
    ]);
    $request = ['product_id' => 'foomake-referrals', 'client_version' => '0.1.2',
        'supported_receipt_versions' => ['foomake-referrals-legacy-v1']];
    $path = '/api/commercial/v1/installation/entitlements';
    $context = '/api/commercial/v1/installation/context';
    $this->withToken($token)->postJson($path, $request)->assertOk()->assertJsonPath('status', 'denied');
    $this->getJson($context)->assertOk()->assertJsonPath('products', []);
    Http::fake(['api.stripe.com/v1/checkout/sessions/cs_test_fixture' => Http::response([
        'livemode' => false, 'subscription' => 'sub_test', 'customer' => 'cus_test', 'invoice' => 'in_test',
        'status' => 'complete', 'payment_status' => 'paid',
    ])]);
    $event = [
        'id' => 'evt_paid_quote', 'type' => 'invoice.payment_succeeded', 'created' => $now, 'livemode' => false,
        'data' => ['object' => [
            'id' => 'in_test', 'livemode' => false, 'status' => 'paid', 'amount_paid' => 1000, 'currency' => 'cad',
            'customer' => 'cus_test', 'parent' => ['subscription_details' => [
                'subscription' => 'sub_test', 'metadata' => ['foomake_commercial_agreement' => $agreement],
            ]],
            'lines' => ['has_more' => false, 'data' => [[
                'currency' => 'cad', 'quantity' => 1, 'amount' => 1000, 'pricing' => ['price_details' => ['price' => 'price_fixture']],
                'period' => ['end' => $now + 86400],
            ]]],
        ]],
    ];
    $deliver = function (array $event) use ($now) {
        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't=' . $now . ',v1='
            . hash_hmac('sha256', $now . '.' . $payload, 'whsec_test')];

        return $this->call('POST', '/billing/stripe/webhook', [], [], [], $headers, $payload);
    };
    $mismatch = $event;
    $mismatch['data']['object']['amount_paid'] = 999;
    $deliver($mismatch)->assertInternalServerError();
    $this->assertDatabaseCount('stripe_webhook_events', 0);
    $this->assertDatabaseCount('iq_commercial_allocations', 0);
    $uuid = (string) Str::uuid();
    DB::table('iq_installations')->where('id', $installation)->update(['installation_uuid' => $uuid]);
    $deliver($event)->assertOk();
    $deliver($event)->assertOk();
    $this->getJson($context)->assertOk()->assertJsonPath('products.0.product_id', 'foomake-referrals')
        ->assertJsonPath('products.0.slug', 'foomake-referrals-pro')->assertJsonPath('products.0.state', 'active');
    $lease = $this->postJson($path, $request)->assertOk()->assertJsonPath('status', 'active')->json('receipt');
    [$encoded, $signature] = explode('.', $lease);
    expect(sodium_crypto_sign_verify_detached(base64_decode($signature), $encoded, $public))->toBeTrue()
        ->and(json_decode(base64_decode($encoded), true)['exp'])->toBe($now + 86400)
        ->and(json_decode(base64_decode($encoded), true)['installation'])->toBe($uuid);
    $this->assertDatabaseCount('iq_commercial_allocations', 1);
    $this->postJson($path, [...$request, 'supported_receipt_versions' => ['unknown-v1']])
        ->assertServiceUnavailable()->assertJsonMissingPath('receipt');
    $root = sodium_crypto_sign_keypair();
    $releaseRoot = sodium_crypto_sign_keypair();
    config(['services.iq.publisher_roots' => [
        'entitlement' => base64_encode(sodium_crypto_sign_publickey($root)),
        'release' => base64_encode(sodium_crypto_sign_publickey($releaseRoot)),
    ]]);
    $this->postJson($path, $request)->assertServiceUnavailable()->assertJsonMissingPath('receipt');
    $set = static function (int $revision, string $status) use ($root, $public, $now): void {
        $payload = base64_encode(json_encode([
            'format_version' => 1, 'purpose' => 'keyset', 'issuer' => 'foomake.com', 'audience' => 'foomake-iq',
            'kid' => 'entitlement-root', 'issued_at' => $now, 'nbf' => $now, 'exp' => $now + 1800,
            'claims' => ['signing_purpose' => 'entitlement', 'revision' => $revision, 'keys' => [[
                'kid' => 'entitlement-online', 'use' => 'entitlement', 'status' => $status,
                'public_key_b64' => base64_encode($public), 'active_at' => $now, 'retire_at' => $now + 600,
            ]]],
        ], JSON_THROW_ON_ERROR));
        DB::table('iq_publisher_keysets')->insert([
            'purpose' => 'entitlement', 'revision' => $revision, 'expires_at' => $now + 1800,
            'envelope' => $payload . '.' . base64_encode(sodium_crypto_sign_detached($payload, sodium_crypto_sign_secretkey($root))),
            'approved_at' => now(),
        ]);
    };
    $set(1, 'active');
    $receipt = $this->postJson($path, $request)->assertOk()->json('receipt');
    expect(json_decode(base64_decode(explode('.', $receipt)[0]), true)['exp'])->toBe($now + 600);
    $set(2, 'retiring');
    $this->postJson($path, $request)->assertServiceUnavailable()->assertJsonMissingPath('receipt');
    $set(3, 'revoked');
    $this->postJson($path, $request)->assertServiceUnavailable()->assertJsonMissingPath('receipt');
    $otherToken = bin2hex(random_bytes(32));
    DB::table('iq_installations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'installation_uuid' => (string) Str::uuid(),
        'site_url' => 'https://other.example.test/', 'site_digest' => hash('sha256', 'https://other.example.test/'),
        'environment' => 'production', 'public_key' => base64_encode($public),
        'access_digest' => hash('sha256', $otherToken), 'access_expires_at' => $now + 900,
        'refresh_digest' => hash('sha256', 'other-refresh-fixture'), 'refresh_expires_at' => $now + 900,
    ]);
    $this->withToken($otherToken)->postJson($path, $request)->assertOk()
        ->assertJsonPath('status', 'denied')->assertJsonMissingPath('receipt');
    $this->getJson($context)->assertOk()->assertJsonPath('products', []);
    $this->withToken($token);
    DB::table('iq_installations')->where('id', $installation)->update(['revoked_at' => $now]);
    $this->postJson($path, $request)->assertForbidden();
    DB::table('iq_installations')->where('id', $installation)->update(['revoked_at' => null, 'access_expires_at' => $now + 2 * 86400]);
    $this->travel(1)->days();
    $this->postJson($path, $request)->assertOk()->assertJsonPath('status', 'denied')->assertJsonMissingPath('receipt');
    $this->getJson($context)->assertOk()->assertJsonPath('products.0.state', 'deactivated');
    config(['services.iq.publisher_roots' => []]);
    $firstFailure = now()->timestamp;
    $deadline = $firstFailure + 7 * 86400;
    DB::table('commercial_billing_agreements')->where('id', $agreement)->update([
        'renewal_failure_invoice_id' => 'in_renewal_fixture', 'renewal_failure_first_at' => $firstFailure,
        'renewal_failure_period_end' => $firstFailure + 30 * 86400,
    ]);
    DB::table('iq_installations')->where('id', $installation)->update(['access_expires_at' => $deadline + 600]);
    $grace = $this->postJson($path, $request)->assertOk()->assertJsonPath('status', 'grace')->json();
    expect(strtotime($grace['grace_ends_at']))->toBe($deadline)
        ->and(strtotime($grace['valid_until']))->toBe($deadline)
        ->and(json_decode(base64_decode(explode('.', $grace['receipt'])[0]), true)['exp'])->toBe($deadline);
    $this->getJson($context)->assertOk()->assertJsonPath('products.0.state', 'active');
    DB::table('commercial_billing_agreements')->where('id', $agreement)->update(['cancel_at_period_end' => true]);
    $this->postJson($path, $request)->assertOk()->assertJsonPath('status', 'denied');
    DB::table('commercial_billing_agreements')->where('id', $agreement)->update(['cancel_at_period_end' => false]);
    $this->travel(7)->days();
    $this->postJson($path, $request)->assertOk()->assertJsonPath('status', 'denied')->assertJsonMissingPath('receipt');
    $this->getJson($context)->assertOk()->assertJsonPath('products.0.state', 'deactivated');
});
