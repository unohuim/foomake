<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use App\Support\Billing\CommercialStripeBilling;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('quotes the exact annual anniversary refund and ends access only after Stripe settles it', function (bool $taxed, bool $lostResponse, bool $priorPending = false, bool $taxedPrior = false, bool $wrongPriorLine = false): void {
    $this->travelTo(Carbon::parse('2026-02-28 12:00:00', 'UTC'));
    config(['services.stripe.secret' => 'sk_test_fixture', 'services.stripe.commercial_test_prices' => '{}']);
    $now = now()->timestamp;
    $start = Carbon::parse('2026-01-31 12:00:00', 'UTC')->timestamp;
    $end = Carbon::parse('2027-01-31 12:00:00', 'UTC')->timestamp;
    $id = (string) Str::uuid();
    $device = (string) Str::uuid();
    $uuid = (string) Str::uuid();
    $url = 'https://annual.example.test/';
    $user = User::factory()->create();
    $user->roles()->attach(Role::firstOrCreate(['name' => 'admin']));
    DB::table('iq_installations')->insert([
        'id' => $device, 'tenant_id' => $user->tenant_id, 'installation_uuid' => $uuid, 'site_url' => $url,
        'site_digest' => hash('sha256', $device), 'environment' => 'production', 'public_key' => str_repeat('x', 44),
        'access_digest' => hash('sha256', 'annual-device'), 'access_expires_at' => $now + 900,
        'refresh_digest' => hash('sha256', 'annual-refresh'), 'refresh_expires_at' => $now + 900,
    ]);
    DB::table('commercial_billing_agreements')->insert([
        'id' => $id, 'tenant_id' => $user->tenant_id, 'product_id' => 'foomake-referrals-pro',
        'quantity' => 1, 'price_id' => 'price_annual', 'currency' => 'cad', 'interval' => 'year',
        'stripe_subscription_id' => 'sub_annual', 'stripe_customer_id' => 'cus_annual', 'last_paid_invoice_id' => 'in_annual',
        'paid_through' => $end,
    ]);
    DB::table('iq_commercial_allocations')->insert(['agreement_id' => $id, 'installation_id' => $device, 'issued_at' => $start]);
    $proof = bin2hex(random_bytes(32));
    $authorize = static function (string $action, string $target) use ($user, $uuid, $url, $proof, $now): string {
        $token = bin2hex(random_bytes(32));
        DB::table('iq_human_sessions')->insert([
            'challenge_id' => (string) Str::uuid(), 'tenant_id' => $user->tenant_id, 'user_id' => $user->id,
            'installation_uuid' => $uuid, 'site_url' => $url, 'token_digest' => hash('sha256', $token), 'expires_at' => $now + 900,
            'sensitive_action' => $action, 'sensitive_target' => $target, 'sensitive_digest' => hash('sha256', $proof),
            'sensitive_expires_at' => $now + 600,
        ]);

        return $token;
    };
    $note = null;
    $refundState = 'pending';
    $canceled = false;
    $net = $taxedPrior ? 60000 : 70000;
    $tax = $taxed ? ($taxedPrior ? 7800 : 9100) : 0;
    $paid = $taxed ? 135600 : 120000;
    $prior = $taxed ? ($taxedPrior ? 11300 : 0) : 1000;
    $refund = $taxed ? $net + $tax : 69000;
    $taxes = $taxed ? [['amount' => $tax]] : [];
    $invoice = [
        'id' => 'in_annual', 'customer' => 'cus_annual', 'subscription' => 'sub_annual', 'livemode' => false,
        'status' => 'paid', 'currency' => 'cad', 'total' => $paid, 'total_excluding_tax' => 120000, 'amount_paid' => $paid, 'amount_remaining' => 0,
        'total_taxes' => $taxed ? [['amount' => 15600]] : [], 'pre_payment_credit_notes_amount' => 0,
        'post_payment_credit_notes_amount' => $taxedPrior ? $prior : 0,
        'lines' => ['has_more' => false, 'data' => [[
            'id' => 'il_annual', 'amount' => 120000, 'currency' => 'cad', 'quantity' => 1,
            'period' => ['start' => $start, 'end' => $end], 'price' => ['id' => 'price_annual'],
        ]]],
    ];
    $priorNotes = $taxedPrior ? [[
        'id' => 'cn_previous', 'invoice' => 'in_annual', 'livemode' => false, 'currency' => 'cad',
        'customer' => 'cus_annual', 'status' => 'issued', 'total' => $prior, 'total_excluding_tax' => 10000,
        'total_taxes' => [['amount' => 1300]], 'pre_payment_amount' => 0, 'post_payment_amount' => $prior,
        'lines' => ['has_more' => false, 'data' => [[
            'invoice_line_item' => $wrongPriorLine ? 'il_other' : 'il_annual', 'type' => 'invoice_line_item', 'amount' => 10000,
        ]]],
        'refunds' => [['refund' => 're_previous', 'amount_refunded' => $prior]],
    ]] : [];
    Http::preventStrayRequests();
    Http::fake(function ($request) use (&$note, &$canceled, &$refundState, $invoice, $start, $end, $now, $id, $paid, $prior, $refund, $taxed, $taxes, $lostResponse, $priorPending, $net, $priorNotes) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/v1/subscriptions/sub_annual') {
            $canceled = $canceled || $request->method() === 'DELETE';

            return Http::response([
                'id' => 'sub_annual', 'livemode' => false, 'customer' => 'cus_annual',
                'status' => $canceled ? 'canceled' : 'active', 'ended_at' => $canceled ? $now : null,
                'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $id], 'latest_invoice' => 'in_annual',
                'items' => ['has_more' => false, 'data' => [[
                    'id' => 'si_original', 'quantity' => 1, 'current_period_start' => $start, 'current_period_end' => $end,
                    'price' => ['id' => 'price_annual', 'currency' => 'cad', 'recurring' => ['interval' => 'year']],
                ]]],
            ]);
        }
        if ($path === '/v1/credit_notes' && $request->method() === 'POST') {
            expect($request['refund_amount'])->toBe($refund);
            if ($taxed) {
                expect($request['lines'][0]['invoice_line_item'])->toBe('il_annual');
            }
            $note = [
                'id' => 'cn_annual', 'livemode' => false, 'invoice' => 'in_annual', 'customer' => 'cus_annual', 'status' => 'issued',
                'currency' => 'cad', 'total' => $refund, 'post_payment_amount' => $refund, 'metadata' => $request['metadata'],
                'total_taxes' => $taxes, 'total_excluding_tax' => $net, 'refunds' => [['refund' => 're_annual']],
            ];
            if ($lostResponse) {
                throw new ConnectionException('Sandbox dropped the credit-note response.');
            }

            return Http::response($note);
        }

        return match ($path) {
            '/v1/invoices' => Http::response(['has_more' => false, 'data' => $request['status'] === 'paid' ? [$invoice] : []]),
            '/v1/invoice_payments' => Http::response(['has_more' => false, 'data' => [[
                'invoice' => 'in_annual', 'livemode' => false, 'currency' => 'cad', 'status' => 'paid', 'amount_paid' => $paid,
                'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_annual'],
            ]]]),
            '/v1/payment_intents/pi_annual' => Http::response([
                'id' => 'pi_annual', 'livemode' => false, 'status' => 'succeeded', 'currency' => 'cad',
                'customer' => 'cus_annual', 'amount_received' => $paid,
                'latest_charge' => ['id' => 'ch_annual', 'livemode' => false, 'payment_intent' => 'pi_annual', 'captured' => true, 'disputed' => false,
                    'amount_captured' => $paid, 'amount_refunded' => $prior],
            ]),
            '/v1/credit_notes/preview' => Http::response([
                'livemode' => false, 'invoice' => 'in_annual', 'currency' => 'cad', 'customer' => 'cus_annual',
                'total' => $refund, 'post_payment_amount' => $refund, 'pre_payment_amount' => 0, 'total_taxes' => $taxes, 'total_excluding_tax' => $net,
            ]),
            '/v1/credit_notes' => Http::response(['has_more' => false, 'data' => array_merge($priorNotes, $note ? [$note] : [])]),
            '/v1/refunds' => Http::response(['has_more' => false, 'data' => $prior === 0 ? [] : [[
                'id' => 're_previous', 'payment_intent' => 'pi_annual', 'charge' => 'ch_annual', 'currency' => 'cad',
                'amount' => $prior, 'status' => $priorPending ? 'pending' : 'succeeded',
            ]]]),
            '/v1/refunds/re_annual' => Http::response(['id' => 're_annual', 'payment_intent' => 'pi_annual',
                'currency' => 'cad', 'amount' => $refund, 'status' => $refundState]),
            '/v1/subscriptions' => Http::response(['has_more' => false, 'data' => [['id' => 'sub_annual', 'customer' => 'cus_annual', 'livemode' => false]]]),
            default => throw new RuntimeException('Unrecognized Stripe path'),
        };
    });
    $base = '/api/commercial/v1/billing/subscriptions/' . $id;
    $preview = $this->withToken($authorize('listSubscriptions', (string) $user->tenant_id))
        ->postJson($base . '/previews', ['kind' => 'refund_early'], ['Idempotency-Key' => 'annual-refund-preview']);
    if ($priorPending || $wrongPriorLine) {
        $preview->assertStatus(503);
        $this->assertDatabaseMissing('iq_billing_changes', ['agreement_id' => $id]);

        return;
    }
    $quote = $preview->assertCreated()->assertJsonPath('refund.consumed_months', 2)->assertJsonPath('refund.unused_full_months', 10)
        ->assertJsonPath('refund.prior_refund_adjustment', $prior)->assertJsonPath('refund.refundable_tax_adjustment', $tax)
        ->assertJsonPath('refund.refund_total', $refund)->json();
    $this->withToken($authorize('confirmBillingChange', $quote['id']))
        ->postJson($base . '/changes', ['quote_id' => $quote['id'], 'confirmed' => true], [
            'Idempotency-Key' => 'annual-refund-confirm', 'X-Commercial-Authorization' => $proof,
        ])->assertAccepted()->assertJsonPath('state', 'processing');
    expect($canceled)->toBeFalse();
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'paid_through' => $end]);
    $refundState = 'succeeded';
    if ($lostResponse) {
        $this->assertDatabaseHas('iq_billing_changes', [
            'id' => $quote['id'], 'stripe_credit_note_attempted_at' => $now, 'stripe_credit_note_id' => null,
        ]);
        $this->travel(11)->minutes();
        $this->artisan('billing:reconcile-commercial-changes')->assertSuccessful();
        $this->assertDatabaseHas('iq_billing_changes', ['id' => $quote['id'], 'state' => 'succeeded', 'stripe_credit_note_id' => 'cn_annual']);
    } else {
        $this->getJson('/api/commercial/v1/billing/operations/' . $quote['id'])->assertOk()->assertJsonPath('state', 'processing');
        expect($canceled)->toBeFalse();
        $this->postJson($base . '/changes', ['quote_id' => $quote['id'], 'confirmed' => true], [
            'Idempotency-Key' => 'annual-refund-confirm', 'X-Commercial-Authorization' => $proof,
        ])->assertAccepted()->assertJsonPath('state', 'succeeded');
        $this->getJson('/api/commercial/v1/billing/operations/' . $quote['id'])->assertOk()->assertJsonPath('state', 'succeeded');
        expect(Http::recorded(fn ($request) => $request->method() === 'POST'))->toHaveCount(1);
    }
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'paid_through' => $now, 'renewal_cutoff_canceled_at' => $now]);
    $this->assertDatabaseHas('iq_commercial_allocations', ['agreement_id' => $id, 'installation_id' => $device]);
})->with([
    'prior untaxed refund' => [false, false],
    'settled tax' => [true, false],
    'lost refund response' => [false, true],
    'existing pending refund' => [false, false, true],
    'taxed reimbursement' => [true, false, false, true],
    'unattributed taxed reimbursement' => [true, false, false, true, true],
]);
