<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\Role;
use App\Notifications\IqVerificationCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->user->roles()->attach(Role::firstOrCreate(['name' => 'admin'])->id);
    $this->site = 'https://store.example.test/shop/';
    $this->uuid = (string) Str::uuid();
    $this->token = bin2hex(random_bytes(32));
    $this->key = sodium_crypto_sign_keypair();
    $this->public = base64_encode(sodium_crypto_sign_publickey($this->key));
    $this->base = '/api/commercial/v1/iq/enrollment';
    DB::table('iq_human_sessions')->insert([
        'challenge_id' => (string) Str::uuid(), 'tenant_id' => $this->user->tenant_id, 'user_id' => $this->user->id,
        'installation_uuid' => $this->uuid, 'site_url' => $this->site, 'token_digest' => hash('sha256', $this->token),
        'expires_at' => now()->addMinutes(15)->timestamp,
    ]);
    $this->claim = [
        'site_url' => $this->site, 'installation_uuid' => $this->uuid, 'public_key' => $this->public,
        'environment' => 'production',
    ];
    $this->signIq = fn (array $challenge, string $action, string $requestNonce): string => base64_encode(
        sodium_crypto_sign_detached(json_encode([
            'foomake-iq-enrollment-v1', $action, $challenge['id'], $challenge['nonce'], $requestNonce,
            $this->site, $this->uuid, 'production', '', '', hash('sha256', base64_decode($this->public)), $challenge['deadline'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), sodium_crypto_sign_secretkey($this->key))
    );
});

it('requires signed installation-key possession and exchanges proof only once', function (): void {
    $challenge = $this->withToken($this->token)->postJson($this->base, $this->claim)->assertCreated()->json();
    $requestNonce = bin2hex(random_bytes(16));
    $poll = ['request_nonce' => $requestNonce, 'signature' => ($this->signIq)($challenge, 'poll', $requestNonce)];
    $this->withToken(bin2hex(random_bytes(32)))->postJson("$this->base/{$challenge['id']}/proof", $poll)->assertForbidden();
    $foreignUser = User::factory()->create();
    $foreignUser->roles()->attach(Role::firstOrCreate(['name' => 'admin'])->id);
    $foreignToken = bin2hex(random_bytes(32));
    DB::table('iq_human_sessions')->insert([
        'challenge_id' => (string) Str::uuid(), 'tenant_id' => $foreignUser->tenant_id, 'user_id' => $foreignUser->id,
        'installation_uuid' => $this->uuid, 'site_url' => $this->site, 'token_digest' => hash('sha256', $foreignToken),
        'expires_at' => now()->addMinutes(15)->timestamp,
    ]);
    $this->withToken($foreignToken)->postJson("$this->base/{$challenge['id']}/proof", $poll)->assertForbidden();
    $proof = $this->withToken($this->token)->postJson("$this->base/{$challenge['id']}/proof", $poll)
        ->assertOk()->json('exchange_proof');
    $this->postJson("$this->base/{$challenge['id']}/proof", $poll)->assertConflict();
    $nonce = bin2hex(random_bytes(16));
    $input = ['request_nonce' => $nonce, 'signature' => ($this->signIq)($challenge, 'exchange', $nonce), 'exchange_proof' => $proof];
    $issued = $this->postJson("$this->base/{$challenge['id']}/exchange", $input)->assertCreated()->json();
    $this->postJson("$this->base/{$challenge['id']}/exchange", $input)->assertCreated()
        ->assertJsonPath('access_token', $issued['access_token']);
    $this->assertDatabaseCount('iq_website_account_emails', 1);
    $this->assertDatabaseHas('iq_website_account_emails', [
        'user_id' => $this->user->id, 'kind' => 'connection', 'site_url' => $this->site,
    ]);
    $replay = bin2hex(random_bytes(16));
    $this->postJson("$this->base/{$challenge['id']}/exchange", [
        'request_nonce' => $replay, 'signature' => ($this->signIq)($challenge, 'exchange', $replay), 'exchange_proof' => $proof,
    ])->assertConflict();
    $this->withToken($issued['access_token'])->getJson('/api/commercial/v1/installation/context')
        ->assertOk()->assertJsonPath('site_url', $this->site)->assertJsonPath('products', []);

    $old = hash('sha256', $issued['refresh_token']);
    $rotationNonce = bin2hex(random_bytes(16));
    $rotation = ['id' => $issued['installation_id'], 'deadline' => now()->timestamp + 180,
        'nonce' => hash('sha256', $old . ':' . $rotationNonce)];
    $request = [
        'installation_id' => $issued['installation_id'], 'refresh_token' => $issued['refresh_token'],
        'request_nonce' => $rotationNonce, 'deadline' => $rotation['deadline'],
        'signature' => ($this->signIq)($rotation, 'rotate', $rotationNonce),
    ];
    $next = $this->postJson('/api/commercial/v1/iq/installation-rotation', $request)->assertOk()->json();
    expect($next['refresh_token'])->not->toBe($issued['refresh_token']);
    $this->postJson('/api/commercial/v1/iq/installation-rotation', $request)->assertOk()
        ->assertJsonPath('access_token', $next['access_token']);
    $this->withToken($issued['access_token'])->getJson('/api/commercial/v1/installation/context')->assertForbidden();
    $target = $issued['installation_id'];
    $remote = "/api/commercial/v1/installations/$target/credentials";
    $website = $this->withToken($this->token)->postJson('/api/commercial/v1/iq/website-verification', ['persistent' => true])
        ->assertCreated()->assertJsonMissingPath('expires_at')->json('verification_token');
    $this->deleteJson($remote)->assertForbidden();

    Notification::fake();
    $verifier = bin2hex(random_bytes(32));
    $base = '/api/commercial/v1/iq/human-auth/requests';
    $start = $this->postJson($base, [
        'email' => $this->user->email, 'purpose' => 'step_up', 'installation_uuid' => $this->uuid,
        'site_url' => $this->site, 'action_id' => 'revokeInstallationCredential', 'target_ref' => $target,
        'challenge_verifier_hash' => hash('sha256', $verifier),
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('id');
    $code = '';
    Notification::assertSentOnDemand(IqVerificationCode::class, function ($notice) use (&$code): bool {
        $code = $notice->code;

        return true;
    });
    $stepProof = $this->postJson("$base/$start/email-verifications", [
        'code' => $code, 'challenge_verifier' => $verifier,
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->json('exchange_proof');
    $step = $this->postJson("$base/$start/exchange", [
        'exchange_proof' => $stepProof, 'challenge_verifier' => $verifier, 'installation_uuid' => $this->uuid,
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json();
    $headers = ['X-Commercial-Authorization' => $step['commercial_authorization'], 'Idempotency-Key' => (string) Str::uuid()];
    $this->withToken($step['access_token'])->deleteJson('/api/commercial/v1/installations/' . Str::uuid() . '/credentials', [], $headers)
        ->assertForbidden();
    $this->deleteJson($remote, [], $headers)->assertOk();
    $this->deleteJson($remote, [], $headers)->assertOk();
    $this->deleteJson($remote, [], ['Idempotency-Key' => (string) Str::uuid()] + $headers)->assertConflict();
    $this->withToken($website)->getJson('/api/commercial/v1/iq/website-verification')->assertForbidden();
    $this->withToken($next['access_token']);
    $this->getJson('/api/commercial/v1/installation/context')->assertForbidden();
    $this->postJson('/api/commercial/v1/iq/installation-rotation', $request)->assertForbidden();
    $this->assertDatabaseHas('iq_installation_audits', [
        'installation_id' => $target, 'actor_id' => $this->user->id, 'action' => 'human_revoked',
    ]);
});

it('refuses unsafe destinations, wrong context and expired challenges before the probe', function (): void {
    $this->withToken($this->token)->postJson($this->base, ['site_url' => 'https://name:pass@store.example.test/'] + $this->claim)
        ->assertUnprocessable();
    $this->postJson($this->base, ['installation_uuid' => (string) Str::uuid()] + $this->claim)->assertForbidden();
    $challenge = $this->postJson($this->base, $this->claim)->assertCreated()->json();
    $nonce = bin2hex(random_bytes(16));
    $this->travel(10)->minutes();
    $this->postJson("$this->base/{$challenge['id']}/proof", [
        'request_nonce' => $nonce, 'signature' => ($this->signIq)($challenge, 'poll', $nonce),
    ])->assertConflict();
});

it('reports a missing declared installation only to the verified enrollment session', function (): void {
    $recovery = $this->claim + ['reconnect' => true];
    $this->postJson($this->base, $recovery)->assertForbidden();
    $this->withToken($this->token)->postJson($this->base, $recovery)->assertNotFound()
        ->assertJsonPath('code', 'installation_missing');
    $this->assertDatabaseCount('iq_installation_enrollments', 0);
    $this->postJson($this->base, $this->claim)->assertCreated()->assertJsonMissingPath('reconnect');
    DB::table('iq_human_sessions')->update(['recovery_consumed_at' => now()->timestamp]);
    $this->postJson($this->base, $recovery)->assertConflict();
});

it('enrolls a private installation without DNS or an operator pin', function (): void {
    $this->site = 'http://127.0.0.1:48202/';
    $this->claim['site_url'] = $this->site;
    $this->claim['environment'] = 'development';
    DB::table('iq_human_sessions')->update(['site_url' => $this->site]);
    $this->withToken($this->token)->postJson($this->base, $this->claim)->assertCreated();
});

it('reconnects the same tenant allocation and rejects stale parallel and superseded credentials', function (): void {
    $sign = static function (array $challenge, array $claim, string $key, string $action, string $nonce): array {
        return ['request_nonce' => $nonce, 'signature' => base64_encode(sodium_crypto_sign_detached(json_encode([
            'foomake-iq-enrollment-v1', $action, $challenge['id'], $challenge['nonce'], $nonce, $claim['site_url'],
            $claim['installation_uuid'], $claim['environment'], '', '',
            hash('sha256', base64_decode($claim['public_key'])), $challenge['deadline'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), sodium_crypto_sign_secretkey($key)))];
    };
    $prepare = function (string $token, array $claim, string $key) use ($sign): array {
        $challenge = $this->withToken($token)->postJson($this->base, $claim)->assertCreated()->json();
        $proof = $this->postJson("$this->base/{$challenge['id']}/proof",
            $sign($challenge, $claim, $key, 'poll', bin2hex(random_bytes(16))))->assertOk()->json('exchange_proof');

        return ["$this->base/{$challenge['id']}/exchange",
            $sign($challenge, $claim, $key, 'exchange', bin2hex(random_bytes(16))) + ['exchange_proof' => $proof]];
    };
    $context = '/api/commercial/v1/installation/context';
    [$path, $payload] = $prepare($this->token, $this->claim, $this->key);
    $first = $this->postJson($path, $payload)->assertCreated()->json();
    $tenant = $this->user->tenant_id;
    $agreement = (string) Str::uuid();
    DB::table('commercial_billing_agreements')->insert([
        'id' => $agreement, 'tenant_id' => $tenant, 'product_id' => 'foomake-referrals-pro',
        'price_id' => 'price_fixture', 'currency' => 'usd', 'interval' => 'month', 'quantity' => 1,
        'paid_through' => now()->addMonth()->timestamp,
    ]);
    DB::table('iq_commercial_allocations')->insert([
        'agreement_id' => $agreement, 'installation_id' => $first['installation_id'], 'issued_at' => now()->timestamp,
    ]);
    $newSession = function (User $user, string $uuid): string {
        $token = bin2hex(random_bytes(32));
        DB::table('iq_human_sessions')->insert([
            'challenge_id' => (string) Str::uuid(), 'tenant_id' => $user->tenant_id, 'user_id' => $user->id,
            'installation_uuid' => $uuid, 'site_url' => $this->site, 'token_digest' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(15)->timestamp,
        ]);

        return $token;
    };

    $other = User::factory()->create();
    $other->roles()->attach(Role::firstOrCreate(['name' => 'admin'])->id);
    $outside = [...$this->claim, 'installation_uuid' => (string) Str::uuid()];
    $foreign = $newSession($other, $outside['installation_uuid']);
    $this->withToken($foreign)->postJson($this->base, $outside + ['reconnect' => true])
        ->assertNotFound()->assertJsonPath('code', 'installation_missing');

    $new = sodium_crypto_sign_keypair();
    $replacement = [...$this->claim, 'installation_uuid' => (string) Str::uuid(),
        'public_key' => base64_encode(sodium_crypto_sign_publickey($new)), 'reconnect' => true];
    $human = $newSession($this->user, $replacement['installation_uuid']);
    [$nextPath, $nextBody] = $prepare($human, $replacement, $new);
    [$stalePath, $staleBody] = $prepare($human, $replacement, $new);
    $next = $this->postJson($nextPath, $nextBody)->assertCreated()->assertJsonPath('installation_id', $first['installation_id'])->json();
    $this->postJson($nextPath, $nextBody)->assertCreated()->assertJsonPath('access_token', $next['access_token']);
    $this->postJson($stalePath, $staleBody)->assertConflict();
    $this->withToken($this->token)->postJson($path, $payload)->assertForbidden();
    $this->withToken($first['access_token'])->getJson($context)->assertForbidden();
    $this->withToken($next['access_token'])->getJson($context)->assertOk()->assertJsonPath('products.0.state', 'active');
    $nonce = bin2hex(random_bytes(16));
    $oldRotation = ['id' => $first['installation_id'], 'deadline' => now()->addMinutes(2)->timestamp,
        'nonce' => hash('sha256', hash('sha256', $first['refresh_token']) . ':' . $nonce)];
    $this->postJson('/api/commercial/v1/iq/installation-rotation',
        $sign($oldRotation, $this->claim, $this->key, 'rotate', $nonce) + [
            'installation_id' => $first['installation_id'], 'refresh_token' => $first['refresh_token'],
            'deadline' => $oldRotation['deadline'],
        ])->assertForbidden();
    $this->assertDatabaseCount('iq_installations', 1);
    $this->assertDatabaseCount('iq_commercial_allocations', 1);
    $this->assertDatabaseCount('iq_website_account_emails', 1);
    $this->assertDatabaseHas('iq_website_account_emails', ['user_id' => $this->user->id, 'kind' => 'connection']);
    $this->assertDatabaseHas('iq_installation_audits', ['installation_id' => $first['installation_id'], 'action' => 'reconnected']);
    $outsideKey = sodium_crypto_sign_keypair();
    $outside['public_key'] = base64_encode(sodium_crypto_sign_publickey($outsideKey));
    [$outsidePath, $outsideBody] = $prepare($foreign, $outside, $outsideKey);
    $outsideCredentials = $this->postJson($outsidePath, $outsideBody)->assertCreated()->json();
    expect($outsideCredentials['installation_id'])->not->toBe($first['installation_id']);
    $this->withToken($outsideCredentials['access_token'])->getJson($context)->assertOk()->assertJsonPath('products', []);

});

it('starts a sandbox checkout only after step-up for the exact own-tenant quote', function (): void {
    config([
        'services.stripe.secret' => 'sk_test_fixture',
        'services.stripe.commercial_test_prices' => '{"usd":{"month":"price_fixture"}}',
    ]);
    DB::table('iq_installations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->user->tenant_id, 'installation_uuid' => $this->uuid,
        'site_url' => $this->site, 'site_digest' => hash('sha256', $this->site), 'environment' => 'production',
        'public_key' => $this->public, 'access_digest' => hash('sha256', 'site-fixture'),
        'access_expires_at' => now()->addMinutes(15)->timestamp, 'refresh_digest' => hash('sha256', 'refresh-fixture'),
        'refresh_expires_at' => now()->addDays(90)->timestamp,
    ]);
    Http::fake([
        'api.stripe.com/v1/prices/price_fixture*' => Http::response([
            'id' => 'price_fixture', 'livemode' => false, 'active' => true, 'tiers_mode' => 'volume',
            'currency' => 'usd', 'recurring' => ['interval' => 'month'],
            'tiers' => [['up_to' => 4, 'unit_amount' => 1000, 'flat_amount' => null],
                ['up_to' => null, 'unit_amount' => 900, 'flat_amount' => null]],
        ]),
        'api.stripe.com/v1/checkout/sessions' => Http::response([
            'id' => 'cs_test_iq', 'livemode' => false, 'url' => 'https://checkout.stripe.com/fixture',
        ]),
    ]);
    Notification::fake();
    $headers = ['Idempotency-Key' => (string) Str::uuid()];
    $selection = ['product_id' => 'foomake-referrals', 'edition_slug' => 'foomake-referrals-pro',
        'currency' => 'USD', 'interval' => 'month', 'production_sites' => 5, 'intended_for' => 'own_business'];
    $base = '/api/commercial/v1/checkout';
    $quote = $this->withToken($this->token)->postJson("$base/quotes", $selection, $headers)
        ->assertCreated()->assertJsonPath('amount_due', 4500)->json('id');
    $this->postJson("$base/quotes/$quote/session", [], $headers)->assertForbidden();
    $auth = '/api/commercial/v1/iq/human-auth/requests';
    $verifier = bin2hex(random_bytes(32));
    $challenge = $this->postJson($auth, [
        'email' => $this->user->email, 'purpose' => 'step_up', 'site_url' => $this->site,
        'installation_uuid' => $this->uuid, 'action_id' => 'startCheckout', 'target_ref' => $quote,
        'challenge_verifier_hash' => hash('sha256', $verifier),
    ], $headers)->assertCreated()->json('id');
    $code = '';
    Notification::assertSentOnDemand(IqVerificationCode::class, function ($notice) use (&$code): bool {
        $code = $notice->code;

        return true;
    });
    $proof = $this->postJson("$auth/$challenge/email-verifications", [
        'code' => $code, 'challenge_verifier' => $verifier,
    ], $headers)->assertOk()->json('exchange_proof');
    $human = $this->postJson("$auth/$challenge/exchange", [
        'exchange_proof' => $proof, 'challenge_verifier' => $verifier, 'installation_uuid' => $this->uuid,
    ], $headers)->assertCreated()->json();
    $headers['X-Commercial-Authorization'] = $human['commercial_authorization'];
    $this->withToken($human['access_token'])->postJson("$base/quotes/$quote/session", [], $headers)
        ->assertCreated()->assertJsonPath('operation_id', $quote);
    $this->postJson("$base/quotes/$quote/session", [], $headers)->assertCreated();
    $this->getJson("$base/operations/$quote")->assertOk()->assertJsonPath('state', 'pending');
    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/checkout/sessions')
        && parse_url($request['success_url'], PHP_URL_PATH) === '/iq/checkout/return'
        && $request['success_url'] === $request['cancel_url']);
    $this->get('/iq/checkout/return?return_url=https://untrusted.example.test')
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertDontSee('untrusted.example.test');
});
