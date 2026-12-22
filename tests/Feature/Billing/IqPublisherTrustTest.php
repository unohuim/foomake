<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;

it('publishes root-signed public keysets with monotonic rotation and permanent revocation', function (): void {
    $this->freezeTime();
    $releaseRoot = sodium_crypto_sign_keypair();
    $entitlementRoot = sodium_crypto_sign_keypair();
    config(['services.iq.publisher_roots' => [
        'release' => base64_encode(sodium_crypto_sign_publickey($releaseRoot)),
        'entitlement' => base64_encode(sodium_crypto_sign_publickey($entitlementRoot)),
    ]]);
    $operator = User::factory()->create(['password' => bcrypt('publisher-password')]);
    $operator->roles()->attach(Role::firstOrCreate(['name' => 'super-admin'])->id);
    $path = '/admin/iq-commercial/trust/release';
    $endpoint = '/api/commercial/v1/trust/keysets/release';
    $now = now()->timestamp;
    $key = fn (string $kid, string $status): array => [
        'kid' => $kid, 'use' => 'release', 'status' => $status,
        'active_at' => $now, 'retire_at' => $now + 86400,
        'public_key_b64' => base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())),
    ];
    $current = $key('release-1', 'active');
    $replacement = $key('release-2', 'active');
    $envelope = function (int $revision, array $keys, ?string $signer = null) use ($releaseRoot, $now): string {
        $encoded = base64_encode(json_encode([
            'format_version' => 1, 'purpose' => 'keyset', 'issuer' => 'foomake.com', 'audience' => 'foomake-iq',
            'kid' => 'release-root', 'issued_at' => $now, 'nbf' => $now, 'exp' => $now + 86400,
            'claims' => ['signing_purpose' => 'release', 'revision' => $revision, 'keys' => $keys],
        ], JSON_THROW_ON_ERROR));

        return $encoded . '.' . base64_encode(sodium_crypto_sign_detached(
            $encoded,
            sodium_crypto_sign_secretkey($signer ?? $releaseRoot)
        ));
    };
    $upload = fn (string $signed) => $this->postJson($path, ['signed_keyset' => $signed, 'password' => 'publisher-password']);
    $one = $envelope(1, [$current]);
    $this->getJson($endpoint)->assertNotFound();
    $upload($one)->assertUnauthorized();
    $this->actingAs(User::factory()->create());
    $upload($one)->assertForbidden();
    $this->actingAs($operator);
    config(['services.iq.prepared_keysets' => ['release' => $one, 'entitlement' => $one]]);
    $this->get('/admin/iq-commercial')->assertInertia(fn ($page) => $page
        ->component('Iq/Commercial')
        ->has('preparedKeysets', 1)
        ->where('preparedKeysets.0.purpose', 'release')
        ->where('preparedKeysets.0.revision', 1)
        ->where('preparedKeysets.0.signed_keyset', $one)
        ->where('preparedKeysets.0.url', $path));
    $this->postJson($path, ['signed_keyset' => $one, 'password' => 'wrong-password'])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->getJson($endpoint)->assertNotFound();
    $upload($envelope(1, [$current], $entitlementRoot))->assertUnprocessable();
    $upload($one)->assertCreated()->assertJsonPath('revision', 1);
    $upload($one)->assertOk();
    $this->get('/admin/iq-commercial')->assertInertia(fn ($page) => $page->has('preparedKeysets', 0));
    $overlap = $envelope(2, [[...$current, 'status' => 'retiring'], $replacement]);
    $upload($overlap)->assertCreated();
    $upload($one)->assertConflict();
    $revoked = $envelope(3, [[...$current, 'status' => 'revoked'], $replacement]);
    $upload($revoked)->assertCreated();
    $upload($envelope(4, [$current, $replacement]))->assertConflict();
    $this->getJson($endpoint)->assertOk()->assertJsonPath('signed_keyset', $revoked);
    $this->travel(1)->days();
    $this->getJson($endpoint)->assertNotFound();
});
