<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/** Seed isolated installations, real tenant boundaries and scoped test grants for both policies. */
function iqHandoverScenario(): array
{
    config(['services.stripe.secret' => 'sk_test_handover', 'services.stripe.webhook_secret' => 'whsec_handover_fixture',
        'services.stripe.commercial_test_prices' => '{"cad":{"month":"price_fixture"}}',
        'services.iq.sandbox_receipt_seed' => base64_encode(random_bytes(32))]);
    Notification::fake();
    $now = now()->timestamp;
    $role = Role::firstOrCreate(['name' => 'admin']);
    $agency = User::factory()->create();
    $recipient = User::factory()->create(['email' => 'recipient@example.test']);
    $outsider = User::factory()->create();
    foreach ([$agency, $recipient, $outsider] as $user) {
        $user->roles()->attach($role);
    }
    DB::table('tenants')->where('id', $agency->tenant_id)->update(['iq_agency_enabled' => true]);
    $client = (string) Str::uuid();
    DB::table('iq_agency_clients')->insert(['id' => $client, 'tenant_id' => $agency->tenant_id, 'name' => 'Cedar']);
    $install = function (string $host, ?string $clientId) use ($now, $agency): array {
        $token = bin2hex(random_bytes(32));
        $row = ['id' => (string) Str::uuid(), 'tenant_id' => $agency->tenant_id, 'installation_uuid' => (string) Str::uuid(),
            'site_url' => "https://$host.example.test/", 'site_digest' => hash('sha256', $host), 'environment' => 'production',
            'agency_client_id' => $clientId, 'connection_revision' => 3, 'agency_management_revision' => $clientId ? null : 3,
            'public_key' => str_repeat('x', 44), 'access_digest' => hash('sha256', $token),
            'refresh_digest' => hash('sha256', "$token:refresh"), 'access_expires_at' => $now + 9 * 86400,
            'refresh_expires_at' => $now + 90 * 86400];
        DB::table('iq_installations')->insert($row);

        return [...$row, 'token' => $token];
    };
    $management = $install('agency', null);
    $site = $install('cedar', $client);
    $agreementId = (string) Str::uuid();
    DB::table('commercial_billing_agreements')->insert(['id' => $agreementId, 'tenant_id' => $agency->tenant_id,
        'product_id' => 'foomake-referrals-pro', 'price_id' => 'price_agency', 'currency' => 'cad', 'interval' => 'month',
        'quantity' => 1, 'paid_through' => $now + 10 * 86400, 'stripe_subscription_id' => 'sub_agency']);
    DB::table('iq_commercial_allocations')->insert(['agreement_id' => $agreementId, 'installation_id' => $site['id'],
        'issued_at' => $now, 'assignment_revision' => 6]);
    $grant = static function (User $user, array $installation, ?string $action = null, ?string $target = null): array {
        $token = bin2hex(random_bytes(32));
        $proof = bin2hex(random_bytes(32));
        DB::table('iq_human_sessions')->insert(['challenge_id' => (string) Str::uuid(), 'user_id' => $user->id,
            'tenant_id' => $user->tenant_id, 'installation_uuid' => $installation['installation_uuid'],
            'site_url' => $installation['site_url'], 'token_digest' => hash('sha256', $token), 'expires_at' => now()->timestamp + 900,
            'sensitive_action' => $action, 'sensitive_target' => $target, 'sensitive_digest' => hash('sha256', $proof),
            'sensitive_expires_at' => now()->timestamp + 600]);

        return ['Authorization' => 'Bearer ' . $token, 'X-Commercial-Authorization' => $proof, 'Idempotency-Key' => (string) Str::uuid()];
    };
    $create = $grant($agency, $management, 'createHandover', $site['id']);
    $path = '/api/commercial/v1/iq/agency/handovers';
    $input = ['site_id' => $site['id'], 'client_id' => $client, 'recipient_email' => $recipient->email,
        'product_ids' => ['foomake-referrals'], 'expected_website_revision' => 3,
        'expected_assignment_revisions' => ['foomake-referrals' => 6]];
    return compact('now', 'agency', 'recipient', 'outsider', 'client', 'install', 'management', 'site', 'agreementId', 'grant', 'create', 'path', 'input');
}
