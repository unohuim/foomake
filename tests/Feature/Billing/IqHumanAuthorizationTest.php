<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use App\Notifications\IqVerificationCode;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Notification::fake();
    $this->installation = (string) Str::uuid();
    $this->verifier = bin2hex(random_bytes(32));
    $this->base = '/api/commercial/v1/iq/human-auth/requests';
    $this->email = 'iq-merchant@example.test';
    $this->startIq = fn () => $this->postJson($this->base, [
        'email' => $this->email,
        'purpose' => 'create_account',
        'site_url' => 'https://store.example.test/shop/',
        'installation_uuid' => $this->installation,
        'challenge_verifier_hash' => hash('sha256', $this->verifier),
    ], ['Idempotency-Key' => (string) Str::uuid()]);
    $this->getIqCode = function (): string {
        $code = '';
        Notification::assertSentOnDemand(IqVerificationCode::class, function (IqVerificationCode $notification) use (&$code): bool {
            $code = $notification->code;

            return true;
        });
        expect($code)->toMatch('/^[0-9]{6}$/D');

        return $code;
    };
});

it('enrolls a verified identity once and does not start an MRP trial', function (): void {
    $challenge = ($this->startIq)()->assertCreated()->json('id');
    $code = ($this->getIqCode)();
    $proof = $this->postJson("$this->base/$challenge/email-verifications", [
        'code' => $code, 'challenge_verifier' => $this->verifier,
    ], ['Idempotency-Key' => 'verify-enroll-test'])->assertOk()->json('exchange_proof');
    $input = ['exchange_proof' => $proof, 'challenge_verifier' => $this->verifier];
    $this->postJson("$this->base/$challenge/exchange", $input + ['installation_uuid' => (string) Str::uuid()], [
        'Idempotency-Key' => 'wrong-installation-test',
    ])->assertConflict();
    $exchange = $this->postJson("$this->base/$challenge/exchange", $input + ['installation_uuid' => $this->installation], [
        'Idempotency-Key' => 'exchange-enroll-test',
    ])->assertCreated()->assertJsonPath('account.email_verified', true)->assertJsonPath('account.website_activation_status', 'activated')
        ->assertJsonMissingPath('commercial_authorization');
    $this->getJson('/api/commercial/v1/iq/human-session')->assertForbidden();
    $this->withToken($exchange->json('access_token'))->getJson('/api/commercial/v1/iq/human-session')->assertOk()
        ->assertJsonPath('account.website_activation_status', 'activated')->assertJsonMissingPath('access_token');
    $this->assertDatabaseCount('iq_website_account_emails', 1);
    $this->assertDatabaseHas('iq_website_account_emails', ['kind' => 'welcome']);
    $this->postJson("$this->base/$challenge/exchange", $input + ['installation_uuid' => $this->installation], [
        'Idempotency-Key' => 'copy-proof-replay-test',
    ])->assertConflict();
    $this->postJson("$this->base/$challenge/exchange", $input + ['installation_uuid' => $this->installation], [
        'Idempotency-Key' => 'exchange-enroll-test',
    ])->assertCreated()->assertJsonPath('access_token', $exchange->json('access_token'));
    $this->withToken($exchange->json('access_token'))->deleteJson('/api/commercial/v1/iq/human-session', [], [
        'Idempotency-Key' => 'revoke-human-test',
    ])->assertOk();
    $this->postJson("$this->base/$challenge/exchange", $input + ['installation_uuid' => $this->installation], [
        'Idempotency-Key' => 'exchange-enroll-test',
    ])->assertConflict();
    expect(User::query()->count())->toBe(1)->and(Tenant::query()->sole()->trial_ends_at)->toBeNull();
});

it('reuses an existing verified identity and rejects an unverified account without creating a tenant', function (): void {
    $original = User::factory()->create(['email' => $this->email, 'email_verified_at' => null]);
    $challenge = ($this->startIq)()->assertCreated()->json('id');
    $proof = $this->postJson("$this->base/$challenge/email-verifications", [
        'code' => ($this->getIqCode)(), 'challenge_verifier' => $this->verifier,
    ], ['Idempotency-Key' => 'existing-verify-attempt'])->assertOk()->json('exchange_proof');
    $input = ['exchange_proof' => $proof, 'challenge_verifier' => $this->verifier, 'installation_uuid' => $this->installation];
    $this->postJson("$this->base/$challenge/exchange", $input, ['Idempotency-Key' => 'existing-exchange'])->assertConflict();
    $original->forceFill(['email_verified_at' => now()])->save();
    $this->postJson("$this->base/$challenge/exchange", $input, ['Idempotency-Key' => 'existing-exchange'])
        ->assertCreated()->assertJsonPath('account.user_id', (string) $original->id)
        ->assertJsonPath('account.website_activation_status', 'activated');
    expect(User::query()->count())->toBe(1)->and(Tenant::query()->count())->toBe(1);
});

it('enforces the resend cooldown and the five-failure challenge budget', function (): void {
    $this->freezeTime();
    $challenge = ($this->startIq)()->assertCreated()->json('id');
    ($this->startIq)()->assertTooManyRequests()->assertHeader('Retry-After', '60');
    $code = ($this->getIqCode)();
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->postJson("$this->base/$challenge/email-verifications", [
            'code' => $code === '000000' ? '111111' : '000000', 'challenge_verifier' => $this->verifier,
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertConflict();
    }
    $this->postJson("$this->base/$challenge/email-verifications", [
        'code' => $code, 'challenge_verifier' => $this->verifier,
    ], ['Idempotency-Key' => 'correct-after-limit'])->assertConflict();
    expect(User::query()->count())->toBe(0);
});

it('rejects codes at expiry and caps delivery requests per normalized account', function (): void {
    $challenge = ($this->startIq)()->assertCreated()->json('id');
    $code = ($this->getIqCode)();
    $this->travel(10)->minutes();
    $this->postJson("$this->base/$challenge/email-verifications", [
        'code' => $code, 'challenge_verifier' => $this->verifier,
    ], ['Idempotency-Key' => 'expired-code-test'])->assertConflict();
    $this->email = strtoupper($this->email);
    for ($i = 0; $i < 4; $i++) {
        ($this->startIq)()->assertCreated();
        $this->travel(61)->seconds();
    }
    ($this->startIq)()->assertTooManyRequests();
});

it('does not send a verification code through a logging mail transport', function (): void {
    config(['mail.default' => 'failover']);
    ($this->startIq)()->assertServiceUnavailable();
    Notification::assertNothingSent();
});

it('drops expired verification material while retaining the active delivery budget', function (): void {
    $old = ($this->startIq)()->assertCreated()->json('id');
    $this->travel(61)->minutes();
    $active = ($this->startIq)()->assertCreated()->json('id');

    $this->artisan('iq:prune-human-authorization')->assertSuccessful();

    $this->assertDatabaseMissing('iq_auth_challenges', ['id' => $old]);
    $this->assertDatabaseHas('iq_auth_challenges', ['id' => $active]);
    expect(DB::table('iq_auth_accounts')->count())->toBe(1);
});

it('issues tenant-targeted authorization for the active installation and scopes billing readback', function (): void {
    $this->freezeTime();
    $user = User::factory()->create(['email' => $this->email]);
    $user->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'admin']));
    $foreign = Tenant::factory()->create();
    $site = 'https://store.example.test/shop/';
    $parent = bin2hex(random_bytes(32));
    $device = bin2hex(random_bytes(32));
    DB::table('iq_installations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $user->tenant_id, 'installation_uuid' => $this->installation,
        'site_url' => $site, 'site_digest' => hash('sha256', $site), 'environment' => 'production',
        'public_key' => str_repeat('x', 44), 'access_digest' => hash('sha256', $device), 'access_expires_at' => now()->timestamp + 900,
        'refresh_digest' => hash('sha256', 'billing-read-fixture'), 'refresh_expires_at' => now()->timestamp + 900,
    ]);
    DB::table('iq_human_sessions')->insert([
        'challenge_id' => (string) Str::uuid(), 'tenant_id' => $user->tenant_id, 'user_id' => $user->id,
        'installation_uuid' => $this->installation, 'site_url' => $site,
        'token_digest' => hash('sha256', $parent), 'expires_at' => now()->timestamp + 900,
    ]);
    $agreement = (string) Str::uuid();
    foreach ([$user->tenant_id => $agreement, $foreign->id => (string) Str::uuid()] as $tenant => $id) {
        DB::table('commercial_billing_agreements')->insert([
            'id' => $id, 'tenant_id' => $tenant, 'product_id' => 'foomake-referrals-pro', 'price_id' => 'price_fixture',
            'currency' => 'cad', 'interval' => 'month', 'quantity' => 2, 'paid_through' => now()->timestamp + 3600,
        ]);
    }
    $billing = '/api/commercial/v1/billing/subscriptions';
    $this->withToken($device)->getJson($billing)->assertForbidden();
    $this->withToken($parent)->getJson($billing)->assertForbidden();
    $intent = [
        'email' => $this->email, 'purpose' => 'step_up', 'site_url' => $site, 'installation_uuid' => $this->installation,
        'challenge_verifier_hash' => hash('sha256', $this->verifier), 'action_id' => 'listSubscriptions',
        'target_ref' => (string) $user->tenant_id,
    ];
    $this->postJson($this->base, [...$intent, 'target_ref' => (string) $foreign->id],
        ['Idempotency-Key' => 'foreign-billing-target'])->assertForbidden();
    $challenge = $this->postJson($this->base, $intent, ['Idempotency-Key' => 'own-billing-target'])->assertCreated()->json('id');
    $proof = $this->postJson("$this->base/$challenge/email-verifications", [
        'code' => ($this->getIqCode)(), 'challenge_verifier' => $this->verifier,
    ], ['Idempotency-Key' => 'verify-billing-readback'])->assertOk()->json('exchange_proof');
    $session = $this->postJson("$this->base/$challenge/exchange", [
        'exchange_proof' => $proof, 'challenge_verifier' => $this->verifier, 'installation_uuid' => $this->installation,
    ], ['Idempotency-Key' => 'exchange-billing-readback'])->assertCreated()
        ->assertJsonPath('authorized_action', 'listSubscriptions')->assertJsonPath('target_ref', (string) $user->tenant_id);
    $this->withToken($session->json('access_token'))->getJson($billing)->assertOk()
        ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $agreement)->assertJsonPath('items.0.status', 'active')
        ->assertJsonMissingPath('items.0.stripe_subscription_id');
    DB::table('commercial_billing_agreements')->where('id', $agreement)->update([
        'paid_through' => now()->timestamp - 60,
        'renewal_failure_first_at' => now()->timestamp - 60,
        'renewal_failure_invoice_id' => 'in_readback_fixture',
        'renewal_failure_period_end' => now()->addMonth()->timestamp,
    ]);
    $this->getJson($billing)->assertOk()->assertJsonPath('items.0.status', 'grace')
        ->assertJsonPath('items.0.grace_ends_at', now()->subMinute()->addDays(7)->utc()->toIso8601String());
    DB::table('commercial_billing_agreements')->where('id', $agreement)->update([
        'paid_through' => now()->timestamp - 7 * 86400, 'renewal_failure_first_at' => now()->timestamp - 7 * 86400,
        'renewal_payment_pending' => true,
    ]);
    $this->getJson($billing)->assertOk()->assertJsonPath('items.0.status', 'pending')->assertJsonMissingPath('items.0.grace_ends_at');
    $this->travel(600)->seconds();
    $this->getJson($billing)->assertForbidden();
    $this->flushHeaders()->actingAs($user)->getJson($billing)->assertOk()->assertJsonPath('items.0.id', $agreement);
});

it('creates an IQ billing portal only after a tenant-targeted portal approval', function (): void {
    $this->freezeTime();
    config(['services.stripe.secret' => 'sk_test_fixture', 'services.stripe.commercial_test_prices' => '{}',
        'services.stripe.commercial_test_portal' => 'bpc_fixture']);
    $user = User::factory()->create();
    $user->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'admin']));
    $site = 'https://portal.example.test/';
    $token = bin2hex(random_bytes(32));
    $approval = bin2hex(random_bytes(32));
    $challenge = (string) Str::uuid();
    DB::table('iq_installations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $user->tenant_id, 'installation_uuid' => $this->installation,
        'site_url' => $site, 'site_digest' => hash('sha256', $site), 'environment' => 'production',
        'public_key' => str_repeat('x', 44), 'access_digest' => hash('sha256', 'billing-portal-installation'),
        'access_expires_at' => now()->timestamp + 900, 'refresh_digest' => hash('sha256', 'billing-portal-refresh'),
        'refresh_expires_at' => now()->timestamp + 900,
    ]);
    DB::table('iq_human_sessions')->insert([
        'challenge_id' => $challenge, 'tenant_id' => $user->tenant_id, 'user_id' => $user->id,
        'installation_uuid' => $this->installation, 'site_url' => $site,
        'token_digest' => hash('sha256', $token), 'expires_at' => now()->timestamp + 900,
        'sensitive_action' => 'createBillingPortal', 'sensitive_target' => (string) $user->tenant_id,
        'sensitive_digest' => hash('sha256', $approval), 'sensitive_expires_at' => now()->timestamp + 600,
    ]);
    DB::table('commercial_billing_agreements')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $user->tenant_id, 'product_id' => 'foomake-referrals-pro',
        'price_id' => 'price_fixture', 'currency' => 'cad', 'interval' => 'month', 'quantity' => 1, 'stripe_customer_id' => 'cus_fixture',
    ]);
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    \Illuminate\Support\Facades\Http::fake([
        'https://api.stripe.com/v1/billing_portal/sessions' => \Illuminate\Support\Facades\Http::response([
            'url' => 'https://billing.stripe.com/sandbox-fixture', 'customer' => 'cus_fixture', 'livemode' => false,
        ]),
    ]);
    $endpoint = '/api/commercial/v1/billing/portal';
    $key = ['Idempotency-Key' => 'portal-recovery-request'];
    $this->withToken($token)->postJson($endpoint, [], $key)->assertForbidden();
    $headers = $key + ['X-Commercial-Authorization' => $approval];
    $this->postJson($endpoint, [], [...$headers, 'X-Commercial-Authorization' => str_repeat('f', 64)])->assertForbidden();
    $mrp = Tenant::factory()->create(['billing_provider_customer_id' => 'cus_fixture']);
    $this->postJson($endpoint, [], $headers)->assertServiceUnavailable();
    \Illuminate\Support\Facades\Http::assertNothingSent();
    $mrp->forceFill(['billing_provider_customer_id' => null])->save();
    $this->postJson($endpoint, [], $headers)->assertCreated()->assertJsonPath('operation_id', $challenge);
    $this->postJson($endpoint, [], $headers)->assertCreated()->assertJsonPath('url', 'https://billing.stripe.com/sandbox-fixture');
    $this->postJson($endpoint, [], [...$headers, 'Idempotency-Key' => 'different-portal-request'])->assertConflict();
    \Illuminate\Support\Facades\Http::assertSentCount(2);
    $outbound = \Illuminate\Support\Facades\Http::recorded()->map(fn ($pair) => $pair[0]);
    expect($outbound[0]['customer'])->toBe('cus_fixture')
        ->and($outbound[0]->header('Idempotency-Key'))->toBe($outbound[1]->header('Idempotency-Key'));
    $this->travel(600)->seconds();
    $this->postJson($endpoint, [], $headers)->assertForbidden();
});
