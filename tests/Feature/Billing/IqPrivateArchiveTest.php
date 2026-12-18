<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use App\Support\Billing\IqDeclaredSite;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

it('grants immutable private bytes only to the entitled site and invalidates prior grants after recovery', function (): void {
    $this->travelTo(Carbon::parse('2026-12-18T23:59:00Z'));
    $archive = tempnam(sys_get_temp_dir(), 'fm-private-archive-');
    $zip = new ZipArchive();
    $zip->open($archive, ZipArchive::OVERWRITE);
    $zip->addFromString('foomake-referrals-pro/readme.txt', 'private release fixture');
    $zip->close();
    try {
        $hash = hash_file('sha256', $archive);
        config([
            'app.url' => 'https://foomake.com',
            'services.stripe.secret' => 'sk_test_fixture',
            'services.iq.sandbox_archive' => json_encode([
                'id' => 'referrals-pro-1', 'path' => $archive, 'version' => '0.12.1',
                'sha256' => $hash, 'size' => filesize($archive),
                'compatibility' => ['php' => '7.4', 'wp' => '6.5', 'wc' => '8.5', 'free' => '0.30.1'],
                'changelog' => 'Isolated test release.',
            ], JSON_THROW_ON_ERROR),
        ]);
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'admin'])->id);
        $site = 'https://example.test/';
        $uuid = (string) Str::uuid();
        $installation = (string) Str::uuid();
        $agreement = (string) Str::uuid();
        $now = now()->timestamp;
        $token = bin2hex(random_bytes(32));
        DB::table('iq_human_sessions')->insert([
            'challenge_id' => (string) Str::uuid(), 'tenant_id' => $user->tenant_id, 'user_id' => $user->id,
            'installation_uuid' => $uuid, 'site_url' => $site, 'token_digest' => hash('sha256', $token),
            'expires_at' => $now + 900,
        ]);
        DB::table('iq_installations')->insert([
            'id' => $installation, 'tenant_id' => $user->tenant_id, 'installation_uuid' => $uuid,
            'site_url' => $site, 'site_digest' => IqDeclaredSite::digest($user->tenant_id, $site),
            'environment' => 'production', 'public_key' => str_repeat('k', 44),
            'access_digest' => hash('sha256', 'fixture'), 'access_expires_at' => $now + 900,
            'refresh_digest' => hash('sha256', 'refresh-fixture'), 'refresh_expires_at' => $now + 900,
        ]);
        DB::table('commercial_billing_agreements')->insert([
            'id' => $agreement, 'tenant_id' => $user->tenant_id, 'product_id' => 'foomake-referrals-pro',
            'price_id' => 'price_fixture', 'currency' => 'cad', 'interval' => 'month', 'quantity' => 1,
            'paid_through' => $now + 3600,
        ]);
        $releases = '/api/commercial/v1/releases';
        $grantPath = $releases . '/referrals-pro-1/download';
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $this->postJson($grantPath, [], $headers)->assertForbidden();
        $this->withToken($token)->postJson($grantPath, [], $headers)->assertForbidden();
        DB::table('iq_commercial_allocations')->insert([
            'agreement_id' => $agreement, 'installation_id' => $installation, 'issued_at' => $now,
        ]);
        $this->getJson($releases . '?product_id=foomake-referrals&channel=stable')->assertOk()
            ->assertJsonPath('items.0.sha256', $hash)->assertJsonMissingPath('items.0.path');
        $grant = $this->postJson($grantPath, [], $headers)->assertCreated()->assertJsonPath('artifact_sha256', $hash)->json();
        $this->postJson($grantPath, [], $headers)->assertCreated()->assertJsonPath('url', $grant['url']);
        $url = parse_url($grant['url'], PHP_URL_PATH);
        $this->withHeaders(['Authorization' => ''])->get($url . '0')->assertNotFound();
        $download = $this->get($url)->assertOk()->assertDownload('foomake-referrals-pro-0.12.1.zip');
        expect(hash('sha256', $download->streamedContent()))->toBe($hash);
        $originalBytes = file_get_contents($archive);
        file_put_contents($archive, substr_replace($originalBytes, 'X', 5, 1));
        clearstatcache(true, $archive);
        $this->get($url)->assertNotFound();
        file_put_contents($archive, $originalBytes);
        DB::table('iq_installations')->where('id', $installation)->increment('connection_revision');
        $this->get($url)->assertNotFound();
        $this->withToken($token)->postJson($grantPath, [], $headers)->assertConflict();
        $next = $this->postJson($grantPath, [], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('url');
        $registered = (string) Str::uuid();
        Storage::fake('commercial-private');
        Storage::disk('commercial-private')->put('iq-releases/' . $registered . '.zip', $originalBytes);
        DB::table('iq_publisher_releases')->insert([
            'id' => $registered, 'product_id' => 'foomake-referrals', 'version' => '0.12.2',
            'sha256' => $hash, 'size' => strlen($originalBytes),
            'compatibility' => '{"php":"7.4","wp":"6.5","wc":"8.5","free":"0.30.1","iq":"0.1.6"}',
            'changelog' => 'Publisher-managed ZIP', 'status' => 'published',
            'request_digest' => hash('sha256', 'registered'), 'input_digest' => hash('sha256', 'input'),
            'uploaded_at' => now(), 'released_at' => now(),
        ]);
        DB::table('iq_publisher_channels')->insert(['product_id' => 'foomake-referrals', 'channel' => 'beta', 'release_id' => $registered]);
        $this->getJson($releases . '?product_id=foomake-referrals&channel=beta')->assertOk()->assertJsonPath('items.0.id', $registered);
        $publishedGrant = $this->postJson($releases . '/' . $registered . '/download', [], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()->json('url');
        $publishedUrl = parse_url($publishedGrant, PHP_URL_PATH);
        $this->get($publishedUrl)->assertOk()->assertDownload('foomake-referrals-pro-0.12.2.zip');
        DB::table('iq_publisher_channels')->insert(['product_id' => 'foomake-referrals', 'channel' => 'stable', 'release_id' => $registered]);
        $root = sodium_crypto_sign_keypair();
        $entitlementRoot = sodium_crypto_sign_keypair();
        $seed = random_bytes(32);
        $releasePair = sodium_crypto_sign_seed_keypair($seed);
        $releasePublic = sodium_crypto_sign_publickey($releasePair);
        config([
            'services.iq.sandbox_release_seed' => base64_encode($seed),
            'services.iq.publisher_roots' => [
                'release' => base64_encode(sodium_crypto_sign_publickey($root)),
                'entitlement' => base64_encode(sodium_crypto_sign_publickey($entitlementRoot)),
            ],
        ]);
        $keyset = base64_encode(json_encode([
            'format_version' => 1, 'purpose' => 'keyset', 'issuer' => 'foomake.com', 'audience' => 'foomake-iq',
            'kid' => 'release-root', 'issued_at' => $now, 'nbf' => $now, 'exp' => $now + 1800,
            'claims' => ['signing_purpose' => 'release', 'revision' => 1, 'keys' => [[
                'kid' => 'release-active', 'use' => 'release', 'status' => 'active',
                'public_key_b64' => base64_encode($releasePublic), 'active_at' => $now,
                'retire_at' => $now + 1800,
            ]]],
        ], JSON_THROW_ON_ERROR));
        DB::table('iq_publisher_keysets')->insert([
            'purpose' => 'release', 'revision' => 1, 'expires_at' => $now + 1800,
            'envelope' => $keyset . '.' . base64_encode(sodium_crypto_sign_detached($keyset, sodium_crypto_sign_secretkey($root))),
            'approved_at' => now(),
        ]);
        $manifestPath = '/api/commercial/v1/installation/manifests';
        $request = ['product_id' => 'foomake-referrals', 'installed_version' => '0.12.1',
            'compatibility' => ['php' => '8.3', 'wp' => '7.1', 'wc' => '11.2', 'free' => '0.30.4', 'iq' => '0.1.6'],
            'supported_manifest_versions' => ['legacy_ed25519'], 'trigger' => 'manual'];
        $manifestKey = ['Idempotency-Key' => (string) Str::uuid()];
        $this->postJson($manifestPath, $request, $manifestKey)->assertForbidden();
        $installationToken = bin2hex(random_bytes(32));
        DB::table('iq_installations')->where('id', $installation)->update(['access_digest' => hash('sha256', $installationToken)]);
        $this->withToken($installationToken)->postJson($manifestPath, [...$request, 'installed_version' => '0.12.3'], $manifestKey)
            ->assertOk()->assertJsonPath('status', 'current');
        $this->postJson($manifestPath, [...$request, 'compatibility' => [...$request['compatibility'], 'free' => '0.29.0']], $manifestKey)
            ->assertOk()->assertJsonPath('status', 'blocked');
        $this->postJson($manifestPath, [...$request, 'compatibility' => [...$request['compatibility'], 'iq' => '0.1.5']], $manifestKey)
            ->assertOk()->assertJsonPath('status', 'blocked');
        $withoutIq = array_diff_key($request['compatibility'], ['iq' => true]);
        $this->postJson($manifestPath, [...$request, 'compatibility' => $withoutIq], $manifestKey)
            ->assertOk()->assertJsonPath('status', 'blocked');
        $this->postJson($manifestPath, [...$request, 'trigger' => 'automatic'], $manifestKey)
            ->assertOk()->assertJsonPath('reason_code', 'manual_approval_required');
        $this->postJson($manifestPath, [...$request, 'trigger' => 'force'], $manifestKey)->assertUnprocessable();
        $manifest = $this->postJson($manifestPath, $request, $manifestKey)->assertOk()->assertJsonPath('status', 'available')->json('envelope');
        [$payload, $signature] = explode('.', $manifest);
        expect(sodium_crypto_sign_verify_detached(base64_decode($signature), $payload, $releasePublic))->toBeTrue();
        $package = json_decode(base64_decode($payload), true, flags: JSON_THROW_ON_ERROR);
        expect($package['sha256'])->toBe($hash);
        $updateUrl = parse_url($package['url'], PHP_URL_PATH);
        $this->withHeaders(['Authorization' => ''])->get($updateUrl)->assertOk()->assertDownload('foomake-referrals-pro-0.12.2.zip');
        DB::table('iq_site_update_policies')->insert([
            'installation_id' => $installation, 'product_id' => 'foomake-referrals', 'revision' => 1,
            'policy' => '{"policy":"manual","channel":"development","revision":1}',
        ]);
        $this->get($updateUrl)->assertNotFound();
        $this->withToken($installationToken)->postJson($manifestPath, $request, $manifestKey)
            ->assertOk()->assertJsonPath('status', 'current');
        DB::table('iq_site_update_policies')->where('installation_id', $installation)->update([
            'revision' => 2,
            'policy' => '{"policy":"scheduled","channel":"beta","revision":2,"timezone":"UTC","window_start":"23:00","window_end":"00:00","weekdays":[5]}',
        ]);
        $this->postJson($manifestPath, $request, $manifestKey)->assertConflict();
        $envelope = $this->postJson($manifestPath, $request, ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('status', 'available')->json('envelope');
        [$betaPayload] = explode('.', $envelope);
        $betaUrl = parse_url(json_decode(base64_decode($betaPayload), true, flags: JSON_THROW_ON_ERROR)['url'], PHP_URL_PATH);
        $this->withHeaders(['Authorization' => ''])->get($betaUrl)->assertOk()->assertDownload('foomake-referrals-pro-0.12.2.zip');
        $auto = [...$request, 'trigger' => 'automatic'];
        $automaticEnvelope = $this->withToken($installationToken)
            ->postJson($manifestPath, $auto, ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('status', 'available')->json('envelope');
        $automaticPackage = json_decode(base64_decode(explode('.', $automaticEnvelope)[0]), true, flags: JSON_THROW_ON_ERROR);
        expect($automaticPackage['trigger'])->toBe('automatic')->and($automaticPackage['expires'])->toBe($now + 60);
        $this->travel(1)->minutes();
        $this->withHeaders(['Authorization' => ''])->get(parse_url($automaticPackage['url'], PHP_URL_PATH))->assertNotFound();
        $this->withToken($installationToken)->postJson($manifestPath, $auto, $manifestKey)
            ->assertOk()->assertJsonPath('reason_code', 'outside_maintenance_window');
        $revocation = json_decode(base64_decode($keyset), true, flags: JSON_THROW_ON_ERROR);
        $revocation['claims']['revision'] = 2;
        $revocation['claims']['keys'][0]['status'] = 'revoked';
        $replacementSet = base64_encode(json_encode($revocation, JSON_THROW_ON_ERROR));
        DB::table('iq_publisher_keysets')->insert([
            'purpose' => 'release', 'revision' => 2, 'expires_at' => $now + 1800,
            'envelope' => $replacementSet . '.' . base64_encode(sodium_crypto_sign_detached($replacementSet, sodium_crypto_sign_secretkey($root))),
            'approved_at' => now(),
        ]);
        $this->withHeaders(['Authorization' => '']);
        $this->get($betaUrl)->assertNotFound();
        $this->get($publishedUrl)->assertOk();
        DB::table('iq_publisher_releases')->where('id', $registered)->update(['status' => 'withdrawn']);
        $this->get($publishedUrl)->assertNotFound();
        $this->travel(5)->minutes();
        $this->get(parse_url($next, PHP_URL_PATH))->assertNotFound();
    } finally {
        unlink($archive);
    }
});
