<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

it('queues only password-confirmed paid-site force commands and safely replays the same request', function (): void {
    $this->freezeTime();
    config(['services.iq.allow_release_publication' => true, 'services.stripe.secret' => 'sk_test_fixture']);
    $admin = User::factory()->create(['password' => bcrypt('isolated-publisher-password')]);
    $admin->roles()->attach(Role::firstOrCreate(['name' => 'super-admin'])->id);
    $siteOwner = User::factory()->create();
    $site = (string) Str::uuid();
    $release = (string) Str::uuid();
    $agreement = (string) Str::uuid();
    $now = now()->timestamp;
    $path = tempnam(sys_get_temp_dir(), 'fm-command-');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('foomake-referrals-pro/readme.txt', 'Disposable forced-update bytes.');
    $zip->close();
    $bytes = file_get_contents($path);
    unlink($path);
    Storage::fake('commercial-private');
    Storage::disk('commercial-private')->put('iq-releases/' . $release . '.zip', $bytes);
    $access = bin2hex(random_bytes(32));
    DB::table('iq_installations')->insert([
        'id' => $site, 'tenant_id' => $siteOwner->tenant_id, 'installation_uuid' => (string) Str::uuid(),
        'site_url' => 'https://store.example.test/', 'site_digest' => hash('sha256', $site),
        'environment' => 'production', 'public_key' => str_repeat('x', 44), 'access_digest' => hash('sha256', $access),
        'access_expires_at' => $now + 900, 'refresh_digest' => hash('sha256', $site . 'refresh'), 'refresh_expires_at' => $now + 900,
    ]);
    DB::table('commercial_billing_agreements')->insert([
        'id' => $agreement, 'tenant_id' => $siteOwner->tenant_id, 'product_id' => 'foomake-referrals-pro',
        'price_id' => 'price_test', 'currency' => 'cad', 'interval' => 'month', 'quantity' => 1, 'paid_through' => $now + 3600,
    ]);
    DB::table('iq_commercial_allocations')->insert([
        'agreement_id' => $agreement, 'installation_id' => $site, 'issued_at' => $now,
    ]);
    DB::table('iq_publisher_releases')->insert([
        'id' => $release, 'product_id' => 'foomake-referrals', 'version' => '0.12.3', 'sha256' => hash('sha256', $bytes),
        'size' => strlen($bytes), 'compatibility' => '{"php":"7.4","wp":"7.1","free":"0.30.4","wc":"11.3"}', 'changelog' => 'Synthetic fixture',
        'request_digest' => hash('sha256', 'command-test-request'), 'input_digest' => hash('sha256', 'command-test-input'),
        'uploaded_at' => now(), 'released_at' => now(), 'status' => 'published',
    ]);
    DB::table('iq_publisher_channels')->insert([
        'product_id' => 'foomake-referrals', 'channel' => 'stable', 'release_id' => $release,
    ]);
    $command = [
        'targets' => [['site_id' => $site, 'product_id' => 'foomake-referrals']], 'release_id' => $release,
        'mode' => 'force', 'reason' => 'Rehearse the approved publisher command.', 'password' => 'isolated-publisher-password',
    ];
    $key = ['Idempotency-Key' => (string) Str::uuid()];
    $path = '/api/commercial/v1/admin/update-requests';
    $this->actingAs($siteOwner)->postJson($path, $command, $key)->assertForbidden();
    $this->actingAs($admin)->postJson($path, [...$command, 'password' => 'wrong'], $key)->assertUnprocessable();
    $this->postJson($path, [...$command, 'targets' => [...$command['targets'], ...$command['targets']]], $key)->assertUnprocessable();
    $this->postJson($path, [...$command, 'targets' => [['site_id' => (string) Str::uuid(), 'product_id' => 'foomake-referrals']]], $key)->assertForbidden();
    $batch = $this->postJson($path, $command, $key)->assertAccepted()->assertJsonPath('outcomes.0.state', 'queued')->json();
    $this->postJson($path, $command, $key)->assertAccepted()->assertExactJson($batch);
    $this->postJson($path, [...$command, 'reason' => 'Different intent.'], $key)->assertConflict();
    expect(DB::table('iq_update_commands')->sole()->connection_revision)->toEqual(0);
    $this->assertDatabaseHas('iq_update_command_batches', ['id' => $batch['id'], 'actor_id' => $admin->id]);

    $root = sodium_crypto_sign_keypair();
    $seed = random_bytes(32);
    $public = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));
    config(['services.iq.sandbox_release_seed' => base64_encode($seed), 'services.iq.publisher_roots' => [
        'release' => base64_encode(sodium_crypto_sign_publickey($root)),
        'entitlement' => base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())),
    ]]);
    $payload = base64_encode(json_encode([
        'format_version' => 1, 'purpose' => 'keyset', 'issuer' => 'foomake.com', 'audience' => 'foomake-iq',
        'kid' => 'release-root', 'issued_at' => $now, 'nbf' => $now, 'exp' => $now + 1200,
        'claims' => ['signing_purpose' => 'release', 'revision' => 1, 'keys' => [[
            'kid' => 'online', 'use' => 'release', 'status' => 'active', 'public_key_b64' => base64_encode($public),
            'active_at' => $now, 'retire_at' => $now + 1200,
        ]]],
    ], JSON_THROW_ON_ERROR));
    DB::table('iq_publisher_keysets')->insert([
        'purpose' => 'release', 'revision' => 1, 'expires_at' => $now + 1200, 'approved_at' => now(),
        'envelope' => $payload . '.' . base64_encode(sodium_crypto_sign_detached($payload, sodium_crypto_sign_secretkey($root))),
    ]);
    $base = '/api/commercial/v1/installation/update-commands';
    $request = ['installed' => [['product_id' => 'foomake-referrals', 'version' => '0.12.2']],
        'supported_manifest_versions' => ['foomake-update-command-v1'],
        'compatibility' => ['php' => '8.3', 'wp' => '7.1.5', 'free' => '0.30.4', 'wc' => '11.3.1', 'iq' => '0.1.7']];
    $claimKey = ['Idempotency-Key' => (string) Str::uuid()];
    $this->postJson($base . '/claim', $request, $claimKey)->assertForbidden();
    $this->withToken($access)->postJson($base . '/claim', [...$request, 'compatibility' => [...$request['compatibility'], 'wc' => '11.2']], $claimKey)
        ->assertOk()->assertExactJson(['items' => []]);
    $claim = $this->postJson($base . '/claim', $request, $claimKey)->assertOk()->assertJsonPath('items.0.kind', 'update')->json('items.0');
    $this->postJson($base . '/claim', $request, $claimKey)->assertOk()->assertExactJson(['items' => [$claim]]);
    $this->postJson($base . '/claim', $request, ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->assertExactJson(['items' => []]);
    [$encodedCommand, $sig] = explode('.', $claim['signed_command']);
    expect(sodium_crypto_sign_verify_detached(base64_decode($sig), $encodedCommand, $public))->toBeTrue();
    $signed = json_decode(base64_decode($encodedCommand), true, flags: JSON_THROW_ON_ERROR);
    expect($signed['policy'])->toBe('manual')->and($signed['site_id'])->toBe($site)->and($signed['sha256'])->toBe(hash('sha256', $bytes));
    $archive = $base . '/' . $claim['id'] . '/archive';
    $this->get($archive, ['X-Update-Claim' => str_repeat('0', 64)])->assertNotFound();
    $response = $this->get($archive, ['X-Update-Claim' => $claim['claim_token']])->assertOk();
    expect($response->streamedContent())->toBe($bytes);
    DB::table('iq_publisher_releases')->where('id', $release)->update(['status' => 'withdrawn']);
    $this->get($archive, ['X-Update-Claim' => $claim['claim_token']])->assertNotFound();
    $report = [
        'claim_token' => $claim['claim_token'], 'state' => 'succeeded', 'installed_version' => '0.12.3',
        'attempted_at' => now()->toIso8601String(),
    ];
    $outcome = $base . '/' . $claim['id'] . '/outcomes';
    $resultKey = ['Idempotency-Key' => (string) Str::uuid()];
    $this->postJson($outcome, [...$report, 'installed_version' => '0.12.2'], $resultKey)->assertConflict();
    $this->postJson($outcome, $report, $resultKey)->assertAccepted();
    $this->postJson($outcome, $report, $resultKey)->assertAccepted();
    $this->postJson($outcome, [...$report, 'state' => 'failed'], $resultKey)->assertConflict();
    $this->getJson($path . '/' . $batch['id'])->assertOk()->assertJsonPath('outcomes.0.state', 'succeeded');
    $rollback = [
        'targets' => $command['targets'], 'release_id' => $release, 'reason' => 'Restore a reviewed artifact.',
        'schema_evidence_id' => 'unreviewed-pair', 'password' => 'isolated-publisher-password',
    ];
    $this->postJson('/api/commercial/v1/admin/rollback-requests', $rollback, $key)->assertConflict();
    $this->assertDatabaseCount('iq_update_commands', 1);
    $source = (string) Str::uuid();
    DB::table('iq_publisher_releases')->where('id', $release)->update(['status' => 'published']);
    $older = (array) DB::table('iq_publisher_releases')->where('id', $release)->first();
    $sourceHash = hash('sha256', 'newer artifact fixture');
    DB::table('iq_publisher_releases')->insert(array_replace($older, [
        'id' => $source, 'version' => '0.12.4', 'sha256' => $sourceHash,
        'request_digest' => hash('sha256', 'newer artifact fixture request'),
    ]));
    DB::table('iq_publisher_channels')->where('product_id', 'foomake-referrals')->update(['release_id' => $source]);
    $rollback['schema_evidence_id'] = 'reviewed-fixture';
    $runtime = $request['compatibility'];
    $evidence = ['source_release_id' => $source, 'target_release_id' => $release,
        'source_sha256' => $sourceHash, 'target_sha256' => $older['sha256'],
        'source_tree_sha256' => hash('sha256', 'Reviewed source tree'),
        'rehearsal_sha256' => hash('sha256', 'Synthetic schema review'),
        'financial_schema' => ['free' => '38', 'pro' => 'absent'], 'runtime' => $runtime];
    config(['services.iq.sandbox_rollback_evidence' => json_encode(['reviewed-fixture' => $evidence], JSON_THROW_ON_ERROR)]);
    $this->postJson('/api/commercial/v1/admin/rollback-requests', $rollback, ['Idempotency-Key' => (string) Str::uuid()])
        ->assertAccepted()->assertJsonPath('outcomes.0.state', 'queued');
    $rollbackClaim = [...$request, 'installed' => [['product_id' => 'foomake-referrals', 'version' => '0.12.4']],
        'financial_schema' => ['free' => '39', 'pro' => 'absent']];
    $claimKey = ['Idempotency-Key' => (string) Str::uuid()];
    $this->postJson($base . '/claim', $rollbackClaim, $claimKey)->assertOk()->assertExactJson(['items' => []]);
    $rollbackClaim['financial_schema']['free'] = '38';
    $claimedRollback = $this->postJson($base . '/claim', $rollbackClaim, $claimKey)->assertOk()
        ->assertJsonPath('items.0.kind', 'rollback')->assertJsonPath('items.0.target_version', '0.12.3')->json('items.0');
    $signedRollback = json_decode(base64_decode(explode('.', $claimedRollback['signed_command'])[0]), true, flags: JSON_THROW_ON_ERROR);
    expect($signedRollback['financial_schema'])->toBe($evidence['financial_schema']);
    $rollbackPath = $base . '/' . $claimedRollback['id'] . '/archive';
    $this->get($rollbackPath, ['X-Update-Claim' => $claimedRollback['claim_token']])->assertOk();
    config(['services.iq.sandbox_rollback_evidence' => null]);
    $this->get($rollbackPath, ['X-Update-Claim' => $claimedRollback['claim_token']])->assertNotFound();
});
