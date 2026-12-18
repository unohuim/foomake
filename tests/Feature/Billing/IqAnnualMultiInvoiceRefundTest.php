<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use App\Support\Billing\CommercialStripeBilling;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('reconciles a settled annual seat upgrade and preserves access until the approved refunds settle', function (bool $depleted, bool $midMonth = false, bool $taxed = false, bool $inclusive = false, bool $rateChanged = false, bool $mixedAdjustment = false, bool $wrongBasis = false, bool $mixedPrevious = false): void {
    $this->travelTo(Carbon::parse($midMonth ? '2026-02-15 12:00:00' : '2026-02-28 12:00:00', 'UTC'));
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
        'quantity' => 2, 'price_id' => 'price_annual', 'currency' => 'cad', 'interval' => 'year',
        'stripe_subscription_id' => 'sub_annual', 'stripe_customer_id' => 'cus_annual', 'last_paid_invoice_id' => 'in_upgrade',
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
    $notes = [];
    $stages = ['in_original' => 'succeeded', 'in_upgrade' => 'pending'];
    $originalRefund = $midMonth ? 77000 : 70000;
    $upgradeRefund = $midMonth ? 73882 : ($depleted ? 60000 : 70000);
    $taxByInvoice = ['in_original' => $taxed ? 9100 : 0, 'in_upgrade' => $taxed ? ($mixedAdjustment ? ($mixedPrevious ? -1800 : -2100) : ($rateChanged ? 3500 : 9100)) : 0];
    $originalRefund += $taxByInvoice['in_original'];
    $upgradeRefund += $taxByInvoice['in_upgrade'] - ($mixedPrevious ? 10000 : 0);
    $provider = ['livemode' => false, 'customer' => 'cus_annual', 'currency' => 'cad'];
    $row = $provider + ['subscription' => 'sub_annual', 'status' => 'paid', 'amount_remaining' => 0,
        'total_taxes' => [], 'pre_payment_credit_notes_amount' => 0, 'post_payment_credit_notes_amount' => 0];
    $full = ['id' => 'il_original', 'amount' => 120000, 'quantity' => 1, 'currency' => 'cad',
        'period' => ['start' => $start, 'end' => $end], 'price' => ['id' => 'price_annual']];
    $proration = ['proration' => true, 'subscription' => 'sub_annual', 'subscription_item' => 'si_original'];
    $negative = array_replace($full, [
        'id' => 'il_credit', 'amount' => -110000, 'period' => ['start' => $now, 'end' => $end],
        'parent' => ['subscription_item_details' => $proration + [
            'proration_details' => ['credited_items' => ['invoice' => 'in_original', 'invoice_line_items' => ['il_original']]],
        ]],
    ]);
    $positive = array_replace($negative, [
        'id' => 'il_upgrade', 'amount' => 220000, 'quantity' => 2, 'parent' => ['subscription_item_details' => $proration],
    ]);
    $invoices = [
        'in_original' => $row + ['id' => 'in_original', 'created' => $start, 'amount_paid' => 120000, 'total' => 120000,
            'lines' => ['has_more' => false, 'data' => [$full]]],
        'in_upgrade' => $row + ['id' => 'in_upgrade', 'created' => $now, 'billing_reason' => 'subscription_update',
            'amount_paid' => 110000, 'total' => 110000, 'lines' => ['has_more' => false, 'data' => [$negative, $positive]]],
    ];
    if ($taxed) {
        $behavior = $inclusive ? 'inclusive' : 'exclusive';
        foreach ($invoices as $sourceId => &$source) {
            $rate = $rateChanged && $sourceId === 'in_upgrade' ? 5 : 13;
            $rateId = 'txr_fixture_' . $rate;
            $source['total_excluding_tax'] = $source['total'];
            $sourceTax = 0;
            foreach ($source['lines']['data'] as &$line) {
                $taxAmount = intdiv($line['amount'] * $rate, 100);
                $sourceTax += $taxAmount;
                $line['taxes'] = [['amount' => $taxAmount, 'taxable_amount' => $line['amount'], 'tax_behavior' => $behavior,
                    'tax_rate_details' => ['tax_rate' => $rateId]]];
                if ($inclusive) {
                    $line['amount'] += $taxAmount;
                }
            }
            unset($line);
            $source['total_taxes'] = [['amount' => $sourceTax, 'tax_behavior' => $behavior,
                'tax_rate_details' => ['tax_rate' => $rateId]]];
            $source['total'] += $sourceTax;
            $source['amount_paid'] = $source['total'];
        }
        unset($source);
    }
    if ($mixedAdjustment) {
        $negative['taxes'] = [['amount' => -14300, 'taxable_amount' => -110000, 'tax_behavior' => 'exclusive',
            'tax_rate_details' => ['tax_rate' => 'txr_old']]];
        $positive['taxes'] = [['amount' => 11000, 'taxable_amount' => 220000, 'tax_behavior' => 'exclusive',
            'tax_rate_details' => ['tax_rate' => 'txr_new']]];
        $invoices['in_upgrade']['total_taxes'] = [$negative['taxes'][0], $positive['taxes'][0]];
        $invoices['in_upgrade']['lines']['data'] = [$negative, $positive];
        $invoices['in_upgrade']['total'] = $invoices['in_upgrade']['amount_paid'] = 106700;
    }
    $canceled = false;
    Http::preventStrayRequests();
    Http::fake(function ($request) use ($provider, $invoices, $start, $end, $now, $id, $depleted, $originalRefund, $upgradeRefund, $taxByInvoice, $inclusive, $mixedAdjustment, $wrongBasis, $mixedPrevious, &$notes, &$stages, &$canceled) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/v1/subscriptions/sub_annual') {
            $canceled = $canceled || $request->method() === 'DELETE';

            return Http::response($provider + [
                'id' => 'sub_annual', 'status' => $canceled ? 'canceled' : 'active', 'ended_at' => $canceled ? $now : null,
                'metadata' => [CommercialStripeBilling::AGREEMENT_METADATA => $id], 'latest_invoice' => 'in_upgrade',
                'items' => ['has_more' => false, 'data' => [[
                    'id' => 'si_original', 'quantity' => 2, 'current_period_start' => $start, 'current_period_end' => $end,
                    'price' => ['id' => 'price_annual', 'currency' => 'cad', 'recurring' => ['interval' => 'year']],
                ]]],
            ]);
        }
        $empty = ['has_more' => false, 'data' => []];
        $invoiceId = $request['invoice'] ?? null;
        if ($path === '/v1/invoice_payments') {
            return Http::response(['has_more' => false, 'data' => [$provider + [
                'invoice' => $invoiceId, 'status' => 'paid', 'amount_paid' => $invoices[$invoiceId]['amount_paid'],
                'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_' . $invoiceId],
            ]]]);
        }
        if (str_starts_with($path, '/v1/payment_intents/pi_')) {
            $invoiceId = substr($path, strlen('/v1/payment_intents/pi_'));
            $paid = $invoices[$invoiceId]['amount_paid'];

            return Http::response($provider + [
                'id' => 'pi_' . $invoiceId, 'status' => 'succeeded', 'amount_received' => $paid,
                'latest_charge' => ['id' => 'ch_' . $invoiceId, 'livemode' => false, 'payment_intent' => 'pi_' . $invoiceId,
                    'captured' => true, 'disputed' => false, 'amount_captured' => $paid,
                    'amount_refunded' => $mixedPrevious && $invoiceId === 'in_upgrade' ? 9700 : ($depleted && $invoiceId === 'in_original' ? 80000 : 0)],
            ]);
        }
        if (in_array($path, ['/v1/credit_notes', '/v1/credit_notes/preview'], true)) {
            if ($path === '/v1/credit_notes' && $request->method() === 'GET') {
                $priorNotes = [];
                if ($mixedPrevious && $invoiceId === 'in_upgrade') {
                    $taxDebit = ['amount' => 1000, 'taxable_amount' => 20000, 'tax_behavior' => 'exclusive',
                        'tax_rate_details' => ['tax_rate' => 'txr_new']];
                    $taxCredit = ['amount' => -1300, 'taxable_amount' => -10000, 'tax_behavior' => 'exclusive',
                        'tax_rate_details' => ['tax_rate' => 'txr_old']];
                    $priorNotes[] = $provider + ['id' => 'cn_previous', 'invoice' => $invoiceId, 'status' => 'issued',
                        'total' => 9700, 'post_payment_amount' => 9700, 'total_excluding_tax' => 10000,
                        'total_taxes' => [$taxDebit, $taxCredit], 'refunds' => [['refund' => 're_previous']],
                        'lines' => ['has_more' => false, 'data' => [
                            ['type' => 'invoice_line_item', 'invoice_line_item' => 'il_upgrade', 'amount' => 20000, 'taxes' => [$taxDebit]],
                            ['type' => 'invoice_line_item', 'invoice_line_item' => 'il_credit', 'amount' => -10000, 'taxes' => [$taxCredit]],
                        ]]];
                }
                return Http::response(['has_more' => false, 'data' => isset($notes[$invoiceId]) ? [...$priorNotes, $notes[$invoiceId]] : $priorNotes]);
            }
            $tax = $taxByInvoice[$invoiceId];
            if ($mixedAdjustment && $invoiceId === 'in_upgrade') {
                expect(array_column($request['lines'], 'amount', 'invoice_line_item'))
                    ->toBe($mixedPrevious ? ['il_upgrade' => 120000, 'il_credit' => -60000] : ['il_upgrade' => 140000, 'il_credit' => -70000]);
                $amount = $request['refund_amount'] ?? ($mixedPrevious ? 58200 : 67900);
                $breakout = [
                    ['type' => 'invoice_line_item', 'invoice_line_item' => 'il_upgrade', 'amount' => 140000,
                        'taxes' => [['amount' => 7000, 'taxable_amount' => 140000, 'tax_behavior' => 'exclusive',
                            'tax_rate_details' => ['tax_rate' => 'txr_new']]]],
                    ['type' => 'invoice_line_item', 'invoice_line_item' => 'il_credit', 'amount' => -70000,
                        'taxes' => [['amount' => -9100, 'taxable_amount' => -70000, 'tax_behavior' => 'exclusive',
                            'tax_rate_details' => ['tax_rate' => 'txr_old']]]],
                ];
                if ($mixedPrevious) {
                    $breakout[0]['amount'] = $breakout[0]['taxes'][0]['taxable_amount'] = 120000;
                    $breakout[1]['amount'] = $breakout[1]['taxes'][0]['taxable_amount'] = -60000;
                    $breakout[0]['taxes'][0]['amount'] = 6000;
                    $breakout[1]['taxes'][0]['amount'] = -7800;
                }
                if ($wrongBasis) {
                    $breakout[1]['taxes'][0]['taxable_amount'] += 1;
                }
                $detail = ['lines' => ['has_more' => false, 'data' => $breakout],
                    'total_taxes' => [$breakout[0]['taxes'][0], $breakout[1]['taxes'][0]]];
            } else {
                $amount = $request['refund_amount'] ?? ($request['lines'][0]['amount'] + ($inclusive ? 0 : $tax));
                if ($tax) {
                    expect($request['lines'][0]['invoice_line_item'])->toBe($invoiceId === 'in_original' ? 'il_original' : 'il_upgrade');
                }
                $detail = ['total_taxes' => $tax ? [['amount' => $tax]] : []];
            }
            if ($request->method() === 'POST') {
                expect($amount)->toBe($invoiceId === 'in_original' ? $originalRefund : $upgradeRefund);
            }
            $note = $provider + ['invoice' => $invoiceId, 'total' => $amount, 'post_payment_amount' => $amount,
                'total_excluding_tax' => $amount - $tax] + $detail;
            if ($request->method() === 'POST') {
                expect($notes)->not->toHaveKey($invoiceId);
                $notes[$invoiceId] = $note += ['id' => 'cn_' . $invoiceId, 'status' => 'issued', 'metadata' => $request['metadata'],
                    'refunds' => [['refund' => 're_' . $invoiceId]]];
            }

            return Http::response($note);
        }
        if (str_starts_with($path, '/v1/refunds/re_')) {
            $invoiceId = substr($path, strlen('/v1/refunds/re_'));

            return Http::response($provider + ['id' => 're_' . $invoiceId, 'payment_intent' => 'pi_' . $invoiceId,
                'amount' => $invoiceId === 'in_original' ? $originalRefund : $upgradeRefund, 'status' => $stages[$invoiceId]]);
        }

        if ($path === '/v1/refunds' && $mixedPrevious && $request['charge'] === 'ch_in_upgrade') {
            return Http::response(['has_more' => false, 'data' => [$provider + ['id' => 're_previous',
                'status' => 'succeeded', 'charge' => 'ch_in_upgrade', 'payment_intent' => 'pi_in_upgrade', 'amount' => 9700]]]);
        }

        if (str_starts_with($path, '/v1/invoices/in_')) {
            return Http::response($invoices[basename($path)]);
        }

        return match ($path) {
            '/v1/invoices' => Http::response($request['status'] === 'paid' ? ['has_more' => false, 'data' => array_reverse(array_values($invoices))] : $empty),
            '/v1/refunds' => Http::response($depleted && $request['charge'] === 'ch_in_original' ? [
                'has_more' => false, 'data' => [$provider + ['id' => 're_prior', 'status' => 'succeeded',
                    'payment_intent' => 'pi_in_original', 'charge' => 'ch_in_original', 'amount' => 80000]],
            ] : $empty),
            '/v1/subscriptions' => Http::response(['has_more' => false, 'data' => [$provider + ['id' => 'sub_annual']]]),
            default => throw new RuntimeException('Unexpected Stripe path'),
        };
    });
    $base = '/api/commercial/v1/billing/subscriptions/' . $id;
    $quote = $this->withToken($authorize('listSubscriptions', (string) $user->tenant_id))
        ->postJson($base . '/previews', ['kind' => 'refund_early'], ['Idempotency-Key' => 'multi-annual-preview']);
    if ($wrongBasis) {
        $quote->assertStatus(503);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');

        return;
    }
    $quote = $quote->assertCreated()->assertJsonPath('refund.unused_full_months', $midMonth ? 11 : 10)
        ->assertJsonPath('refund.unused_net_paid', $midMonth ? 215545 : 200000)
        ->assertJsonPath('refund.refundable_tax_adjustment', array_sum($taxByInvoice))
        ->assertJsonPath('refund.refund_total', $depleted ? $upgradeRefund : $originalRefund + $upgradeRefund)->json();
    $head = ['Idempotency-Key' => 'multi-annual-confirm', 'X-Commercial-Authorization' => $proof];
    $confirm = ['quote_id' => $quote['id'], 'confirmed' => true];
    $this->withToken($authorize('confirmBillingChange', $quote['id']))
        ->postJson($base . '/changes', $confirm, $head)->assertAccepted()->assertJsonPath('state', 'processing');
    expect(array_keys($notes))->toBe($depleted ? ['in_upgrade'] : ['in_original', 'in_upgrade']);
    expect($canceled)->toBeFalse();
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'paid_through' => $end]);
    $stages['in_upgrade'] = 'succeeded';
    $this->getJson('/api/commercial/v1/billing/operations/' . $quote['id'])->assertOk()->assertJsonPath('state', 'processing');
    $this->postJson($base . '/changes', $confirm, $head)->assertAccepted()->assertJsonPath('state', 'succeeded');
    expect(Http::recorded(fn ($request) => $request->method() === 'POST'))->toHaveCount($depleted ? 1 : 2);
    $this->assertDatabaseHas('commercial_billing_agreements', ['id' => $id, 'paid_through' => $now]);
    $this->assertDatabaseHas('iq_commercial_allocations', ['agreement_id' => $id, 'installation_id' => $device]);
})->with([
    'two original captures' => false,
    'unused credit exhausted on base invoice' => true,
    'upgrade during a consumed anniversary month' => [false, true],
    'taxed upgrade with linked debit and credit' => [false, false, true],
    'inclusive taxed upgrade with linked debit and credit' => [false, false, true, true],
    'different original and upgrade tax rates reconcile on their own paid invoices' => [false, false, true, true, true],
    'signed line credits with mixed rates and taxable amounts' => [false, false, true, false, false, true],
    'equal aggregate tax with a changed taxable basis' => [false, false, true, false, false, true, true],
    'already settled mixed-tax credit reduces both signed lines' => [false, false, true, false, false, true, false, true],
]);
