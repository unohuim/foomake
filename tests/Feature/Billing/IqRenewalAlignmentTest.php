<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use App\Support\Billing\CommercialStripeBilling;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('enforces grace on a failed aligned renewal and reconciles the original approved charge', function (bool $cancel): void {
    $this->freezeTime();
    config(['services.stripe.secret' => 'sk_test_fixture', 'services.stripe.commercial_test_prices' => '{}']);
    $user = User::factory()->create();
    $user->roles()->attach(Role::firstOrCreate(['name' => 'admin']));
    $id = (string) Str::uuid();
    $site = (string) Str::uuid();
    $uuid = (string) Str::uuid();
    $now = now()->timestamp;
    $end = $now + 604800;
    $target = $now + 86400;
    $start = $now - 86400 * 23;
    $alignedEnd = \Carbon\CarbonImmutable::createFromTimestampUTC($target)->addMonthNoOverflow()->timestamp;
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
    $other = (string) Str::uuid();
    $foreign = User::factory()->create();
    $peer = [
        'id' => $other, 'tenant_id' => $user->tenant_id, 'product_id' => 'sandbox-second-product', 'quantity' => 1,
        'price_id' => 'price_peer', 'currency' => 'cad', 'interval' => 'month', 'stripe_subscription_id' => 'sub_peer',
        'stripe_customer_id' => 'cus_peer', 'last_paid_invoice_id' => 'in_peer', 'paid_through' => $target,
    ];
    DB::table('commercial_billing_agreements')->insert($peer);
    $foreignId = (string) Str::uuid();
    DB::table('commercial_billing_agreements')->insert(array_replace($peer, [
        'id' => $foreignId, 'tenant_id' => $foreign->tenant_id, 'stripe_subscription_id' => 'sub_foreign',
        'stripe_customer_id' => 'cus_foreign', 'last_paid_invoice_id' => 'in_foreign',
    ]));
    $scheduled = $arrived = $paid = $canceled = false;
    $attempt = 'requires_payment_method';
    $observation = ['livemode' => false, 'currency' => 'cad', 'customer' => 'cus_fixture_change'];
    $lines = [
        ['amount' => -282, 'currency' => 'cad', 'period' => ['start' => $target, 'end' => $end],
            'price' => ['id' => 'price_historical'], 'quantity' => 1],
        ['amount' => 1250, 'currency' => 'cad', 'period' => ['start' => $target, 'end' => $alignedEnd],
            'price' => ['id' => 'price_historical'], 'quantity' => 1],
    ];
    Http::preventStrayRequests();
    $invoice = fn () => $observation + ['id' => 'in_aligned', 'subscription' => 'sub_fixture_change',
        'status' => $paid ? 'paid' : 'open', 'billing_reason' => 'subscription_update',
        'amount_paid' => $paid ? 968 : 0, 'amount_remaining' => $paid ? 0 : 968,
        'amount_due' => 968, 'total' => 968, 'lines' => ['has_more' => false, 'data' => $lines],
    ];
    Http::fake(function ($request) use ($id, $other, $start, $target, $end, $alignedEnd, $lines, $observation, &$scheduled, &$arrived, &$paid, &$canceled, &$attempt) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $schedule = $observation + ['id' => 'sub_sched_fixture', 'subscription' => 'sub_fixture_change', 'status' => 'active',
            'current_phase' => ['start_date' => $start, 'end_date' => $end]];
        if ($path === '/v1/subscription_schedules') {
            return Http::response($schedule);
        }
        if ($path === '/v1/subscription_schedules/sub_sched_fixture') {
            if ($request->method() === 'GET') {
                return Http::response($schedule);
            }
            expect($request['phases'][1]['billing_cycle_anchor'])->toBe('phase_start');
            $scheduled = true;
            $schedule['end_behavior'] = 'release';
            $schedule['phases'] = $request['phases'];

            return Http::response($schedule);
        }
        if ($path === '/v1/subscription_schedules/sub_sched_fixture/cancel') {
            expect($request['invoice_now'])->toBe('false')->and($request['prorate'])->toBe('false');
            $canceled = true;

            return Http::response(array_replace($schedule, ['status' => 'canceled', 'subscription' => null]));
        }
        if ($path === '/v1/subscriptions') {
            return Http::response(['has_more' => false, 'data' => [$observation + [
                'id' => 'sub_fixture_change', 'latest_invoice' => 'in_aligned',
                'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $id],
            ]]]);
        }
        if ($path === '/v1/invoices') {
            return Http::response(['has_more' => false, 'data' => [['id' => 'in_aligned']]]);
        }
        if ($path === '/v1/subscriptions/sub_peer') {
            return Http::response(['id' => 'sub_peer', 'livemode' => false, 'customer' => 'cus_peer', 'status' => 'active',
                'latest_invoice' => 'in_peer', 'collection_method' => 'charge_automatically',
                'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $other],
                'items' => ['has_more' => false, 'data' => [['id' => 'si_peer', 'quantity' => 1, 'current_period_start' => $start,
                    'current_period_end' => $target, 'price' => ['id' => 'price_peer', 'currency' => 'cad', 'recurring' => ['interval' => 'month']]]]],
            ]);
        }
        if ($path === '/v1/subscriptions/sub_fixture_change') {
            return Http::response($observation + ['id' => 'sub_fixture_change',
                'status' => $canceled ? 'canceled' : ($arrived && ! $paid ? 'past_due' : 'active'),
                'ended_at' => $canceled ? now()->timestamp : null,
                'collection_method' => 'charge_automatically', 'billing_cycle_anchor' => $arrived ? $target : $start,
                'latest_invoice' => $arrived ? 'in_aligned' : 'in_cycle_paid', 'schedule' => $scheduled ? 'sub_sched_fixture' : null,
                'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $id],
                'items' => ['has_more' => false, 'data' => [[
                    'id' => 'si_original', 'quantity' => 1, 'current_period_start' => $arrived ? $target : $start,
                    'current_period_end' => $arrived ? $alignedEnd : $end,
                    'price' => ['id' => 'price_historical', 'currency' => 'cad', 'recurring' => ['interval' => 'month']],
                ]]],
            ]);
        }
        if ($path === '/v1/invoices/create_preview' && ($request['preview_mode'] ?? '') === 'recurring') {
            return Http::response(array_replace($observation, [
                'customer' => ($request['subscription'] ?? '') === 'sub_peer' ? 'cus_peer' : $observation['customer'],
                'amount_due' => 1250, 'total' => 1250, 'lines' => ['has_more' => false, 'data' => [$lines[1]]],
            ]));
        }
        if ($path === '/v1/invoices/create_preview' || $path === '/v1/invoices/in_aligned') {
            if ($path === '/v1/invoices/create_preview') {
                expect($request['subscription_details']['proration_date'])->toBe($target);
            }

            return Http::response($observation + ['id' => 'in_aligned', 'subscription' => 'sub_fixture_change',
                'status' => $paid ? 'paid' : 'open', 'billing_reason' => 'subscription_update',
                'amount_paid' => $paid ? 968 : 0, 'amount_remaining' => $paid ? 0 : 968, 'amount_due' => 968, 'total' => 968,
                'status_transitions' => ['paid_at' => $paid ? now()->timestamp : null],
                'lines' => ['has_more' => false, 'data' => $lines],
            ]);
        }
        if ($path === '/v1/invoice_payments') {
            return Http::response(['has_more' => false, 'data' => [[
                'invoice' => 'in_aligned', 'livemode' => false, 'payment' => ['type' => 'payment_intent', 'payment_intent' => [
                    'livemode' => false, 'customer' => 'cus_fixture_change', 'status' => $attempt,
                ]],
            ]]]);
        }

        throw new RuntimeException('Unexpected Stripe request.');
    });
    $prefix = '/api/commercial/v1/billing/subscriptions/' . $id;
    $data = ['kind' => 'consolidation', 'consolidation' => ['date_kind' => 'existing_renewal', 'subscription_id' => $foreignId]];
    $this->withToken($token)->postJson($prefix . '/previews', $data, ['Idempotency-Key' => 'alignment-foreign'])->assertForbidden();
    $data['consolidation']['subscription_id'] = $other;
    foreach ([$end, $end + 86400, $now] as $invalidRenewal) {
        DB::table('commercial_billing_agreements')->where('id', $other)->update(['paid_through' => $invalidRenewal]);
        $this->postJson($prefix . '/previews', $data, ['Idempotency-Key' => 'alignment-peer-boundary'])
            ->assertUnprocessable();
        $this->postJson($prefix . '/previews', ['kind' => 'consolidation', 'consolidation' => [
            'date_kind' => 'preferred_date', 'preferred_billing_at' => gmdate(DATE_ATOM, $invalidRenewal),
        ]], ['Idempotency-Key' => 'alignment-preferred-boundary'])->assertUnprocessable();
    }
    Http::assertNothingSent();
    expect(DB::table('iq_billing_changes')->count())->toBe(0);
    DB::table('commercial_billing_agreements')->where('id', $other)->update(['paid_through' => $target]);
    $quote = $this->postJson($prefix . '/previews', $data, ['Idempotency-Key' => 'alignment-preview'])
        ->assertCreated()->assertJsonPath('amount_due', 0)->assertJsonPath('next_total', 968)
        ->assertJsonPath('future_lines.0.future_total', 1250)->assertJsonPath('future_lines.0.charge', 968)
        ->assertJsonPath('future_lines.0.credit', 282)->assertJsonPath('future_lines.1.charge', 0)->json();
    $authorization = bin2hex(random_bytes(32));
    $approver = bin2hex(random_bytes(32));
    $addHuman($approver, 'confirmBillingChange', $quote['id'], $authorization);
    $this->postJson($prefix . '/changes', ['quote_id' => $quote['id'], 'confirmed' => true], [
        'Idempotency-Key' => 'alignment-confirm', 'X-Commercial-Authorization' => $authorization,
    ])->assertForbidden();
    $this->withToken($approver)->postJson($prefix . '/changes', ['quote_id' => $quote['id'], 'confirmed' => true], [
        'Idempotency-Key' => 'alignment-confirm', 'X-Commercial-Authorization' => $authorization,
    ])->assertAccepted()->assertJsonPath('state', 'succeeded');
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'paid_through' => $end, 'quantity' => 1]);
    $this->travel(2)->days();
    $arrived = true;
    $billing = app(CommercialStripeBilling::class);
    expect($billing->advanceBillingChange($quote['id']))->toBe('action_required');
    DB::transaction(fn () => $billing->recordFailedRenewal(array_replace($invoice(), ['id' => 'in_unrelated']), $id, $target));
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'renewal_failure_invoice_id' => null]);
    DB::transaction(fn () => $billing->recordFailedRenewal($invoice(), $id, $target));
    DB::transaction(fn () => $billing->recordFailedRenewal($invoice(), $id, now()->timestamp));
    $this->assertDatabaseHas('commercial_billing_agreements', [
        'id' => $id, 'renewal_failure_invoice_id' => 'in_aligned', 'renewal_failure_first_at' => $target,
        'renewal_failure_period_end' => $alignedEnd, 'paid_through' => $end,
    ]);
    $this->artisan('billing:reconcile-commercial-changes')->assertSuccessful();
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'paid_through' => $end, 'quantity' => 1]);
    if ($cancel) {
        $this->travel(6)->days();
        $attempt = 'processing';
        expect($billing->reconcileGraceCutoff($id))->toBe('pending');
        expect($canceled)->toBeFalse();
        $attempt = 'requires_payment_method';
        expect($billing->reconcileGraceCutoff($id))->toBe('canceled');
        $this->assertDatabaseHas('iq_billing_changes', ['id' => $quote['id'], 'state' => 'failed']);
        expect($billing->reconcileGraceCutoff($id))->toBe('ineligible');
        $late = array_replace($invoice(), ['status' => 'paid', 'amount_paid' => 968, 'amount_remaining' => 0,
            'status_transitions' => ['paid_at' => now()->timestamp + 1]]);
        DB::transaction(fn () => $billing->applyPaidInvoice($late, $id));
        DB::transaction(fn () => $billing->applyPaidInvoice($late, $id));
        $this->assertDatabaseHas('commercial_cutoff_payment_exceptions', ['invoice_id' => 'in_aligned', 'agreement_id' => $id, 'amount_paid' => 968]);
        $this->assertDatabaseCount('commercial_cutoff_payment_exceptions', 1);
        $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'paid_through' => $end]);

        return;
    }
    $paid = true;
    $this->artisan('billing:reconcile-commercial-changes')->assertSuccessful();
    $this->assertDatabaseHas('commercial_billing_agreements', [
        'id' => $id, 'paid_through' => $alignedEnd, 'last_paid_invoice_id' => 'in_aligned', 'stripe_subscription_id' => 'sub_fixture_change',
        'quantity' => 1, 'renewal_failure_invoice_id' => null,
    ]);
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $other, 'paid_through' => $target, 'stripe_subscription_id' => 'sub_peer']);
})->with(['same-invoice recovery' => false, 'cutoff with an in-flight attempt' => true]);
