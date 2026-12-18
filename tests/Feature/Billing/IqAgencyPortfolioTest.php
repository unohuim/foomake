<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use App\Notifications\IqVerificationCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

it('keeps portfolio information on a trusted agency installation with fresh action-specific approval', function (): void {
    $this->freezeTime();
    $agency = User::factory()->create();
    $unrelated = User::factory()->create();
    $role = Role::firstOrCreate(['name' => 'admin']);
    $agency->roles()->attach($role);
    $unrelated->roles()->attach($role);
    $now = now()->timestamp;
    DB::table('tenants')->whereIn('id', [$agency->tenant_id, $unrelated->tenant_id])->update(['iq_agency_enabled' => true]);

    $clientId = (string) Str::uuid();
    $unrelatedClientId = (string) Str::uuid();
    DB::table('iq_agency_clients')->insert([
        ['id' => $clientId, 'tenant_id' => $agency->tenant_id, 'name' => 'Cedar Workshop'],
        ['id' => $unrelatedClientId, 'tenant_id' => $unrelated->tenant_id, 'name' => 'Other tenant'],
    ]);
    $installation = static function (User $owner, string $hostname, ?string $client, ?int $trustedRevision) use ($now): array {
        $id = (string) Str::uuid();
        $row = ['id' => $id, 'tenant_id' => $owner->tenant_id, 'installation_uuid' => (string) Str::uuid(),
            'site_url' => 'https://' . $hostname . '.example.test/', 'site_digest' => hash('sha256', $hostname),
            'environment' => 'production', 'public_key' => str_repeat('x', 44),
            'access_digest' => hash('sha256', 'access-' . $id), 'access_expires_at' => $now + 900,
            'refresh_digest' => hash('sha256', 'refresh-' . $id), 'refresh_expires_at' => $now + 900,
            'agency_client_id' => $client, 'connection_revision' => 2, 'agency_management_revision' => $trustedRevision];
        DB::table('iq_installations')->insert($row);

        return $row;
    };
    $trusted = $installation($agency, 'agency', null, 2);
    $client = $installation($agency, 'client', $clientId, 2);
    $stale = $installation($agency, 'reauthorized', null, 1);
    $foreign = $installation($unrelated, 'unrelated', $unrelatedClientId, null);
    $agreement = (string) Str::uuid();
    DB::table('commercial_billing_agreements')->insert([
        'id' => $agreement, 'tenant_id' => $agency->tenant_id, 'product_id' => 'foomake-referrals-pro',
        'price_id' => 'price_test', 'quantity' => 2, 'currency' => 'cad', 'interval' => 'month', 'paid_through' => $now + 3600,
    ]);
    DB::table('iq_commercial_allocations')->insert([
        'agreement_id' => $agreement, 'installation_id' => $client['id'], 'issued_at' => $now, 'assignment_revision' => 4,
    ]);
    $grant = static function (string $action, array $site, int $expiry, ?string $target = null) use ($agency, $now): array {
        $token = bin2hex(random_bytes(32));
        $code = bin2hex(random_bytes(32));
        DB::table('iq_human_sessions')->insert([
            'challenge_id' => (string) Str::uuid(), 'tenant_id' => $agency->tenant_id, 'user_id' => $agency->id,
            'installation_uuid' => $site['installation_uuid'], 'site_url' => $site['site_url'], 'expires_at' => $now + 900,
            'token_digest' => hash('sha256', $token), 'sensitive_action' => $action, 'sensitive_target' => $target ?? (string) $agency->tenant_id,
            'sensitive_digest' => hash('sha256', $code), 'sensitive_expires_at' => $expiry,
        ]);

        return [$token, $code];
    };
    $url = '/api/commercial/v1/iq/agency/';
    [$buyer, $proof] = $grant('getAgencyPortfolio', $trusted, $now + 600);
    $this->withToken($buyer)->getJson($url . 'portfolio')->assertForbidden();
    $this->withToken($buyer)->getJson($url . 'clients', ['X-Commercial-Authorization' => $proof])->assertForbidden();
    $first = $this->withToken($buyer)->getJson($url . 'portfolio?limit=1', ['X-Commercial-Authorization' => $proof])
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(1, 'items')->json();
    $second = $this->getJson($url . 'portfolio?limit=2&cursor=' . rawurlencode($first['next_cursor']), ['X-Commercial-Authorization' => $proof])
        ->assertOk()->json();
    $rows = [...$first['items'], ...$second['items']];
    expect(array_column($rows, 'site_url'))->toContain($client['site_url'])->not->toContain('https://unrelated.example.test/');
    $clientRow = collect($rows)->firstWhere('id', $client['id']);
    expect($clientRow['client_id'])->toBe($clientId)
        ->and($clientRow['products'][0]['assignment_revision'])->toBe(4);
    $this->getJson($url . 'portfolio?cursor=' . rawurlencode($first['next_cursor'] . 'x'), ['X-Commercial-Authorization' => $proof])
        ->assertStatus(422);
    foreach ([$client, $stale] as $site) {
        [$token, $proof] = $grant('getAgencyPortfolio', $site, $now + 600);
        $this->withToken($token)->getJson($url . 'portfolio', ['X-Commercial-Authorization' => $proof])->assertForbidden();
    }
    [$token, $proof] = $grant('listClients', $trusted, $now - 1);
    $this->withToken($token)->getJson($url . 'clients', ['X-Commercial-Authorization' => $proof])->assertForbidden();
    [$token, $proof] = $grant('listClients', $trusted, $now + 600);
    $this->withToken($token)->getJson($url . 'clients', ['X-Commercial-Authorization' => $proof])->assertOk()
        ->assertExactJson(['items' => [['id' => $clientId, 'name' => 'Cedar Workshop']]]);
    $directoryToken = $token;
    $directoryProof = $proof;
    $draftHeaders = ['X-Commercial-Authorization' => $proof, 'Idempotency-Key' => 'agency-client-draft-approval'];
    $draft = $this->postJson($url . 'client-intents', ['name' => 'Maple Studio'], $draftHeaders)
        ->assertCreated()->assertJsonPath('name', 'Maple Studio')->json();
    $this->postJson($url . 'client-intents', ['name' => 'Maple Studio'], $draftHeaders)
        ->assertCreated()->assertExactJson($draft);
    $this->postJson($url . 'client-intents', ['name' => 'Substituted Studio'], $draftHeaders)->assertConflict();
    $this->assertDatabaseMissing('iq_agency_clients', ['id' => $draft['id']]);
    [$clientToken, $clientProof] = $grant('listClients', $client, $now + 600);
    $this->withToken($clientToken)->postJson($url . 'client-intents', ['name' => 'Client scope'], [
        ...$draftHeaders, 'X-Commercial-Authorization' => $clientProof,
    ])->assertForbidden();

    [$token, $proof] = $grant('listBillingDocuments', $client, $now + 600);
    $this->withToken($token)->getJson('/api/commercial/v1/billing/documents')->assertForbidden();
    Notification::fake();
    $auth = '/api/commercial/v1/iq/human-auth/requests';
    $verifier = bin2hex(random_bytes(32));
    $request = ['email' => $agency->email, 'purpose' => 'step_up', 'site_url' => $client['site_url'],
        'installation_uuid' => $client['installation_uuid'], 'challenge_verifier_hash' => hash('sha256', $verifier),
        'action_id' => 'getAgencyPortfolio', 'target_ref' => (string) $agency->tenant_id];
    $this->postJson($auth, $request, ['Idempotency-Key' => 'client-cannot-verify-portfolio'])->assertForbidden();
    $request['site_url'] = $trusted['site_url'];
    $request['installation_uuid'] = $trusted['installation_uuid'];
    $challenge = $this->withToken($buyer)->postJson($auth, $request, ['Idempotency-Key' => 'trusted-portfolio-verification'])
        ->assertCreated()->json('id');
    $code = '';
    Notification::assertSentOnDemand(IqVerificationCode::class, function (IqVerificationCode $notification) use (&$code): bool {
        $code = $notification->code;

        return true;
    });
    $exchangeProof = $this->postJson($auth . '/' . $challenge . '/email-verifications', [
        'code' => $code, 'challenge_verifier' => $verifier,
    ], ['Idempotency-Key' => 'agency-portfolio-email-verification'])->assertOk()->json('exchange_proof');
    $fresh = $this->postJson($auth . '/' . $challenge . '/exchange', [
        'exchange_proof' => $exchangeProof, 'challenge_verifier' => $verifier, 'installation_uuid' => $trusted['installation_uuid'],
    ], ['Idempotency-Key' => 'agency-portfolio-exchange'])->assertCreated()->json();
    $this->withToken($fresh['access_token'])->getJson($url . 'portfolio', [
        'X-Commercial-Authorization' => $fresh['commercial_authorization'],
    ])->assertOk();
    $this->travel(61)->seconds();
    Notification::fake();
    $request['action_id'] = 'createClient';
    $request['target_ref'] = $draft['id'];
    $challenge = $this->withToken($directoryToken)->postJson($auth, $request, ['Idempotency-Key' => 'standalone-client-verification'])
        ->assertCreated()->json('id');
    $code = '';
    Notification::assertSentOnDemand(IqVerificationCode::class, function (IqVerificationCode $notification) use (&$code): bool {
        $code = $notification->code;

        return true;
    });
    $exchangeProof = $this->postJson($auth . '/' . $challenge . '/email-verifications', [
        'code' => $code, 'challenge_verifier' => $verifier,
    ], ['Idempotency-Key' => 'standalone-client-email-code'])->assertOk()->json('exchange_proof');
    $approval = $this->postJson($auth . '/' . $challenge . '/exchange', [
        'exchange_proof' => $exchangeProof, 'challenge_verifier' => $verifier, 'installation_uuid' => $trusted['installation_uuid'],
    ], ['Idempotency-Key' => 'standalone-client-exchange'])->assertCreated()->json();
    $headers = ['X-Commercial-Authorization' => $approval['commercial_authorization'], 'Idempotency-Key' => $draft['id']];
    $this->withToken($approval['access_token'])->postJson($url . 'clients', ['name' => 'Substituted Studio'], $headers)
        ->assertConflict();
    $this->postJson($url . 'clients', ['name' => 'Maple Studio'], $headers)->assertCreated()
        ->assertExactJson(['id' => $draft['id'], 'name' => 'Maple Studio']);
    $this->postJson($url . 'clients', ['name' => 'Maple Studio'], $headers)->assertCreated();
    $this->withToken($directoryToken)->getJson($url . 'clients', ['X-Commercial-Authorization' => $directoryProof])
        ->assertOk()->assertJsonFragment(['id' => $draft['id'], 'name' => 'Maple Studio']);
    DB::table('iq_installations')->where('id', $trusted['id'])->update(['connection_revision' => 3]);
    $this->withToken($approval['access_token'])->postJson($url . 'clients', ['name' => 'Maple Studio'], $headers)->assertForbidden();
    DB::table('iq_installations')->where('id', $trusted['id'])->update(['connection_revision' => 2]);

    $grantTransfer = static function () use ($grant, $trusted, $client, $now): array {
        [$token, $proof] = $grant('changeSiteAssignment', $trusted, $now + 600);
        DB::table('iq_human_sessions')->where('token_digest', hash('sha256', $token))->update(['sensitive_target' => $client['id']]);

        return [$token, $proof];
    };
    $path = '/api/commercial/v1/sites/' . $client['id'];
    $action = $path . '/products/foomake-referrals/actions';
    [$token, $proof] = $grantTransfer();
    $headers = ['Idempotency-Key' => 'agency-transfer-synthetic', 'X-Commercial-Authorization' => $proof];
    $body = ['action' => 'transfer', 'expected_revision' => 4, 'destination_site_id' => $trusted['id']];
    $this->withToken($token)->postJson($action, [...$body, 'destination_site_id' => $foreign['id']], $headers)->assertForbidden();
    $this->postJson($action, [...$body, 'expected_revision' => 3], $headers)->assertConflict();
    $operation = $this->postJson($action, $body, $headers)->assertAccepted()->assertJsonPath('state', 'succeeded')->json();
    $this->postJson($action, $body, $headers)->assertAccepted()->assertExactJson($operation);
    $this->postJson($action, [...$body, 'destination_site_id' => $stale['id']], $headers)->assertConflict();
    $this->getJson($path . '/operations/' . $operation['id'])->assertOk()->assertExactJson($operation);
    $this->assertDatabaseHas('iq_commercial_allocations', ['agreement_id' => $agreement,
        'installation_id' => $trusted['id'], 'assignment_revision' => 5]);
    $this->assertDatabaseMissing('iq_commercial_allocations', ['agreement_id' => $agreement, 'installation_id' => $client['id'], 'deactivated_at' => null]);

    [$token, $proof] = $grantTransfer();
    $activate = ['action' => 'reactivate', 'expected_revision' => 5];
    $headers = ['Idempotency-Key' => 'allocate-second-agency-seat', 'X-Commercial-Authorization' => $proof];
    $this->withToken($token)->postJson($action, $activate, $headers)->assertAccepted();
    $this->postJson($action, $activate, $headers)->assertAccepted();
    expect(DB::table('iq_commercial_allocations')->where('agreement_id', $agreement)->whereNull('deactivated_at')->count())->toBe(2);
    $this->assertDatabaseHas('iq_commercial_allocations', ['agreement_id' => $agreement, 'installation_id' => $client['id'],
        'assignment_revision' => 6, 'deactivated_at' => null]);

    [$token, $proof] = $grant('getSitePriority', $trusted, $now + 600, 'foomake-referrals');
    $priority = '/api/commercial/v1/products/foomake-referrals/site-priority';
    $order = $this->withToken($token)->getJson($priority, ['X-Commercial-Authorization' => $proof])->assertOk()->json();
    expect($order['ordered_site_ids'])->toBe([$trusted['id'], $client['id']]);
    [$token, $proof] = $grant('putSitePriority', $trusted, $now + 600, 'foomake-referrals');
    $priorityHeaders = ['Idempotency-Key' => 'agency-reverse-production-order', 'X-Commercial-Authorization' => $proof];
    $reverse = ['ordered_site_ids' => [$client['id'], $trusted['id']], 'revision' => $order['revision']];
    $this->withToken($token)->putJson($priority, [...$reverse, 'ordered_site_ids' => [$client['id'], $foreign['id']]], $priorityHeaders)
        ->assertConflict();
    $saved = $this->putJson($priority, $reverse, $priorityHeaders)->assertOk()->json();
    expect($saved['ordered_site_ids'])->toBe($reverse['ordered_site_ids']);
    $this->putJson($priority, $reverse, $priorityHeaders)->assertOk()->assertExactJson($saved);

    [$token, $proof] = $grant('changeSiteAssignment', $trusted, $now + 600, $stale['id']);
    $this->withToken($token)->postJson('/api/commercial/v1/sites/' . $stale['id'] . '/products/foomake-referrals/actions', [
        'action' => 'activate', 'expected_revision' => 0,
    ], ['Idempotency-Key' => 'agency-over-capacity-key', 'X-Commercial-Authorization' => $proof])->assertConflict();

    foreach (range(1, 19) as $index) {
        $nonProduction = $installation($agency, 'staging-' . $index, $clientId, null);
        DB::table('iq_installations')->where('id', $nonProduction['id'])->update(['environment' => 'staging']);
        DB::table('iq_commercial_allocations')->insert([
            'agreement_id' => $agreement, 'installation_id' => $nonProduction['id'], 'issued_at' => $now,
        ]);
    }
    foreach (['development' => 202, 'staging' => 409] as $environment => $expectedStatus) {
        $candidate = $installation($agency, 'candidate-' . $environment, $clientId, null);
        DB::table('iq_installations')->where('id', $candidate['id'])->update(['environment' => $environment]);
        [$token, $proof] = $grant('changeSiteAssignment', $trusted, $now + 600, $candidate['id']);
        $this->withToken($token)->postJson('/api/commercial/v1/sites/' . $candidate['id'] . '/products/foomake-referrals/actions', [
            'action' => 'activate', 'expected_revision' => 0,
        ], ['Idempotency-Key' => 'agency-shared-pool-' . $environment, 'X-Commercial-Authorization' => $proof])
            ->assertStatus($expectedStatus);
    }
    [$clientToken, $clientProof] = $grant('getSitePriority', $client, $now + 600, 'foomake-referrals');
    $this->withToken($clientToken)->getJson($priority, ['X-Commercial-Authorization' => $clientProof])->assertForbidden();

    $this->travel(61)->seconds();
    $request['action_id'] = 'changeSiteAssignment';
    $request['target_ref'] = $foreign['id'];
    $this->withToken($directoryToken)->postJson($auth, $request, ['Idempotency-Key' => 'foreign-seat-no-email'])->assertForbidden();
    DB::table('iq_installations')->where('id', $client['id'])->update(['revoked_at' => now()->timestamp]);
    $request['target_ref'] = $client['id'];
    $this->postJson($auth, $request, ['Idempotency-Key' => 'release-disconnected-seat'])->assertCreated();
});
