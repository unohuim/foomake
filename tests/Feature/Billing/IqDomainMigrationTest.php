<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('shares one allocation between two declared installations for exactly 72 hours', function (bool $early, bool $extend = false): void {
    $this->freezeTime();
    $now = now()->timestamp;
    config(['services.stripe.secret' => 'sk_test_domain_move', 'services.iq.sandbox_receipt_seed' => base64_encode(random_bytes(32))]);
    $user = User::factory()->create();
    $user->roles()->attach(Role::firstOrCreate(['name' => 'admin']));
    $foreign = User::factory()->create();
    DB::table('tenants')->where('id', $user->tenant_id)->update(['iq_agency_enabled' => true]);
    $create = static function (User $owner, string $host, bool $trusted = false) use ($now): array {
        $site = ['id' => (string) Str::uuid(), 'tenant_id' => $owner->tenant_id, 'site_url' => "https://$host.example.test/",
            'installation_uuid' => (string) Str::uuid(), 'connection_revision' => 4, 'agency_management_revision' => $trusted ? 4 : null,
            'environment' => 'production', 'public_key' => str_repeat('x', 44),
            'site_digest' => hash('sha256', $host), 'access_expires_at' => $now + 8 * 86400, 'refresh_expires_at' => $now + 9 * 86400];
        $token = bin2hex(random_bytes(32));
        DB::table('iq_installations')->insert($site + ['access_digest' => hash('sha256', $token),
            'refresh_digest' => hash('sha256', $token . ':refresh')]);

        return $site + ['token' => $token];
    };
    $admin = $create($user, 'management', true);
    $old = $create($user, 'old-site');
    $new = $create($user, 'new-site');
    $other = $create($foreign, 'unrelated-site');
    $grant = function (string $action, string $target, ?array $context = null) use ($user, $admin): array {
        $site = $context ?? $admin;
        $token = bin2hex(random_bytes(32));
        $proof = bin2hex(random_bytes(32));
        DB::table('iq_human_sessions')->insert([
            'challenge_id' => (string) Str::uuid(), 'user_id' => $user->id, 'tenant_id' => $user->tenant_id,
            'installation_uuid' => $site['installation_uuid'], 'site_url' => $site['site_url'], 'expires_at' => now()->timestamp + 900,
            'token_digest' => hash('sha256', $token), 'sensitive_action' => $action, 'sensitive_target' => $target,
            'sensitive_expires_at' => now()->timestamp + 600, 'sensitive_digest' => hash('sha256', $proof),
        ]);

        return ['Authorization' => 'Bearer ' . $token, 'X-Commercial-Authorization' => $proof, 'Idempotency-Key' => (string) Str::uuid()];
    };
    $agreement = (string) Str::uuid();
    DB::table('commercial_billing_agreements')->insert([
        'id' => $agreement, 'tenant_id' => $user->tenant_id, 'product_id' => 'foomake-referrals-pro', 'price_id' => 'price_move',
        'currency' => 'cad', 'interval' => 'month', 'quantity' => 1, 'paid_through' => $now + 10 * 86400,
    ]);
    DB::table('iq_commercial_allocations')->insert([
        'agreement_id' => $agreement, 'installation_id' => $old['id'], 'issued_at' => $now, 'assignment_revision' => 7,
    ]);
    $path = '/api/commercial/v1/sites/' . $old['id'] . '/domain-migrations';
    $body = ['new_site_url' => $new['site_url'], 'new_installation_uuid' => $new['installation_uuid'],
        'product_ids' => ['foomake-referrals'], 'expected_website_revision' => 4,
        'expected_assignment_revisions' => ['foomake-referrals' => 7]];
    $headers = $grant('startDomainMigration', $old['id']);
    $this->postJson($path, $body, $grant('startDomainMigration', $old['id'], $new))->assertForbidden();
    $this->postJson($path, array_replace($body, ['new_site_url' => $other['site_url'],
        'new_installation_uuid' => $other['installation_uuid']]), $headers)->assertForbidden();
    $this->postJson($path, array_replace($body, ['expected_assignment_revisions' => ['foomake-referrals' => 6]]), $headers)
        ->assertConflict()->assertJsonPath('code', 'stale_revision')->assertJsonPath('details.assignments.0.assignment_revision', 7);
    $start = $this->postJson($path, $body, $headers)->assertCreated()->assertJsonPath('state', 'active')->json();
    $this->postJson($path, $body, $headers)->assertCreated()->assertExactJson($start);
    expect(strtotime($start['expires_at']))->toBe($now + 72 * 3600);
    expect(DB::table('iq_commercial_allocations')->where('agreement_id', $agreement)->whereNull('deactivated_at')->count())->toBe(1);
    $refresh = function (array $installation) {
        return $this->withToken($installation['token'])->postJson('/api/commercial/v1/installation/entitlements', [
            'product_id' => 'foomake-referrals', 'client_version' => '0.2.6',
            'supported_receipt_versions' => ['foomake-referrals-legacy-v1'],
        ]);
    };
    $oldReceipt = $refresh($old)->assertOk()->assertJsonPath('status', 'active')->json('receipt');
    $signed = json_decode(base64_decode(explode('.', $oldReceipt)[0]), true, flags: JSON_THROW_ON_ERROR);
    expect($signed['exp'])->toBe($now + 72 * 3600)->and($signed['installation'])->toBe($old['installation_uuid']);
    $refresh($new)->assertOk()->assertJsonPath('status', 'active');
    if ($extend) {
        $operator = User::factory()->create();
        $operator->roles()->attach(Role::firstOrCreate(['name' => 'super-admin']));
        $newDeadline = now()->addHours(78)->toIso8601String();
        $extension = '/api/commercial/v1/admin/domain-migrations/' . $start['id'] . '/extensions';
        $detail = ['password' => 'password', 'expected_revision' => 1, 'expires_at' => $newDeadline, 'reason' => 'Verified migration maintenance'];
        $headers = ['Idempotency-Key' => 'test-audited-extension'];
        $this->actingAs($user)->postJson($extension, $detail, $headers)->assertForbidden();
        $this->actingAs($operator)->postJson($extension, $detail, $headers)->assertOk()->assertJsonPath('expires_at', $newDeadline);
        $this->postJson($extension, $detail, $headers)->assertOk()->assertJsonPath('revision', 2);
        $this->assertDatabaseHas('iq_domain_migration_extensions', ['migration_id' => $start['id'], 'actor_id' => $operator->id,
            'prior_expiry' => $now + 72 * 3600, 'new_expiry' => $now + 78 * 3600]);
        $this->travel(72)->hours();
        $refresh($old)->assertOk()->assertJsonPath('status', 'active');
        $this->travel(6)->hours();
    } elseif ($early) {
        $end = $path . '/' . $start['id'] . '/end';
        $approval = $grant('endDomainMigration', $start['id']);
        $this->postJson($end, ['expected_revision' => 9], $approval)->assertConflict();
        $this->postJson($end, ['expected_revision' => $start['revision']], $approval)->assertOk()->assertJsonPath('state', 'ended_early');
    } else {
        $this->travel(72)->hours();
    }
    $refresh($old)->assertOk()->assertJsonPath('status', 'denied');
    $refresh($new)->assertOk()->assertJsonPath('status', 'active');
})->with(['deadline' => [false], 'early completion' => [true], 'audited extension' => [false, true]]);
