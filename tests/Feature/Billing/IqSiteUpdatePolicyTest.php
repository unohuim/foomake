<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('scopes update policy to the paid site and requires a fresh revision-bound human write', function (): void {
    $this->freezeTime();
    $user = User::factory()->create();
    $user->roles()->attach(Role::firstOrCreate(['name' => 'admin'])->id);
    $site = (string) Str::uuid();
    $uuid = (string) Str::uuid();
    $humanId = (string) Str::uuid();
    $agreement = (string) Str::uuid();
    $token = bin2hex(random_bytes(32));
    $proof = bin2hex(random_bytes(32));
    $now = now()->timestamp;
    $url = 'https://policy.example.test/';
    DB::table('iq_installations')->insert([
        'id' => $site, 'tenant_id' => $user->tenant_id, 'installation_uuid' => $uuid,
        'site_url' => $url, 'site_digest' => hash('sha256', $url), 'environment' => 'production',
        'public_key' => str_repeat('x', 44), 'access_digest' => hash('sha256', 'policy-fixture'),
        'access_expires_at' => $now + 900, 'refresh_digest' => hash('sha256', 'refresh-fixture'),
        'refresh_expires_at' => $now + 900,
    ]);
    DB::table('commercial_billing_agreements')->insert([
        'id' => $agreement, 'tenant_id' => $user->tenant_id, 'product_id' => 'foomake-referrals-pro',
        'price_id' => 'price_fixture', 'currency' => 'cad', 'interval' => 'month', 'quantity' => 1,
        'paid_through' => $now + 3600,
    ]);
    DB::table('iq_commercial_allocations')->insert([
        'agreement_id' => $agreement, 'installation_id' => $site, 'issued_at' => $now,
    ]);
    DB::table('iq_human_sessions')->insert([
        'challenge_id' => $humanId, 'tenant_id' => $user->tenant_id, 'user_id' => $user->id,
        'installation_uuid' => $uuid, 'site_url' => $url, 'token_digest' => hash('sha256', $token),
        'expires_at' => $now + 900, 'sensitive_target' => $site, 'sensitive_action' => 'putUpdatePolicy',
        'sensitive_digest' => hash('sha256', $proof), 'sensitive_expires_at' => $now + 600,
    ]);
    $endpoint = '/api/commercial/v1/sites/' . $site . '/products/foomake-referrals/update-policy';
    $input = ['policy' => 'scheduled', 'channel' => 'beta', 'revision' => 0, 'timezone' => 'America/Toronto',
        'window_start' => '23:00', 'window_end' => '00:30', 'weekdays' => [1, 5]];
    $head = ['X-Commercial-Authorization' => $proof, 'Idempotency-Key' => (string) Str::uuid()];
    $this->getJson($endpoint)->assertForbidden();
    $this->withToken($token)->getJson($endpoint)->assertOk()->assertExactJson(['policy' => 'manual', 'channel' => 'stable', 'revision' => 0]);
    $this->getJson($endpoint . '?scope=agency')->assertForbidden();
    $this->putJson($endpoint, $input)->assertForbidden();
    $this->putJson($endpoint, [...$input, 'revision' => 1], $head)->assertConflict();
    $this->putJson($endpoint, [...$input, 'weekdays' => [1, 1]], $head)->assertUnprocessable();
    $this->putJson($endpoint, ['policy' => 'manual', 'channel' => 'beta', 'revision' => 0, 'timezone' => null], $head)
        ->assertUnprocessable();
    $this->putJson($endpoint, $input, $head)->assertOk()->assertJsonPath('channel', 'beta')->assertJsonPath('revision', 1);
    $this->putJson($endpoint, $input, $head)->assertOk()->assertJsonPath('revision', 1);
    $this->putJson($endpoint, [...$input, 'channel' => 'development'], $head)->assertConflict();
    $this->getJson($endpoint)->assertOk()->assertJsonPath('window_start', '23:00');
    $this->assertDatabaseCount('iq_site_update_policy_audits', 1);
});
