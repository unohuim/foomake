<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use App\Http\Controllers\IqPublisherReleaseController;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

it('validates and ingests private candidates and requires a separate audited approval to assign channels', function (): void {
    Storage::fake('commercial-private');
    $operator = User::factory()->create(['password' => bcrypt('publisher-password')]);
    $operator->roles()->attach(Role::firstOrCreate(['name' => 'super-admin'])->id);
    $upload = '/api/commercial/v1/admin/products/foomake-referrals/release-candidates';
    $head = ['Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'];
    $zip = function (bool $matching = true): UploadedFile {
        $path = tempnam(sys_get_temp_dir(), 'iq-candidate-');
        $package = new ZipArchive();
        $package->open($path, ZipArchive::OVERWRITE);
        $package->addFromString('foomake-referrals-pro/foomake-referrals-pro.php',
            "<?php\n/**\n * Plugin Name: Foomake Referrals Pro\n * Version: " . ($matching ? '0.12.3' : '0.11.4')
            . "\n * Requires PHP: 7.4\n * Requires at least: 6.5\n * WC requires at least: 8.5\n */");
        $package->addFromString('foomake-referrals-pro/readme.txt', 'Requires Referrals Free 0.30.4 or later.');
        $package->close();
        $file = UploadedFile::fake()->createWithContent('candidate.zip', file_get_contents($path));
        unlink($path);

        return $file;
    };
    $send = function (UploadedFile $file, string $phpFloor = '7.4') use ($upload, $head) {
        return $this->post($upload, [
            'archive' => $file, 'version' => '0.12.3', 'size' => $file->getSize(),
            'sha256' => hash_file('sha256', $file->getPathname()),
            'compatibility' => ['php' => $phpFloor, 'wp' => '6.5', 'wc' => '8.5', 'free' => '0.30.4'],
            'changelog' => 'Isolated candidate.',
        ], $head);
    };
    $this->actingAs(User::factory()->create());
    $send($zip())->assertForbidden();
    $this->actingAs($operator);
    $this->withSession(['_token' => 'private-disk-fixture'])->withHeader('X-CSRF-TOKEN', 'private-disk-fixture');
    app()->instance('env', 'production');
    config(['filesystems.disks.commercial-private.root' => public_path()]);
    $send($zip())->assertServiceUnavailable();
    config(['filesystems.disks.commercial-private.root' => null]);
    $send($zip())->assertServiceUnavailable();
    app()->instance('env', 'testing');
    $send($zip(false))->assertUnprocessable();
    $file = $zip();
    $send($file, '7.2')->assertUnprocessable();
    $release = $send($file)->assertCreated()->assertJsonPath('status', 'candidate')->json();
    $send($file)->assertOk()->assertJsonPath('id', $release['id']);
    Storage::disk('commercial-private')->assertExists('iq-releases/' . $release['id'] . '.zip');

    $actions = '/api/commercial/v1/admin/releases/' . $release['id'] . '/actions';
    $moderate = fn (array $body, ?string $id = null) => $this->postJson($actions,
        $body + ['password' => 'publisher-password', 'reason' => 'Disposable release approval'],
        ['Idempotency-Key' => $id ?? (string) Str::uuid()]);
    $publish = ['action' => 'publish', 'channel' => 'stable', 'expected_revision' => 0];
    $moderate($publish)->assertServiceUnavailable();
    config(['services.iq.allow_release_publication' => true]);
    $key = (string) Str::uuid();
    $moderate($publish, $key)->assertAccepted()->assertJsonPath('state', 'succeeded');
    $moderate($publish, $key)->assertAccepted();
    $moderate($publish)->assertConflict();
    $moderate(['action' => 'promote', 'channel' => 'beta', 'expected_revision' => 1])->assertAccepted();
    $this->assertDatabaseCount('iq_publisher_channels', 2);
    $this->getJson('/api/commercial/v1/admin/releases?product_id=foomake-referrals&channel=beta')
        ->assertOk()->assertJsonPath('items.0.id', $release['id'])->assertJsonPath('items.0.revision', 2);
    $moderate(['action' => 'withdraw', 'expected_revision' => 2])->assertAccepted();
    $this->assertDatabaseCount('iq_publisher_channels', 0);
    $this->assertDatabaseCount('iq_publisher_release_actions', 3);
    $this->assertDatabaseHas('iq_publisher_releases', ['id' => $release['id'], 'status' => 'withdrawn']);
});

it('accepts only the configured GitHub candidate identity and cannot use it for publication', function (): void {
    Storage::fake('commercial-private');
    $credential = bin2hex(random_bytes(32));
    $entitlementRoot = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
    $releaseRoot = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
    config([
        'services.iq.candidate_ingest_digest' => hash('sha256', $credential),
        'services.iq.candidate_repository' => 'foomake/fm-wordpress',
        'services.iq.allow_release_publication' => true,
        'services.iq.publisher_roots' => ['release' => $releaseRoot, 'entitlement' => $entitlementRoot],
    ]);
    $path = tempnam(sys_get_temp_dir(), 'iq-ci-');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('foomake-referrals-pro/foomake-referrals-pro.php',
        "<?php\n/**\n * Plugin Name: Foomake Referrals Pro\n * Version: 0.12.3"
        . "\n * Requires PHP: 7.4\n * Requires at least: 6.5\n * WC requires at least: 8.5\n */");
    $zip->addFromString('foomake-referrals-pro/readme.txt', 'Requires Referrals Free 0.30.4 or later. A package with '
        . 'rotating publisher keys requires IQ 0.1.6 or later.');
    $zip->addFromString('foomake-referrals-pro/keys/entitlement-root.pub', $entitlementRoot);
    $zip->addFromString('foomake-referrals-pro/keys/release-root.pub', $releaseRoot);
    $zip->close();
    $archive = UploadedFile::fake()->createWithContent('candidate.zip', file_get_contents($path));
    unlink($path);
    $data = [
        'archive' => $archive, 'version' => '0.12.3', 'size' => $archive->getSize(),
        'sha256' => hash_file('sha256', $archive->getPathname()),
        'compatibility' => ['php' => '7.4', 'wp' => '6.5', 'wc' => '8.5', 'free' => '0.30.4', 'iq' => '0.1.6'],
        'changelog' => 'CI candidate.', 'commit' => str_repeat('a', 40),
        'workflow_run' => 'https://github.com/foomake/fm-wordpress/actions/runs/1234',
    ];
    $head = ['Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'];
    $endpoint = '/api/commercial/v1/internal/github-release-candidates';
    $this->post($endpoint, $data, $head)->assertForbidden();
    $this->withToken($credential);
    $this->post($endpoint, [...$data, 'workflow_run' => 'https://github.com/other/fm-wordpress/actions/runs/1234'], $head)
        ->assertUnprocessable();
    $this->post($endpoint, [...$data, 'compatibility' => [...$data['compatibility'], 'iq' => '0.1.5']], $head)
        ->assertUnprocessable();
    config(['services.iq.publisher_roots.release' => base64_encode(random_bytes(32))]);
    $this->post($endpoint, $data, $head)->assertUnprocessable();
    config(['services.iq.publisher_roots.release' => $releaseRoot]);
    $release = $this->post($endpoint, $data, $head)->assertCreated()->assertJsonPath('status', 'candidate')->json();
    $this->post($endpoint, $data, $head)->assertOk()->assertJsonPath('id', $release['id']);
    $this->post($endpoint, [...$data, 'commit' => str_repeat('b', 40)], $head)->assertConflict();
    $this->postJson('/api/commercial/v1/admin/releases/' . $release['id'] . '/actions', [
        'action' => 'publish', 'channel' => 'stable', 'expected_revision' => 0,
    ], $head)->assertUnauthorized();
    $this->assertDatabaseHas('iq_publisher_releases', [
        'id' => $release['id'], 'uploaded_by' => null, 'status' => 'candidate', 'source_commit' => str_repeat('a', 40),
        'source_run' => $data['workflow_run'],
    ]);
    $this->assertDatabaseCount('iq_publisher_channels', 0);
});

it('keeps the approved private path readable from an independently opened adapter', function (): void {
    $path = sys_get_temp_dir() . '/fm-private-test-' . Str::uuid();
    File::makeDirectory($path, 0700);
    config(['filesystems.disks.commercial-private.root' => $path]);
    app()->instance('env', 'production');
    try {
        $first = IqPublisherReleaseController::privateDisk();
        expect($first->put('iq-releases/fixture.zip', 'exact-private-bytes', 'private'))->toBeTrue();
        Storage::forgetDisk('commercial-private');
        $second = IqPublisherReleaseController::privateDisk();
        expect($second)->not->toBe($first)
            ->and($second->get('iq-releases/fixture.zip'))->toBe('exact-private-bytes');
    } finally {
        app()->instance('env', 'testing');
        Storage::forgetDisk('commercial-private');
        File::deleteDirectory($path);
    }
});

it('offers production release review only for the configured Stable digest', function (): void {
    $operator = User::factory()->create();
    $operator->roles()->attach(Role::firstOrCreate(['name' => 'super-admin'])->id);
    $this->actingAs($operator);
    $original = app()->environment();
    app()->instance('env', 'production');
    try {
        config(['services.iq.approved_stable_digest' => 'invalid']);
        $this->get('/admin/iq-commercial')->assertInertia(fn ($page) => $page
            ->where('releaseApprovalAvailable', false)->where('stableApprovalDigest', null));
        $digest = hash('sha256', 'approved candidate');
        config(['services.iq.approved_stable_digest' => $digest]);
        $this->get('/admin/iq-commercial')->assertInertia(fn ($page) => $page
            ->where('releaseApprovalAvailable', false)->where('stableApprovalDigest', $digest));
    } finally {
        app()->instance('env', $original);
    }
});
