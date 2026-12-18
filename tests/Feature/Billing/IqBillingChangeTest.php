<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use App\Notifications\IqVerificationCode;
use App\Support\Billing\CommercialStripeBilling;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

it('previews the exact Stripe proration and applies the seat increase once the bound invoice is paid', function (): void {
    $this->freezeTime();
    config(['services.stripe.secret' => 'sk_test_fixture', 'services.stripe.commercial_test_prices' => '{}']);
    $user = User::factory()->create();
    $user->roles()->attach(Role::firstOrCreate(['name' => 'admin']));
    $id = (string) Str::uuid();
    $site = (string) Str::uuid();
    $uuid = (string) Str::uuid();
    $now = now()->timestamp;
    $end = $now + 604800;
    $url = 'https://upgrade.example.test/';
    $token = bin2hex(random_bytes(32));
    $proof = bin2hex(random_bytes(32));
    DB::table('iq_installations')->insert([
        'id' => $site, 'tenant_id' => $user->tenant_id, 'installation_uuid' => $uuid, 'site_url' => $url,
        'site_digest' => hash('sha256', $site), 'environment' => 'production', 'public_key' => str_repeat('x', 44),
        'access_digest' => hash('sha256', 'billing-change-device'), 'access_expires_at' => $now + 900,
        'refresh_digest' => hash('sha256', 'billing-change-rotation'), 'refresh_expires_at' => $now + 900,
    ]);
    $addHuman = fn ($bearer, $action, $target, $approval) => DB::table('iq_human_sessions')->insert([
        'challenge_id' => (string) Str::uuid(), 'tenant_id' => $user->tenant_id, 'user_id' => $user->id,
        'installation_uuid' => $uuid, 'site_url' => $url, 'token_digest' => hash('sha256', $bearer), 'expires_at' => $now + 900,
        'sensitive_action' => $action, 'sensitive_target' => $target, 'sensitive_digest' => hash('sha256', $approval),
        'sensitive_expires_at' => $now + 600,
    ]);
    $addHuman($token, 'listSubscriptions', (string) $user->tenant_id, $proof);
    DB::table('commercial_billing_agreements')->insert([
        'id' => $id, 'tenant_id' => $user->tenant_id, 'product_id' => 'foomake-referrals-pro', 'quantity' => 1, 'price_id' => 'price_historical',
        'currency' => 'cad', 'interval' => 'month', 'stripe_subscription_id' => 'sub_fixture_change', 'stripe_customer_id' => 'cus_fixture_change',
        'last_paid_invoice_id' => 'in_cycle_paid', 'paid_through' => $end,
    ]);
    $status = 'initial';
    $stripes = 0;
    $amount = 1050;
    Http::preventStrayRequests();
    Http::fake(function ($request) use (&$status, &$stripes, &$amount, $id, $end, $now) {
        $provider = parse_url($request->url(), PHP_URL_PATH);
        if ($provider === '/v1/invoices/create_preview') {
            return Http::response([
                'livemode' => false, 'customer' => 'cus_fixture_change', 'currency' => 'cad', 'amount_due' => $amount, 'total' => $amount,
                'total_discount_amounts' => [], 'total_taxes' => [], 'lines' => ['has_more' => false, 'data' => [
                    ['amount' => 1550, 'currency' => 'cad'], ['amount' => -500, 'currency' => 'cad'],
                ]],
            ]);
        }
        if ($provider === '/v1/invoices/in_change') {
            return Http::response([
                'id' => 'in_change', 'livemode' => false, 'currency' => 'cad', 'customer' => 'cus_fixture_change',
                'subscription' => 'sub_fixture_change', 'billing_reason' => 'subscription_update', 'status' => $status === 'settled' ? 'paid' : 'open',
                'amount_due' => 1050, 'total' => 1050, 'amount_paid' => $status === 'settled' ? 1050 : 0,
                'lines' => ['has_more' => false, 'data' => [['amount' => 1550, 'currency' => 'cad'], ['amount' => -500, 'currency' => 'cad']]],
                'total_discount_amounts' => [], 'total_taxes' => [],
            ]);
        }
        if ($provider === '/v1/invoice_payments') {
            return Http::response(['has_more' => false, 'data' => [[
                'invoice' => 'in_change', 'livemode' => false, 'payment' => ['payment_intent' => [
                    'livemode' => false, 'customer' => 'cus_fixture_change', 'status' => 'requires_payment_method',
                ]],
            ]]]);
        }
        if ($request->method() === 'POST') {
            expect($request['payment_behavior'])->toBe('pending_if_incomplete')
                ->and($request['proration_date'])->toBe($now)
                ->and($request['items'][0]['price'])->toBe('price_historical');
            $stripes++;
            $status = 'attempted';
        }

        return Http::response([
            'id' => 'sub_fixture_change', 'customer' => 'cus_fixture_change', 'livemode' => false, 'status' => 'active',
            'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $id],
            'collection_method' => 'charge_automatically', 'currency' => 'cad',
            'latest_invoice' => $status === 'initial' ? 'in_cycle_paid' : 'in_change',
            'pending_update' => $status === 'attempted' ? ['expires_at' => $now + 3600] : null,
            'items' => ['has_more' => false, 'data' => [[
                'id' => 'si_original', 'quantity' => $status === 'settled' ? 2 : 1, 'current_period_end' => $end,
                'price' => ['id' => 'price_historical', 'currency' => 'cad', 'recurring' => ['interval' => 'month']],
            ]]],
        ]);
    });
    $prefix = '/api/commercial/v1/billing/subscriptions/' . $id;
    $key = ['Idempotency-Key' => 'preview-upgrade-idempotency'];
    $terms = ['kind' => 'upgrade', 'production_sites' => 2];
    $this->postJson($prefix . '/previews', $terms, $key)->assertForbidden();
    $this->withToken($token)->postJson(str_replace($id, (string) Str::uuid(), $prefix) . '/previews', $terms, $key)->assertForbidden();
    $quote = $this->postJson($prefix . '/previews', $terms, $key)->assertCreated()->assertJsonPath('amount_due', 1050)
        ->assertJsonPath('unused_time_credit', 500)->json();
    $this->postJson($prefix . '/previews', $terms, $key)->assertCreated()->assertExactJson($quote);
    Notification::fake();
    $verifier = bin2hex(random_bytes(32));
    $auth = '/api/commercial/v1/iq/human-auth/requests';
    $start = ['email' => $user->email, 'purpose' => 'step_up', 'site_url' => $url, 'installation_uuid' => $uuid,
        'challenge_verifier_hash' => hash('sha256', $verifier), 'action_id' => 'confirmBillingChange', 'target_ref' => $quote['id']];
    $this->postJson($auth, [...$start, 'target_ref' => (string) Str::uuid()], ['Idempotency-Key' => 'foreign-upgrade-challenge'])->assertForbidden();
    $challenge = $this->postJson($auth, $start, ['Idempotency-Key' => 'billing-upgrade-challenge'])->assertCreated()->json('id');
    $code = '';
    Notification::assertSentOnDemand(IqVerificationCode::class, function (IqVerificationCode $notification) use (&$code): bool {
        $code = $notification->code;
        return true;
    });
    $exchangeProof = $this->postJson($auth . '/' . $challenge . '/email-verifications', [
        'code' => $code, 'challenge_verifier' => $verifier,
    ], ['Idempotency-Key' => 'billing-upgrade-verification'])->assertOk()->json('exchange_proof');
    $authorization = $this->postJson($auth . '/' . $challenge . '/exchange', [
        'exchange_proof' => $exchangeProof, 'challenge_verifier' => $verifier, 'installation_uuid' => $uuid,
    ], ['Idempotency-Key' => 'billing-upgrade-proof-exchange'])->assertCreated()->assertJsonPath('target_ref', $quote['id'])->json();
    $confirmToken = $authorization['access_token'];
    $confirmation = ['quote_id' => $quote['id'], 'confirmed' => true];
    $headers = ['Idempotency-Key' => 'confirm-upgrade-idempotency', 'X-Commercial-Authorization' => $authorization['commercial_authorization']];
    $this->postJson($prefix . '/changes', $confirmation, $headers)->assertForbidden();
    $amount = 1125;
    $this->withToken($confirmToken)->postJson($prefix . '/changes', $confirmation, $headers)->assertConflict();
    expect($stripes)->toBe(0);
    $amount = 1050;
    $this->postJson($prefix . '/changes', $confirmation, $headers)->assertAccepted()->assertJsonPath('state', 'action_required');
    $this->postJson($prefix . '/changes', $confirmation, $headers)->assertAccepted();
    expect($stripes)->toBe(1);
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'quantity' => 1, 'last_paid_invoice_id' => 'in_cycle_paid']);
    $status = 'settled';
    $this->getJson('/api/commercial/v1/billing/operations/' . $quote['id'])->assertOk()->assertJsonPath('state', 'succeeded');
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'quantity' => 2, 'paid_through' => $end]);
});

it('keeps the paid allowance until the confirmed Stripe schedule settles the next renewal', function (bool $annual, bool $failFirst = false): void {
    $this->freezeTime();
    config(['services.stripe.secret' => 'sk_test_fixture', 'services.stripe.commercial_test_prices' => '{}']);
    $user = User::factory()->create();
    $id = (string) Str::uuid();
    $site = (string) Str::uuid();
    $change = (string) Str::uuid();
    $now = now()->timestamp;
    $start = $now - 604800;
    $renewal = $now + 86400;
    $oldInterval = $annual ? 'year' : 'month';
    $oldPrice = $annual ? 'price_annual' : 'price_historical';
    $newQuantity = $annual ? 2 : 1;
    DB::table('iq_installations')->insert([
        'id' => $site, 'tenant_id' => $user->tenant_id, 'installation_uuid' => (string) Str::uuid(), 'site_url' => 'https://downgrade.test.invalid/',
        'site_digest' => hash('sha256', $site), 'environment' => 'production', 'public_key' => str_repeat('x', 44),
        'access_digest' => hash('sha256', 'downgrade-device'), 'access_expires_at' => $now + 900,
        'refresh_digest' => hash('sha256', 'downgrade-queued'), 'refresh_expires_at' => $now + 900,
    ]);
    DB::table('commercial_billing_agreements')->insert([
        'id' => $id, 'tenant_id' => $user->tenant_id, 'product_id' => 'foomake-referrals-pro', 'quantity' => 2, 'price_id' => $oldPrice,
        'currency' => 'cad', 'interval' => $oldInterval, 'stripe_subscription_id' => 'sub_schedule_fixture', 'stripe_customer_id' => 'cus_schedule_fixture',
        'last_paid_invoice_id' => 'in_paid_base', 'paid_through' => $renewal,
    ]);
    $retained = (string) Str::uuid();
    $peer = (array) DB::table('iq_installations')->where('id', $site)->first();
    DB::table('iq_installations')->insert(array_replace($peer, [
        'id' => $retained, 'installation_uuid' => (string) Str::uuid(), 'site_url' => 'https://retain.test.invalid/',
        'site_digest' => hash('sha256', $retained), 'access_digest' => hash('sha256', 'keep-access'),
        'refresh_digest' => hash('sha256', 'keep-refresh'),
    ]));
    DB::table('iq_commercial_allocations')->insert([
        ['agreement_id' => $id, 'installation_id' => $site, 'issued_at' => $start, 'priority_position' => 1],
        ['agreement_id' => $id, 'installation_id' => $retained, 'issued_at' => $start + 1, 'priority_position' => 0],
    ]);
    DB::table('iq_billing_changes')->insert([
        'id' => $change, 'agreement_id' => $id, 'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'installation_id' => $site,
        'connection_revision' => 0, 'request_digest' => hash('sha256', $change), 'input_digest' => hash('sha256', 'downgrade-terms'),
        'confirmation_digest' => hash('sha256', 'authorized-schedule'), 'proration_at' => $now, 'expires_at' => $now + 600,
        'terms' => json_encode([
            'subscription' => 'sub_schedule_fixture', 'customer' => 'cus_schedule_fixture', 'prior_invoice' => 'in_paid_base',
            'prior_price' => $oldPrice, 'prior_quantity' => 2, 'prior_interval' => $oldInterval, 'prior_end' => $renewal,
            'prior_start' => $start, 'currency' => 'cad', 'item' => 'si_site', 'price' => 'price_historical', 'quantity' => $newQuantity,
            'interval' => 'month', 'scheduled' => true, 'automatic_tax' => false,
        ], JSON_THROW_ON_ERROR),
        'financials' => json_encode(['amount_due' => 0, 'next_total' => 1250], JSON_THROW_ON_ERROR), 'state' => 'processing',
    ]);
    $settled = false;
    $writes = 0;
    Http::preventStrayRequests();
    Http::fake(function ($request) use ($id, $start, $renewal, $oldPrice, $newQuantity, $annual, &$settled, &$writes) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/v1/subscription_schedules') {
            $writes++;
            return Http::response(['id' => 'sub_sched_fixture', 'livemode' => false, 'customer' => 'cus_schedule_fixture',
                'subscription' => 'sub_schedule_fixture', 'status' => 'active', 'current_phase' => ['start_date' => $start, 'end_date' => $renewal]]);
        }
        if ($path === '/v1/subscription_schedules/sub_sched_fixture') {
            $writes++;
            expect($request['phases'][0]['items'][0]['quantity'])->toBe(2)->and($request['phases'][1]['proration_behavior'])->toBe('none');
            return Http::response(['id' => 'sub_sched_fixture', 'livemode' => false, 'customer' => 'cus_schedule_fixture',
                'subscription' => 'sub_schedule_fixture', 'status' => 'active', 'end_behavior' => 'release',
                'phases' => [
                    ['start_date' => $start, 'end_date' => $renewal, 'items' => [['price' => $oldPrice, 'quantity' => 2]]],
                    ['start_date' => $renewal, 'proration_behavior' => 'none', 'items' => [['price' => 'price_historical', 'quantity' => $newQuantity]]],
                ]]);
        }
        if ($path === '/v1/invoices/in_next_renewal') {
            return Http::response(['id' => 'in_next_renewal', 'livemode' => false, 'customer' => 'cus_schedule_fixture',
                'subscription' => 'sub_schedule_fixture', 'billing_reason' => $annual ? 'subscription_update' : 'subscription_cycle', 'currency' => 'cad',
                'status' => $settled ? 'paid' : 'open', 'amount_paid' => $settled ? 1250 : 0,
                'status_transitions' => ['paid_at' => $settled ? $renewal + 60 : null],
                'lines' => ['has_more' => false, 'data' => [['currency' => 'cad', 'quantity' => $newQuantity, 'price' => ['id' => 'price_historical'],
                    'period' => ['start' => $renewal, 'end' => $renewal + 2592000]]]]]);
        }
        return Http::response(['id' => 'sub_schedule_fixture', 'livemode' => false, 'status' => 'active', 'customer' => 'cus_schedule_fixture', 'latest_invoice' => 'in_next_renewal',
            'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $id], 'items' => ['has_more' => false, 'data' => [['id' => 'si_site',
                'quantity' => $newQuantity, 'current_period_end' => $renewal + 2592000, 'price' => ['id' => 'price_historical', 'currency' => 'cad',
                    'recurring' => ['interval' => 'month']]]]]]);
    });
    $billing = app(CommercialStripeBilling::class);
    expect($billing->advanceBillingChange($change))->toBe('succeeded');
    expect($billing->advanceBillingChange($change))->toBe('succeeded');
    expect($writes)->toBe(2);
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'quantity' => 2]);
    $this->travelTo(\Illuminate\Support\Carbon::createFromTimestampUTC($renewal + 60));
    expect($billing->advanceBillingChange($change))->toBe('succeeded');
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'quantity' => 2]);
    if ($failFirst) {
        DB::transaction(fn () => $billing->recordFailedRenewal([
            'id' => 'in_next_renewal', 'livemode' => false, 'customer' => 'cus_schedule_fixture',
            'subscription' => 'sub_schedule_fixture', 'billing_reason' => 'subscription_cycle', 'currency' => 'cad',
            'status' => 'open', 'amount_remaining' => 1250,
            'lines' => ['has_more' => false, 'data' => [['currency' => 'cad', 'quantity' => $newQuantity,
                'price' => ['id' => 'price_historical'], 'period' => ['start' => $renewal, 'end' => $renewal + 2592000]]]],
        ], $id, $renewal + 60));
        $this->assertDatabaseHas('commercial_billing_agreements', [
            'id' => $id, 'quantity' => 1, 'paid_through' => $renewal, 'renewal_failure_invoice_id' => 'in_next_renewal',
        ]);
        $this->assertDatabaseHas('iq_commercial_allocations', ['agreement_id' => $id, 'installation_id' => $site, 'deactivated_at' => $renewal]);
        $this->assertDatabaseHas('iq_commercial_allocations', ['agreement_id' => $id, 'installation_id' => $retained, 'deactivated_at' => null]);
    }
    $settled = true;
    expect($billing->advanceBillingChange($change))->toBe('succeeded');
    $this->assertDatabaseHas('commercial_billing_agreements', [
        'id' => $id, 'quantity' => $newQuantity, 'interval' => 'month', 'paid_through' => $renewal + 2592000, 'last_paid_invoice_id' => 'in_next_renewal',
    ]);
    $this->assertDatabaseHas('iq_commercial_allocations', ['agreement_id' => $id, 'installation_id' => $retained, 'deactivated_at' => null]);
    $this->assertDatabaseHas('iq_commercial_allocations', ['agreement_id' => $id, 'installation_id' => $site,
        'deactivated_at' => $annual ? null : $renewal]);
    expect(DB::table('iq_commercial_allocations')->where('agreement_id', $id)->whereNull('deactivated_at')->count())->toBe($newQuantity);
})->with([
    'seat reduction' => [false],
    'annual-to-monthly' => [true],
    'seat reduction with verified payment recovery' => [false, true],
]);
