<?php

declare(strict_types=1);

use App\Notifications\IqHandoverNotice;
use App\Support\Billing\CommercialStripeBilling;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

require_once dirname(__DIR__, 2) . '/Support/iq-handover-scenario.php';

it('releases an agency seat, binds one client subscription and revokes the former installation credentials after settlement', function (bool $settle, bool $existing = false, bool $full = false, bool $abandoned = false): void {
    $this->freezeTime();
    [
        'now' => $now,
        'agency' => $agency,
        'recipient' => $recipient,
        'outsider' => $outsider,
        'management' => $management,
        'site' => $site,
        'agreementId' => $agreementId,
        'grant' => $grant,
        'create' => $create,
        'path' => $path,
        'input' => $input,
    ] = iqHandoverScenario();
    $this->postJson($path, array_replace($input, ['expected_website_revision' => 2]), $create)
        ->assertConflict()->assertJsonPath('code', 'stale_revision');
    $handover = $this->postJson($path, $input, $create)->assertCreated()->assertJsonPath('state', 'invited')->json();
    $this->postJson($path, $input, $create)->assertCreated()->assertExactJson($handover);
    expect(strtotime($handover['expires_at']))->toBe($now + 7 * 86400)
        ->and(DB::table('iq_commercial_allocations')->where('agreement_id', $agreementId)->whereNull('deactivated_at')->count())->toBe(0);
    $this->postJson($path, $input, $grant($agency, $management, 'createHandover', $site['id']))->assertConflict();
    $refresh = fn () => $this->postJson('/api/commercial/v1/installation/entitlements', [
        'product_id' => 'foomake-referrals', 'client_version' => '0.2.7',
        'supported_receipt_versions' => ['foomake-referrals-legacy-v1'],
    ], ['Authorization' => 'Bearer ' . $site['token']]);
    $transition = $refresh()->assertOk()->assertJsonPath('status', 'active')->json();
    expect(strtotime($transition['valid_until']))->toBe($now + 7 * 86400);
    $invitation = App\Http\Controllers\IqHandoverController::invitationToken($handover['id']);
    $this->postJson('/api/commercial/v1/handover/accept', ['invitation_token' => $invitation],
        $grant($outsider, $site, 'acceptHandover', $handover['id']))->assertForbidden();
    $accept = $grant($recipient, $site, 'acceptHandover', $handover['id']);
    if ($existing) {
        Http::preventStrayRequests();
        $current = (string) Str::uuid();
        DB::table('commercial_billing_agreements')->insert(['id' => $current, 'tenant_id' => $recipient->tenant_id,
            'product_id' => 'foomake-referrals-pro', 'price_id' => 'price_client', 'currency' => 'cad', 'interval' => 'month',
            'quantity' => 1, 'paid_through' => $now + 10 * 86400, 'stripe_subscription_id' => 'sub_current']);
        if ($full) {
            $other = [...$site, 'id' => (string) Str::uuid(), 'tenant_id' => $recipient->tenant_id, 'agency_client_id' => null,
                'installation_uuid' => (string) Str::uuid(), 'site_url' => 'https://other.example.test/',
                'site_digest' => hash('sha256', 'other-site'), 'access_digest' => hash('sha256', 'other-access'),
                'refresh_digest' => hash('sha256', 'other-refresh')];
            unset($other['token']);
            DB::table('iq_installations')->insert($other);
            DB::table('iq_commercial_allocations')->insert(['agreement_id' => $current,
                'installation_id' => $other['id'], 'issued_at' => $now, 'assignment_revision' => 1]);
            $this->postJson('/api/commercial/v1/handover/accept', ['invitation_token' => $invitation], $accept)
                ->assertConflict()->assertJsonPath('code', 'production_capacity_required');
            $refresh()->assertOk()->assertJsonPath('status', 'active');
            DB::table('commercial_billing_agreements')->where('id', $current)->update(['quantity' => 2]);
        }
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson('/api/commercial/v1/handover/accept', ['invitation_token' => $invitation], $accept)
                ->assertAccepted()->assertJsonPath('ownership_established', true);
        }
        $refresh()->assertForbidden();
        $this->assertDatabaseHas('iq_client_handovers', ['id' => $handover['id'], 'destination_agreement_id' => $current]);
        $this->assertDatabaseHas('iq_commercial_allocations', ['agreement_id' => $current,
            'installation_id' => $site['id'], 'deactivated_at' => null]);
        expect(DB::table('commercial_billing_agreements')->where('tenant_id', $recipient->tenant_id)->count())->toBe(1);
        Http::assertNothingSent();

        return;
    }
    $this->postJson('/api/commercial/v1/handover/accept', ['invitation_token' => $invitation], $accept)
        ->assertAccepted()->assertJsonPath('state', 'succeeded');
    $this->getJson($path . '/' . $handover['id'], $grant($agency, $management, 'getHandover', $handover['id']))
        ->assertOk()->assertJsonPath('state', 'accepted')->assertJsonMissingPath('recipient_email');
    if (! $settle) {
        $this->travel(7)->days();
        $refresh()->assertOk()->assertJsonPath('status', 'denied');
        expect(App\Http\Controllers\IqHandoverController::recipientReserved(
            $recipient->tenant_id,
            $site['site_url'],
        ))->toBeFalse();
        $this->postJson('/api/commercial/v1/handover/accept', ['invitation_token' => $invitation],
            $grant($recipient, $site, 'acceptHandover', $handover['id']))->assertForbidden();
        Notification::fake();
        $this->artisan('iq:notify-expired-handovers')->assertSuccessful();
        $this->artisan('iq:notify-expired-handovers')->assertSuccessful();
        Notification::assertSentOnDemandTimes(IqHandoverNotice::class, 1);
        Notification::assertSentOnDemand(
            IqHandoverNotice::class,
            fn (IqHandoverNotice $notice, array $channels, AnonymousNotifiable $target): bool
                => $target->routeNotificationFor('mail') === $recipient->email,
        );

        return;
    }
    Http::preventStrayRequests();
    $expiredCheckout = ['id' => 'cs_test_receiver', 'livemode' => false, 'mode' => 'subscription',
        'subscription' => null, 'invoice' => null, 'status' => 'expired', 'payment_status' => 'unpaid'];
    Http::fake([
        'https://api.stripe.com/v1/prices/price_fixture*' => Http::response(['id' => 'price_fixture', 'livemode' => false,
            'active' => true, 'currency' => 'cad', 'recurring' => ['interval' => 'month'], 'tiers_mode' => 'volume',
            'tiers' => [['up_to' => null, 'unit_amount' => 1250]]]),
        'https://api.stripe.com/v1/checkout/sessions/cs_test_receiver' => $abandoned
            ? Http::sequence()->push(array_replace($expiredCheckout, ['status' => 'open']))->push($expiredCheckout)
            : Http::response(['livemode' => false, 'customer' => 'cus_receiver', 'subscription' => 'sub_receiver',
                'invoice' => 'in_receiver', 'status' => 'complete', 'payment_status' => 'paid']),
        'https://api.stripe.com/v1/checkout/sessions' => Http::response(['livemode' => false, 'id' => 'cs_test_receiver',
            'url' => 'https://checkout.stripe.com/c/pay/cs_test_receiver']),
    ]);
    $base = '/api/commercial/v1/checkout';
    $quote = $this->postJson($base . '/quotes', ['product_id' => 'foomake-referrals', 'edition_slug' => 'foomake-referrals-pro',
        'currency' => 'CAD', 'interval' => 'month', 'production_sites' => 1, 'intended_for' => 'own_business', 'handover_id' => $handover['id']],
        $grant($recipient, $site))->assertCreated()->json('id');
    $approver = $grant($recipient, $site, 'startCheckout', $quote);
    $this->postJson($base . '/quotes/' . $quote . '/session', [], $approver)->assertCreated();
    $receiver = DB::table('commercial_billing_agreements')->where('tenant_id', $recipient->tenant_id)->firstOrFail();
    if ($abandoned) {
        $this->getJson($base . '/operations/' . $quote, $approver)->assertOk()
            ->assertJsonPath('state', 'action_required')
            ->assertJsonPath('action_url', 'https://checkout.stripe.com/c/pay/cs_test_receiver');
        $this->assertDatabaseHas('iq_client_handovers', ['id' => $handover['id'], 'paid_at' => null, 'checkout_started_at' => $now]);
        $event = json_encode(['id' => 'evt_handover_checkout_expired', 'created' => $now, 'type' => 'checkout.session.expired',
            'livemode' => false, 'data' => ['object' => $expiredCheckout + ['metadata' => [
                CommercialStripeBilling::AGREEMENT_METADATA => $receiver->id,
            ]]]], JSON_THROW_ON_ERROR);
        $signature = 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $event, 'whsec_handover_fixture');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->call('POST', '/billing/stripe/webhook', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $signature,
            ], $event)->assertOk();
        }
        $this->assertDatabaseHas('iq_client_handovers', ['id' => $handover['id'], 'paid_at' => null, 'checkout_started_at' => null]);
        $this->getJson($base . '/operations/' . $quote, $approver)->assertOk()->assertJsonPath('state', 'canceled');
        $this->postJson($base . '/quotes/' . $quote . '/session', [], $approver)->assertConflict();
        $refresh()->assertOk()->assertJsonPath('status', 'active');
        $replacementQuote = $this->postJson($base . '/quotes', ['product_id' => 'foomake-referrals',
            'edition_slug' => 'foomake-referrals-pro', 'currency' => 'CAD', 'interval' => 'month', 'production_sites' => 1,
            'intended_for' => 'own_business', 'handover_id' => $handover['id']], $grant($recipient, $site))->assertCreated()->json('id');
        expect($replacementQuote)->not->toBe($quote);
        $this->postJson($base . '/quotes/' . $replacementQuote . '/session', [], $approver)->assertForbidden();

        return;
    }
    $invoice = ['id' => 'in_receiver', 'livemode' => false, 'status' => 'paid', 'amount_paid' => 1250, 'currency' => 'cad',
        'customer' => 'cus_receiver', 'status_transitions' => ['paid_at' => $now], 'parent' => ['subscription_details' => ['subscription' => 'sub_receiver',
            'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $receiver->id]]],
        'lines' => ['has_more' => false, 'data' => [['currency' => 'cad', 'quantity' => 1, 'amount' => 1250,
            'pricing' => ['price_details' => ['price' => 'price_fixture']], 'period' => ['end' => $now + 30 * 86400]]]]];
    $payload = json_encode(['id' => 'evt_paid_handover', 'created' => $now, 'type' => 'invoice.payment_succeeded',
        'livemode' => false, 'data' => ['object' => $invoice]], JSON_THROW_ON_ERROR);
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't=' . $now . ',v1='
        . hash_hmac('sha256', $now . '.' . $payload, 'whsec_handover_fixture')];
    for ($index = 0; $index < 2; $index++) {
        $this->call('POST', '/billing/stripe/webhook', [], [], [], $headers, $payload)->assertOk();
    }
    $refresh()->assertForbidden();
    $this->getJson($base . '/operations/' . $quote, $approver)->assertOk()->assertJsonPath('state', 'succeeded');
    $this->assertDatabaseHas('iq_installations', ['id' => $site['id'], 'tenant_id' => $recipient->tenant_id,
        'agency_client_id' => null, 'revoked_at' => $now]);
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $agreementId, 'stripe_subscription_id' => 'sub_agency']);
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $receiver->id, 'stripe_subscription_id' => 'sub_receiver']);
    $this->assertDatabaseHas('iq_commercial_allocations', ['agreement_id' => $receiver->id,
        'installation_id' => $site['id'], 'deactivated_at' => null]);
    $installationKey = sodium_crypto_sign_keypair();
    $public = sodium_crypto_sign_publickey($installationKey);
    $claim = ['site_url' => $site['site_url'], 'installation_uuid' => $site['installation_uuid'],
        'public_key' => base64_encode($public), 'environment' => 'production', 'reconnect' => true];
    $enrollment = '/api/commercial/v1/iq/enrollment';
    $this->postJson($enrollment, $claim, $grant($agency, $site))->assertConflict();
    $this->postJson($enrollment, $claim, $approver)->assertConflict();
    $clientSession = $grant($recipient, $site);
    $challenge = $this->postJson($enrollment, $claim, $clientSession)->assertCreated()->json();
    $signed = static function (string $action) use ($installationKey, $site, $public, $challenge): array {
        $nonce = bin2hex(random_bytes(16));
        $transcript = json_encode(['foomake-iq-enrollment-v1', $action, $challenge['id'], $challenge['nonce'], $nonce,
            $site['site_url'], $site['installation_uuid'], 'production', '', '', hash('sha256', $public), $challenge['deadline']],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return ['request_nonce' => $nonce, 'signature' => base64_encode(
            sodium_crypto_sign_detached($transcript, sodium_crypto_sign_secretkey($installationKey)),
        )];
    };
    $proof = $this->postJson("$enrollment/{$challenge['id']}/proof", $signed('poll'), $clientSession)->assertOk()->json('exchange_proof');
    $credentials = $this->postJson("$enrollment/{$challenge['id']}/exchange", [
        ...$signed('exchange'), 'exchange_proof' => $proof,
    ], $clientSession)->assertCreated()->assertJsonPath('installation_id', $site['id'])->json();
    $this->postJson('/api/commercial/v1/installation/entitlements', [
        'product_id' => 'foomake-referrals', 'client_version' => '0.2.7',
        'supported_receipt_versions' => ['foomake-referrals-legacy-v1'],
    ], ['Authorization' => 'Bearer ' . $credentials['access_token']])->assertOk()->assertJsonPath('status', 'active');
    $refresh()->assertForbidden();
})->with([
    'verified purchase' => [true],
    'unpaid expiry' => [false],
    'existing paid seat' => [false, true],
    'existing subscription gains capacity' => [false, true, true],
    'abandoned Checkout expires unpaid' => [true, false, false, true],
]);

it('keeps every agency allocation until a multi-product handover commits', function (string $scenario): void {
    $this->freezeTime();
    [
        'now' => $now,
        'agency' => $agency,
        'recipient' => $recipient,
        'outsider' => $outsider,
        'install' => $install,
        'management' => $management,
        'site' => $site,
        'agreementId' => $agreementId,
        'grant' => $grant,
        'create' => $create,
        'path' => $path,
        'input' => $input,
    ] = iqHandoverScenario();
    $agreements = DB::table('commercial_billing_agreements');
    $slots = DB::table('iq_commercial_allocations');
    $other = (string) Str::uuid();
    $base = ['price_id' => 'price_test', 'currency' => 'cad', 'interval' => 'month', 'quantity' => 1, 'paid_through' => $now + 30 * 86400];
    $agreements->insert($base + ['id' => $other, 'tenant_id' => $agency->tenant_id,
        'product_id' => 'second-pro', 'stripe_subscription_id' => 'sub_other']);
    $slots->insert(['agreement_id' => $other, 'installation_id' => $site['id'], 'issued_at' => $now, 'assignment_revision' => 4]);
    $this->postJson($path, $input, $create)->assertConflict();
    $input['product_ids'][] = 'second-pro';
    $input['expected_assignment_revisions']['second-pro'] = 4;
    $this->postJson($path, $input, $create)->assertUnprocessable();
    $input['handover_policy'] = 'atomic_acceptance';
    $invite = $this->postJson($path, $input, $create)->assertCreated()->assertJsonMissingPath('agency_seat_released_at')->json();
    expect(strtotime($invite['expires_at']))->toBe($now + 7 * 86400);
    $accept = '/api/commercial/v1/handover/accept';
    $proof = ['invitation_token' => App\Http\Controllers\IqHandoverController::invitationToken($invite['id'])];
    $authorized = $grant($recipient, $site, 'acceptHandover', $invite['id']);
    $this->assertDatabaseHas('iq_installations', ['id' => $site['id'], 'revoked_at' => null]);
    $oldSession = $grant($agency, $site);
    $oldSessionDigest = hash('sha256', substr($oldSession['Authorization'], 7));
    $this->postJson($accept, $proof, $grant($outsider, $site, 'acceptHandover', $invite['id']))->assertForbidden();
    $destinations = [];
    foreach (['foomake-referrals-pro', 'second-pro'] as $i => $slug) {
        $id = (string) Str::uuid();
        $destinations[] = $id;
        $agreements->insert(array_replace($base, ['id' => $id, 'tenant_id' => $recipient->tenant_id,
            'product_id' => $slug, 'stripe_subscription_id' => 'sub_recipient_' . $i,
            'paid_through' => $scenario === 'failed payment' && $i === 1 ? null : $base['paid_through']]));
    }
    if ($scenario === 'failed payment') {
        $oldEnd = $now - 3600;
        (clone $agreements)->where('id', $destinations[1])->update(['paid_through' => $oldEnd, 'stripe_customer_id' => 'cus_handover']);
        $event = json_encode(['id' => 'evt_multi_renewal', 'type' => 'invoice.payment_failed', 'created' => $now,
            'livemode' => false, 'data' => ['object' => [
                'id' => 'in_multi_renewal', 'livemode' => false, 'status' => 'open', 'billing_reason' => 'subscription_cycle',
                'currency' => 'cad', 'customer' => 'cus_handover', 'amount_remaining' => 1250,
                'parent' => ['subscription_details' => ['subscription' => 'sub_recipient_1',
                    'metadata' => ['foomake_commercial_agreement' => $destinations[1]]]],
                'lines' => ['has_more' => false, 'data' => [['currency' => 'cad', 'quantity' => 1,
                    'pricing' => ['price_details' => ['price' => 'price_test']],
                    'period' => ['start' => $oldEnd, 'end' => $oldEnd + 30 * 86400]]]],
            ]]], JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', "$now.$event", 'whsec_handover_fixture');
        $this->call('POST', '/billing/stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t=$now,v1=$signature",
        ], $event)->assertOk();
        $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $destinations[1],
            'paid_through' => $oldEnd, 'renewal_failure_invoice_id' => 'in_multi_renewal']);
    }
    if ($scenario === 'no capacity') {
        $filled = $install('other-website', null);
        DB::table('iq_installations')->where('id', $filled['id'])->update(['tenant_id' => $recipient->tenant_id]);
        $slots->insert(['agreement_id' => $destinations[1], 'installation_id' => $filled['id'], 'issued_at' => $now]);
    }
    if ($scenario === 'collision') {
        $collision = $install('independent-record', null);
        DB::table('iq_installations')->where('id', $collision['id'])->update(['tenant_id' => $recipient->tenant_id,
            'site_url' => $site['site_url'], 'site_digest' => App\Support\Billing\IqDeclaredSite::digest($recipient->tenant_id, $site['site_url'])]);
    }
    if ($scenario === 'stale assignment') {
        (clone $slots)->where('agreement_id', $other)->update(['assignment_revision' => 7]);
    }
    if ($scenario === 'interrupted commit') {
        $interrupted = false;
        DB::listen(static function ($query) use (&$interrupted, $destinations): void {
            if (!$interrupted && str_starts_with(strtolower($query->sql), 'insert into')
                && str_contains($query->sql, 'iq_commercial_allocations') && array_intersect($destinations, $query->bindings)) {
                $interrupted = true;
                throw new RuntimeException('Injected interruption after writing a destination allocation.');
            }
        });
        $this->postJson($accept, $proof, $authorized)->assertStatus(500);
        expect($interrupted)->toBeTrue();
        $this->assertDatabaseHas('iq_client_handovers', ['id' => $invite['id'], 'paid_at' => null, 'accepted_at' => null]);
    } elseif ($scenario === 'abandoned') {
        $this->travel(8)->days();
        $this->artisan('iq:notify-expired-handovers')->assertSuccessful();
    } elseif ($scenario === 'expired') {
        $this->travel(7)->days();
        $authorized = $grant($recipient, $site, 'acceptHandover', $invite['id']);
        $this->postJson($accept, $proof, $authorized)->assertForbidden();
    } elseif ($scenario !== 'success') {
        $response = $this->postJson($accept, $proof, $authorized)->assertConflict();
        if ($scenario === 'collision') {
            $response->assertJsonPath('code', 'website_reconciliation_required');
        }
    }
    $this->assertDatabaseHas('iq_installations', ['id' => $site['id'], 'tenant_id' => $agency->tenant_id, 'revoked_at' => null]);
    expect((clone $slots)->where('installation_id', $site['id'])->whereNull('deactivated_at')->count())->toBe(2);
    $this->assertDatabaseHas('iq_human_sessions', ['token_digest' => $oldSessionDigest, 'revoked_at' => null]);
    if ($scenario !== 'success') {
        expect((clone $slots)->where('installation_id', $site['id'])->whereIn('agreement_id', $destinations)->count())->toBe(0);
        if ($scenario === 'no capacity' || $scenario === 'failed payment') {
            $this->postJson('/api/commercial/v1/checkout/quotes', ['product_id' => 'foomake-referrals',
                'edition_slug' => 'foomake-referrals-pro', 'currency' => 'CAD', 'interval' => 'month',
                'production_sites' => 1, 'intended_for' => 'own_business', 'handover_id' => $invite['id']],
                $grant($recipient, $site))->assertForbidden();
            $this->assertDatabaseCount('iq_checkout_quotes', 0);
        }
        if ($scenario === 'expired') {
            $this->postJson($path, $input, $grant($agency, $management, 'createHandover', $site['id']))->assertCreated();
            $this->postJson($accept, $proof, $authorized)->assertForbidden();
        }
        return;
    }
    $this->postJson($accept, $proof, $authorized)->assertAccepted()->assertJsonPath('ownership_established', true);
    $this->postJson($accept, $proof, $authorized)->assertAccepted();
    $this->assertDatabaseHas('iq_installations', ['id' => $site['id'], 'tenant_id' => $recipient->tenant_id, 'revoked_at' => $now]);
    expect((clone $slots)->whereIn('agreement_id', [$agreementId, $other])->whereNull('deactivated_at')->count())->toBe(0)
        ->and((clone $slots)->whereIn('agreement_id', $destinations)->whereNull('deactivated_at')->count())->toBe(2);
    $this->assertDatabaseHas('iq_human_sessions', ['token_digest' => $oldSessionDigest, 'revoked_at' => $now]);
    $this->postJson('/api/commercial/v1/installation/entitlements', [
        'product_id' => 'foomake-referrals', 'client_version' => '0.2.11',
        'supported_receipt_versions' => ['foomake-referrals-legacy-v1'],
    ], ['Authorization' => 'Bearer ' . $site['token']])->assertForbidden();
    $this->assertDatabaseCount('iq_checkout_quotes', 0);
})->with(['success', 'failed payment', 'expired', 'no capacity', 'collision', 'stale assignment', 'abandoned', 'interrupted commit']);
