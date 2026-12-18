<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('returns only tenant-owned provider invoices with a scoped cursor and a verified hosted link', function (): void {
    $this->freezeTime();
    config(['services.stripe.secret' => 'sk_test_fixture', 'services.stripe.commercial_test_prices' => '{}']);
    $now = now()->timestamp;
    $user = User::factory()->create();
    $peer = User::factory()->create(['tenant_id' => $user->tenant_id]);
    $role = Role::firstOrCreate(['name' => 'admin']);
    $user->roles()->attach($role);
    $peer->roles()->attach($role);
    $site = (string) Str::uuid();
    $uuid = (string) Str::uuid();
    $agreement = (string) Str::uuid();
    $token = bin2hex(random_bytes(32));
    $siteUrl = 'https://documents.test.invalid/';
    DB::table('iq_installations')->insert([
        'id' => $site, 'tenant_id' => $user->tenant_id, 'installation_uuid' => $uuid, 'site_url' => $siteUrl,
        'site_digest' => hash('sha256', $site), 'environment' => 'production', 'public_key' => str_repeat('x', 44),
        'access_digest' => hash('sha256', 'document-current'), 'access_expires_at' => $now + 900,
        'refresh_digest' => hash('sha256', 'document-refresh'), 'refresh_expires_at' => $now + 900,
    ]);
    DB::table('iq_human_sessions')->insert([
        'challenge_id' => (string) Str::uuid(), 'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'installation_uuid' => $uuid,
        'site_url' => $siteUrl, 'token_digest' => hash('sha256', $token), 'expires_at' => $now + 900,
        'sensitive_action' => 'listBillingDocuments', 'sensitive_target' => (string) $user->tenant_id,
        'sensitive_expires_at' => $now + 600,
    ]);
    DB::table('commercial_billing_agreements')->insert([
        'id' => $agreement, 'tenant_id' => $user->tenant_id, 'product_id' => 'foomake-referrals-pro',
        'price_id' => 'price_fixture', 'currency' => 'cad', 'interval' => 'month', 'quantity' => 1,
        'stripe_subscription_id' => 'sub_current', 'stripe_customer_id' => 'cus_current',
    ]);
    DB::table('commercial_cutoff_subscriptions')->insert([
        'subscription_id' => 'sub_archived', 'agreement_id' => $agreement, 'customer_id' => 'cus_archived', 'price_id' => 'price_fixture',
        'currency' => 'cad', 'quantity' => 1, 'paid_through' => $now - 604800, 'canceled_at' => $now - 600,
    ]);
    $make = static fn ($invoice, $subscription, $customer, $time, $url) => [
        'id' => $invoice, 'subscription' => $subscription, 'customer' => $customer, 'created' => $time,
        'currency' => 'cad', 'total' => 1250, 'status' => 'paid', 'livemode' => false, 'hosted_invoice_url' => $url,
    ];
    Http::preventStrayRequests();
    Http::fake(function ($request) use ($make, $now) {
        expect($request->method())->toBe('GET');
        if ($request['subscription'] === 'sub_current') {
            return Http::response(['has_more' => false, 'data' => [
                $make('in_new', 'sub_current', 'cus_current', $now, 'https://invoice.stripe.com/i/test-new'),
            ]]);
        }
        expect($request['subscription'])->toBe('sub_archived');

        return Http::response(['has_more' => false, 'data' => [
            $make('in_old', 'sub_archived', 'cus_archived', $now - 1200, 'https://untrusted.test/i/test-old'),
        ]]);
    });
    $route = '/api/commercial/v1/billing/documents?limit=1';
    $this->getJson($route)->assertForbidden();
    $page = $this->withToken($token)->getJson($route)->assertOk()->assertJsonCount(1, 'items')
        ->assertJsonPath('items.0.hosted_url', 'https://invoice.stripe.com/i/test-new')
        ->assertJsonPath('items.0.subscription_ids.0', $agreement)->json();
    $next = $route . '&cursor=' . rawurlencode($page['next_cursor']);
    $this->getJson($next)->assertOk()->assertJsonMissingPath('items.0.hosted_url')->assertJsonMissingPath('next_cursor');
    $this->flushHeaders()->actingAs($peer)->getJson($next)->assertUnprocessable();
});
