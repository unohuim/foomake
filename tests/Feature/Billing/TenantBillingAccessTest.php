<?php

use App\Models\Customer;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Billing\StripeBillingService;
use App\Support\Billing\TenantBillingEntitlement;
use Database\Seeders\TenancyRolesPermissionsSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->withoutVite();

    $this->makeUser = function (array $tenantAttributes = [], array $permissionSlugs = []): User {
        $tenant = Tenant::factory()->create($tenantAttributes);
        $user = User::factory()->for($tenant)->create();

        if ($permissionSlugs !== []) {
            $role = Role::query()->create([
                'name' => 'billing-test-role-' . $user->id,
            ]);

            foreach ($permissionSlugs as $slug) {
                $permission = Permission::query()->firstOrCreate([
                    'slug' => $slug,
                ]);

                $role->permissions()->syncWithoutDetaching([$permission->id]);
            }

            $user->roles()->syncWithoutDetaching([$role->id]);
        }

        return $user;
    };

    $this->makeAdmin = fn (array $tenantAttributes = []): User => ($this->makeUser)(
        $tenantAttributes,
        ['billing-subscription-manage']
    );

    $this->stripeSignature = function (string $payload): string {
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, 'whsec_test');

        return 't=' . $timestamp . ',v1=' . $signature;
    };

    $this->postStripeWebhook = function (string $payload, string $signature) {
        return $this->call('POST', route('billing.stripe.webhook'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $payload);
    };
});

it('leaves newly created tenants without an MRP trial', function (): void {
    $now = Carbon::parse('2026-06-07 10:00:00');
    $this->travelTo($now);

    $tenant = Tenant::factory()->create([
        'trial_ends_at' => null,
    ]);

    expect($tenant->fresh()->trial_ends_at)->toBeNull();
});

it('keeps commercial Stripe subscriptions out of the MRP projection on the shared account', function (): void {
    config(['services.stripe.webhook_secret' => 'whsec_test']);
    $tenant = Tenant::factory()->create(['trial_ends_at' => null]);
    $metadata = ['tenant_id' => (string) $tenant->id, 'foomake_commercial_agreement' => 'fixture-agreement'];
    $events = [
        'customer.subscription.created' => [
            'id' => 'sub_iq',
            'customer' => 'cus_iq',
            'status' => 'active',
        ],
        'checkout.session.completed' => [
            'id' => 'cs_iq',
            'customer' => 'cus_iq',
            'subscription' => 'sub_iq',
            'mode' => 'subscription',
            'status' => 'complete',
            'client_reference_id' => (string) $tenant->id,
        ],
    ];

    foreach ($events as $type => $object) {
        $payload = json_encode([
            'id' => 'evt_iq_' . $object['id'],
            'created' => now()->timestamp,
            'type' => $type,
            'data' => ['object' => $object + ['metadata' => $metadata]],
        ], JSON_THROW_ON_ERROR);
        ($this->postStripeWebhook)($payload, ($this->stripeSignature)($payload))->assertOk();
    }

    expect($tenant->fresh()->billing_provider_subscription_id)->toBeNull()
        ->and(app(TenantBillingEntitlement::class)->hasAccess($tenant->fresh()))->toBeFalse();
});

it('uses the MRP item billing period in a modern Stripe subscription event', function (): void {
    config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.subscription_price_id' => 'price_mrp']);
    $tenant = Tenant::factory()->create(['trial_ends_at' => null]);
    $end = now()->addMonth()->timestamp;
    $payload = json_encode([
        'id' => 'evt_item_period',
        'created' => now()->timestamp,
        'type' => 'customer.subscription.updated',
        'data' => ['object' => [
            'id' => 'sub_item_period',
            'customer' => 'cus_item_period',
            'status' => 'active',
            'metadata' => ['tenant_id' => (string) $tenant->id],
            'items' => ['has_more' => false, 'data' => [
                ['price' => ['id' => 'price_other'], 'current_period_end' => now()->addYear()->timestamp],
                ['price' => ['id' => 'price_mrp'], 'current_period_end' => $end],
            ]],
        ]],
    ], JSON_THROW_ON_ERROR);

    ($this->postStripeWebhook)($payload, ($this->stripeSignature)($payload))->assertOk();

    $tenant->refresh();
    expect($tenant->billing_subscription_ends_at?->timestamp)->toBe($end)
        ->and(app(TenantBillingEntitlement::class)->hasAccess($tenant, Carbon::createFromTimestamp($end + 1)))
        ->toBeFalse();
});

it('leaves the existing paid period intact when a modern active Stripe event has an ambiguous item period', function (): void {
    config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.subscription_price_id' => 'price_mrp']);
    $previousEnd = now()->addWeek()->timestamp;
    $tenant = Tenant::factory()->create([
        'billing_provider' => 'stripe',
        'billing_provider_customer_id' => 'cus_ambiguous_period',
        'billing_provider_subscription_id' => 'sub_ambiguous_period',
        'billing_subscription_status' => 'active',
        'billing_subscription_ends_at' => Carbon::createFromTimestamp($previousEnd),
    ]);
    $payload = json_encode([
        'id' => 'evt_ambiguous_period',
        'created' => now()->timestamp,
        'type' => 'customer.subscription.updated',
        'data' => ['object' => [
            'id' => 'sub_ambiguous_period',
            'customer' => 'cus_ambiguous_period',
            'status' => 'active',
            'items' => ['has_more' => false, 'data' => [
                ['price' => ['id' => 'price_other'], 'current_period_end' => now()->addMonth()->timestamp],
                ['price' => ['id' => 'price_another'], 'current_period_end' => now()->addYear()->timestamp],
            ]],
        ]],
    ], JSON_THROW_ON_ERROR);

    ($this->postStripeWebhook)($payload, ($this->stripeSignature)($payload))->assertInternalServerError();

    expect($tenant->fresh()->billing_subscription_ends_at->timestamp)->toBe($previousEnd);
    $this->assertDatabaseMissing('stripe_webhook_events', ['event_id' => 'evt_ambiguous_period']);
});

it('preserves an authoritative subscription refresh when a historical event arrives later', function (): void {
    $this->travelTo(Carbon::parse('2026-12-16 17:00:00'));
    config(['services.stripe.secret' => 'sk_test_mock', 'services.stripe.webhook_secret' => 'whsec_test']);
    $tenant = Tenant::factory()->create([
        'billing_provider' => 'stripe',
        'billing_provider_customer_id' => 'cus_reconciled',
        'billing_provider_subscription_id' => 'sub_reconciled',
        'stripe_subscription_event_at' => now()->subMinutes(5)->timestamp,
    ]);
    $subscription = [
        'id' => 'sub_reconciled',
        'customer' => 'cus_reconciled',
        'metadata' => ['tenant_id' => (string) $tenant->id],
    ];
    Http::fake(['api.stripe.com/v1/subscriptions/sub_reconciled' => Http::response([
        ...$subscription, 'status' => 'canceled', 'ended_at' => now()->subMinute()->timestamp,
    ])]);
    expect(app(StripeBillingService::class)->syncSubscription('sub_reconciled')?->billing_subscription_status)
        ->toBe('canceled');

    $payload = json_encode([
        'id' => 'evt_historical',
        'created' => now()->subMinutes(2)->timestamp,
        'type' => 'customer.subscription.updated',
        'data' => ['object' => [...$subscription, 'status' => 'active']],
    ], JSON_THROW_ON_ERROR);
    ($this->postStripeWebhook)($payload, ($this->stripeSignature)($payload))->assertOk();

    expect($tenant->fresh()->billing_subscription_status)->toBe('canceled');
});

it('registers a tenant without starting MRP and redirects to IQ', function (): void {
    $now = Carbon::parse('2026-06-07 10:00:00');
    $this->travelTo($now);

    $this->post('/register', [
        'name' => 'Trial Owner',
        'email' => 'trial-owner@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect(route('iq.index', absolute: false));

    $tenant = User::query()->where('email', 'trial-owner@example.com')->firstOrFail()->tenant;

    expect($tenant->trial_ends_at)->toBeNull();
});

it('allows dashboard access while tenant trial is active', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->addDay(),
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk();
});

it('redirects dashboard access to billing after trial expiry', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->subMinute(),
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertRedirect(route('admin.index', ['tab' => 'billing']));
});

it('returns payment required for json requests after trial expiry', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->subMinute(),
    ]);

    $this->actingAs($user)
        ->getJson(route('navigation.state'))
        ->assertStatus(402);
});

it('allows the billing page after trial expiry', function (): void {
    $user = ($this->makeAdmin)([
        'trial_ends_at' => now()->subMinute(),
    ]);

    $this->actingAs($user)
        ->get(route('admin.index', ['tab' => 'billing']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('adminHub.billing.hasAccess', false));
});

it('allows the profile page after trial expiry', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->subMinute(),
    ]);

    $this->actingAs($user)
        ->get(route('profile.edit'))
        ->assertOk();
});

it('does not exempt profile connector management after trial expiry', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->subMinute(),
    ], ['system-users-manage']);

    $this->actingAs($user)
        ->get(route('profile.connectors.index'))
        ->assertRedirect(route('admin.index', ['tab' => 'billing']));
});

it('shows billing management controls to billing administrators', function (): void {
    $user = ($this->makeAdmin)(['trial_ends_at' => now()->addDay()]);

    $this->actingAs($user)->get(route('admin.index', ['tab' => 'billing']))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('adminHub.activeTab', 'billing')
            ->where('adminHub.billing.canManageBilling', true)
            ->where('adminHub.billing.trialActive', true)
            ->where('adminHub.billing.checkoutUrl', route('billing.checkout.store', absolute: false)));
});

it('denies billing management to a tenant user without an administrative permission', function (): void {
    $this->actingAs(($this->makeUser)())
        ->get(route('admin.index', ['tab' => 'billing']))->assertForbidden();
});

it('creates the billing manage permission when roles and permissions are seeded', function (): void {
    $this->seed(TenancyRolesPermissionsSeeder::class);

    expect(Permission::query()->where('slug', 'billing-subscription-manage')->exists())->toBeTrue();
});

it('grants billing management to the seeded admin role', function (): void {
    $this->seed(TenancyRolesPermissionsSeeder::class);

    $adminRole = Role::query()->where('name', 'admin')->firstOrFail();

    expect($adminRole->permissions()->where('slug', 'billing-subscription-manage')->exists())->toBeTrue();
});

it('allows invited tenant users through the shared tenant trial', function (): void {
    $tenant = Tenant::factory()->create([
        'trial_ends_at' => now()->addDay(),
    ]);
    $invitedUser = User::factory()->for($tenant)->create();

    $this->actingAs($invitedUser)
        ->get(route('dashboard'))
        ->assertOk();
});

it('locks invited tenant users when the shared tenant trial expires', function (): void {
    $tenant = Tenant::factory()->create([
        'trial_ends_at' => now()->subMinute(),
    ]);
    $invitedUser = User::factory()->for($tenant)->create();

    $this->actingAs($invitedUser)
        ->get(route('dashboard'))
        ->assertRedirect(route('admin.index', ['tab' => 'billing']));
});

it('allows dashboard access with active subscription status', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->subDay(),
        'billing_subscription_status' => Tenant::BILLING_SUBSCRIPTION_STATUS_ACTIVE,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk();
});

it('allows dashboard access with provider trialing subscription status', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->subDay(),
        'billing_subscription_status' => Tenant::BILLING_SUBSCRIPTION_STATUS_TRIALING,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk();
});

it('allows dashboard access with active subscription status until a future end date', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->subDay(),
        'billing_subscription_status' => Tenant::BILLING_SUBSCRIPTION_STATUS_ACTIVE,
        'billing_subscription_ends_at' => now()->addDay(),
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk();
});

it('locks dashboard access when active subscription has ended', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->subDay(),
        'billing_subscription_status' => Tenant::BILLING_SUBSCRIPTION_STATUS_ACTIVE,
        'billing_subscription_ends_at' => now()->subMinute(),
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertRedirect(route('admin.index', ['tab' => 'billing']));
});

it('does not grant access for past due subscription status', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->subDay(),
        'billing_subscription_status' => Tenant::BILLING_SUBSCRIPTION_STATUS_PAST_DUE,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertRedirect(route('admin.index', ['tab' => 'billing']));
});

it('restores MRP navigation and tenant routes for an unbilled super admin only', function (): void {
    $owner = ($this->makeUser)(['trial_ends_at' => null]);
    $owner->roles()->attach(Role::query()->create(['name' => 'super-admin']));
    $member = User::factory()->for($owner->tenant)->create();

    $this->post('/login', ['email' => $owner->email, 'password' => 'password'])
        ->assertRedirect('/dashboard');
    $this->get(route('dashboard'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('shell.navigation.dashboardUrl', '/dashboard')
            ->where('shell.navigation.groups.0.key', 'dashboard'));
    $this->get(route('materials.index'))->assertOk();
    $this->get('/admin/iq-commercial')->assertOk();
    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('authRoutes.dashboardUrl', '/dashboard'));
    expect(app(TenantBillingEntitlement::class)->hasAccess($owner->tenant))->toBeFalse();

    $this->actingAs($member)->get(route('dashboard'))
        ->assertRedirect(route('admin.index', ['tab' => 'billing']));
});

it('scopes an unbilled super admin MRP request to their own tenant', function (): void {
    $owner = ($this->makeUser)(['trial_ends_at' => null]);
    $owner->roles()->attach(Role::query()->create(['name' => 'super-admin']));
    $ownCustomer = Customer::factory()->create(['tenant_id' => $owner->tenant_id]);
    $otherCustomer = Customer::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);

    $this->actingAs($owner)->get(route('sales.customers.show', $ownCustomer))->assertOk();
    $this->get(route('sales.customers.show', $otherCustomer))->assertNotFound();
});

it('allows dashboard access during a temporary billing exemption', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->subDay(),
        'billing_exempt_until' => now()->addDay(),
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk();
});

it('locks dashboard access after a temporary billing exemption expires', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->subDay(),
        'billing_exempt_until' => now()->subMinute(),
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertRedirect(route('admin.index', ['tab' => 'billing']));
});

it('keeps domain permission gates layered under billing trial access', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->addDay(),
    ]);

    $this->actingAs($user)
        ->get(route('materials.index'))
        ->assertForbidden();
});

it('blocks operational routes before domain gates when billing access has expired', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->subMinute(),
    ], ['inventory-materials-view']);

    $this->actingAs($user)
        ->get(route('materials.index'))
        ->assertRedirect(route('admin.index', ['tab' => 'billing']));
});

it('reports active access from the billing entitlement service during trial', function (): void {
    $tenant = Tenant::factory()->create([
        'trial_ends_at' => now()->addMinute(),
    ]);

    expect(app(TenantBillingEntitlement::class)->hasAccess($tenant))->toBeTrue();
});

it('reports inactive access from the billing entitlement service without trial subscription or exemption', function (): void {
    $tenant = Tenant::factory()->create([
        'trial_ends_at' => now()->subMinute(),
        'billing_exempt_until' => null,
        'billing_subscription_status' => null,
        'billing_subscription_ends_at' => null,
    ]);

    expect(app(TenantBillingEntitlement::class)->hasAccess($tenant))->toBeFalse();
});

it('redirects billing admins to stripe checkout during trial and preserves trial end', function (): void {
    config([
        'services.stripe.secret' => 'sk_test_123',
        'services.stripe.subscription_price_id' => 'price_123',
    ]);

    $trialEndsAt = now()->addDays(3);
    $user = ($this->makeAdmin)([
        'trial_ends_at' => $trialEndsAt,
    ]);

    Http::fake([
        'https://api.stripe.com/v1/checkout/sessions' => Http::response([
            'url' => 'https://checkout.stripe.test/session_123',
        ]),
    ]);

    $this->actingAs($user)
        ->post(route('billing.checkout.store'))
        ->assertRedirect('https://checkout.stripe.test/session_123');

    Http::assertSent(function ($request) use ($trialEndsAt): bool {
        $payload = $request->data();

        return $request->hasHeader('Authorization', 'Bearer sk_test_123')
            && $payload['mode'] === 'subscription'
            && $payload['line_items'][0]['price'] === 'price_123'
            && $payload['success_url'] === route('admin.index', ['tab' => 'billing']) . '&checkout=success'
            && $payload['client_reference_id'] !== ''
            && $payload['subscription_data']['trial_end'] === $trialEndsAt->timestamp;
    });
});

it('shows waiting state until a signed subscription event updates billing', function (): void {
    config(['services.stripe.webhook_secret' => 'whsec_test']);
    $user = ($this->makeAdmin)(['trial_ends_at' => now()->subDay()]);
    $url = route('admin.index', ['tab' => 'billing', 'checkout' => 'success']);

    $this->actingAs($user)->get($url)->assertOk()
        ->assertSee('Subscription access updates after Stripe confirmation.');
    expect($user->tenant->fresh()->billing_subscription_status)->toBeNull();

    $payload = json_encode([
        'id' => 'evt_paid_projection',
        'created' => now()->timestamp,
        'type' => 'customer.subscription.created',
        'data' => ['object' => [
            'id' => 'sub_projection',
            'customer' => 'cus_projection',
            'status' => 'active',
            'current_period_end' => now()->addMonth()->timestamp,
            'metadata' => ['tenant_id' => (string) $user->tenant_id],
        ]],
    ], JSON_THROW_ON_ERROR);
    ($this->postStripeWebhook)($payload, ($this->stripeSignature)($payload))->assertOk();

    $tenant = $user->tenant->fresh();
    expect($tenant->billing_subscription_status)->toBe('active')
        ->and($tenant->billing_subscription_ends_at->timestamp)->toBe(now()->addMonth()->timestamp);
    $this->actingAs($user->fresh())->get(route('dashboard'))->assertOk();
});

it('does not allow non-admin tenant users to start checkout', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->addDay(),
    ]);

    $this->actingAs($user)
        ->post(route('billing.checkout.store'))
        ->assertForbidden();
});

it('redirects soft unverified billing admins away from checkout', function (): void {
    $user = ($this->makeAdmin)([
        'trial_ends_at' => now()->addDay(),
    ]);
    $user->forceFill([
        'email_verified_at' => null,
        'created_at' => now()->subHour(),
    ])->save();

    Http::fake();

    $this->actingAs($user)
        ->post(route('billing.checkout.store'))
        ->assertRedirect(route('verification.notice'));

    Http::assertNothingSent();
});

it('allows soft unverified users to access the app for twenty four hours', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->addDay(),
    ]);
    $user->forceFill([
        'email_verified_at' => null,
        'created_at' => now()->subHours(23),
    ])->save();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where(
            'shell.verificationNotice.message',
            fn (string $message): bool => str_starts_with($message, 'Your email is not verified.')
        ));
});

it('shows the soft verification banner on the billing page', function (): void {
    $user = ($this->makeAdmin)([
        'trial_ends_at' => now()->addDay(),
    ]);
    $user->forceFill([
        'email_verified_at' => null,
        'created_at' => now()->subHour(),
    ])->save();

    $this->actingAs($user)
        ->get(route('admin.index', ['tab' => 'billing']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where(
            'shell.verificationNotice.message',
            fn (string $message): bool => str_starts_with($message, 'Your email is not verified.')
        ));
});

it('hard locks unverified users after the twenty four hour grace period', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->addDay(),
    ]);
    $user->forceFill([
        'email_verified_at' => null,
        'created_at' => now()->subHours(25),
    ])->save();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertRedirect(route('verification.notice'));
});

it('returns forbidden json for hard unverified users after the grace period', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->addDay(),
    ]);
    $user->forceFill([
        'email_verified_at' => null,
        'created_at' => now()->subHours(25),
    ])->save();

    $this->actingAs($user)
        ->getJson(route('navigation.state'))
        ->assertForbidden();
});

it('dismisses the soft verification banner for the current session only', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->addDay(),
    ]);
    $user->forceFill([
        'email_verified_at' => null,
        'created_at' => now()->subHour(),
    ])->save();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where(
            'shell.verificationNotice.message',
            fn (string $message): bool => str_starts_with($message, 'Your email is not verified.')
        ));

    $this->actingAs($user)
        ->delete(route('verification.grace-banner.destroy'))
        ->assertRedirect();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('shell.verificationNotice', null));

    $this->flushSession();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where(
            'shell.verificationNotice.message',
            fn (string $message): bool => str_starts_with($message, 'Your email is not verified.')
        ));
});

it('does not show the soft verification banner to verified users', function (): void {
    $user = ($this->makeUser)([
        'trial_ends_at' => now()->addDay(),
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('shell.verificationNotice', null));
});

it('stores stripe identifiers from a completed checkout webhook', function (): void {
    config(['services.stripe.webhook_secret' => 'whsec_test']);

    $tenant = Tenant::factory()->create();
    $payload = json_encode([
        'id' => 'evt_checkout',
        'created' => now()->timestamp,
        'type' => 'checkout.session.completed',
        'data' => [
            'object' => [
                'mode' => 'subscription',
                'status' => 'complete',
                'client_reference_id' => (string) $tenant->id,
                'customer' => 'cus_123',
                'subscription' => 'sub_123',
                'metadata' => [
                    'tenant_id' => (string) $tenant->id,
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    ($this->postStripeWebhook)($payload, ($this->stripeSignature)($payload))->assertOk();

    $tenant->refresh();

    expect($tenant->billing_provider)->toBe('stripe')
        ->and($tenant->billing_provider_customer_id)->toBe('cus_123')
        ->and($tenant->billing_provider_subscription_id)->toBe('sub_123');
});

it('stores provider trialing subscription status from a stripe webhook', function (): void {
    config(['services.stripe.webhook_secret' => 'whsec_test']);

    $tenant = Tenant::factory()->create([
        'trial_ends_at' => now()->subDay(),
    ]);
    $payload = json_encode([
        'id' => 'evt_trialing',
        'created' => now()->timestamp,
        'type' => 'customer.subscription.updated',
        'data' => [
            'object' => [
                'id' => 'sub_456',
                'customer' => 'cus_456',
                'status' => 'trialing',
                'metadata' => [
                    'tenant_id' => (string) $tenant->id,
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    ($this->postStripeWebhook)($payload, ($this->stripeSignature)($payload))->assertOk();

    $tenant->refresh();

    expect($tenant->billing_provider)->toBe('stripe')
        ->and($tenant->billing_provider_customer_id)->toBe('cus_456')
        ->and($tenant->billing_provider_subscription_id)->toBe('sub_456')
        ->and($tenant->billing_subscription_status)->toBe(Tenant::BILLING_SUBSCRIPTION_STATUS_TRIALING)
        ->and(app(TenantBillingEntitlement::class)->hasAccess($tenant))->toBeTrue();
});

it('rejects stripe webhooks with invalid signatures', function (): void {
    config(['services.stripe.webhook_secret' => 'whsec_test']);

    $payload = json_encode([
        'type' => 'customer.subscription.updated',
        'data' => ['object' => []],
    ], JSON_THROW_ON_ERROR);

    ($this->postStripeWebhook)($payload, 't=' . now()->timestamp . ',v1=invalid')->assertStatus(400);
});

it('rejects stale and future Stripe webhook signatures even when correctly signed', function (): void {
    config(['services.stripe.webhook_secret' => 'whsec_test']);
    $this->travelTo(Carbon::parse('2026-12-16 12:00:00 UTC'));
    $payload = json_encode([
        'id' => 'evt_freshness',
        'created' => now()->timestamp,
        'type' => 'customer.subscription.updated',
        'data' => ['object' => []],
    ], JSON_THROW_ON_ERROR);

    foreach ([-301, 301] as $offset) {
        $timestamp = now()->timestamp + $offset;
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, 'whsec_test');
        ($this->postStripeWebhook)($payload, "t={$timestamp},v1={$signature}")->assertBadRequest();
    }
});

it('accepts a matching Stripe signature among several v1 values', function (): void {
    config(['services.stripe.webhook_secret' => 'whsec_test']);
    $payload = json_encode([
        'id' => 'evt_overlap',
        'created' => now()->timestamp,
        'type' => 'unrelated.test',
        'data' => ['object' => []],
    ], JSON_THROW_ON_ERROR);

    ($this->postStripeWebhook)($payload, ($this->stripeSignature)($payload) . ',v1=' . str_repeat('0', 64))
        ->assertOk();
});

it('does not use an arbitrary checkout return session to mutate or reveal another tenant', function (): void {
    config(['services.stripe.secret' => 'sk_test_123']);
    $user = ($this->makeAdmin)(['trial_ends_at' => now()->subDay()]);
    $other = Tenant::factory()->create(['tenant_name' => 'Foreign tenant fixture']);
    Http::fake([
        'https://api.stripe.com/v1/checkout/sessions/*' => Http::response([
            'id' => 'cs_other',
            'customer' => 'cus_other',
            'subscription' => 'sub_other',
            'metadata' => ['tenant_id' => (string) $other->id],
        ]),
    ]);

    $this->actingAs($user)->get(route('admin.index', [
        'tab' => 'billing',
        'checkout' => 'success',
        'session_id' => 'cs_other',
    ]))->assertOk()
        ->assertDontSee('Foreign tenant fixture');

    Http::assertNothingSent();
    expect($other->fresh()->billing_provider_subscription_id)->toBeNull();
});

it('deduplicates signed events and does not apply an older subscription event over current state', function (): void {
    config(['services.stripe.webhook_secret' => 'whsec_test']);
    $this->travelTo(Carbon::parse('2026-12-16 12:00:00 UTC'));
    $tenant = Tenant::factory()->create();
    foreach ([
        ['evt_canceled', 0, 'canceled'],
        ['evt_active', -10, 'active'],
        ['evt_canceled', 0, 'canceled'],
    ] as [$id, $offset, $status]) {
        $payload = json_encode([
            'id' => $id,
            'created' => now()->timestamp + $offset,
            'type' => 'customer.subscription.updated',
            'data' => ['object' => [
                'id' => 'sub_ordering',
                'customer' => 'cus_ordering',
                'status' => $status,
                'metadata' => ['tenant_id' => (string) $tenant->id],
            ]],
        ], JSON_THROW_ON_ERROR);
        ($this->postStripeWebhook)($payload, ($this->stripeSignature)($payload))->assertOk();
    }

    $this->assertDatabaseCount('stripe_webhook_events', 2);
    expect($tenant->fresh()->billing_subscription_status)->toBe('canceled');
});

it('shows tenant IQ without providing MRP navigation to a plugin-only tenant', function (): void {
    $user = ($this->makeUser)(['trial_ends_at' => null], ['sales-customers-manage']);

    $this->actingAs($user)->get('/iq')->assertOk()
        ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->component('Iq/Index')
            ->has('shell.navigation.groups', 1)
            ->where('shell.navigation.groups.0.key', 'iq')
            ->where('shell.navigation.dashboardUrl', '/iq'));
});

it('requires an authenticated tenant for the IQ workspace and denies publisher access to tenant administrators', function (): void {
    $this->get('/iq')->assertRedirect('/?auth=login');
    $this->actingAs(($this->makeAdmin)())->get('/admin/iq-commercial')->assertForbidden();
});

it('renders the separate publisher workspace for the super admin', function (): void {
    $user = ($this->makeUser)();
    $user->roles()->attach(Role::query()->create(['name' => 'super-admin']));

    $this->actingAs($user)->get('/admin/iq-commercial')->assertOk()
        ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->component('Iq/Commercial')
            ->where('releasesUrl', '/api/commercial/v1/admin/releases')
            ->where('candidateUrl', '/api/commercial/v1/admin/products/foomake-referrals/release-candidates')
            ->where('forceUpdatesUrl', '/api/commercial/v1/admin/update-requests')
            ->where('rollbackUrl', '/api/commercial/v1/admin/rollback-requests')
            ->where('releaseApprovalAvailable', false)
            ->where('summary.products', 0)
            ->where('summary.subscriptions', 0)
            ->where('summary.customers', 0)
            ->where('summary.sites', 0));
});

it('starts an MRP trial only after a verified billing administrator confirms it', function (): void {
    $now = Carbon::parse('2026-12-16 12:00:00 UTC');
    $this->travelTo($now);
    $user = ($this->makeAdmin)(['trial_ends_at' => null]);

    $this->actingAs($user)->postJson('/admin/billing/mrp-trial', ['password' => 'incorrect'])
        ->assertUnprocessable();
    expect($user->tenant->fresh()->trial_ends_at)->toBeNull();

    $this->post('/admin/billing/mrp-trial', ['password' => 'password'])
        ->assertRedirect(route('dashboard'));
    expect($user->tenant->fresh()->trial_ends_at->equalTo($now->copy()->addDays(7)))->toBeTrue();
});

it('does not restart a previously activated MRP trial or allow an unprivileged activation', function (): void {
    $now = Carbon::parse('2026-12-16 12:00:00 UTC');
    $this->travelTo($now);
    $previous = $now->copy()->subDay();
    $admin = ($this->makeAdmin)(['trial_ends_at' => $previous]);
    $this->actingAs($admin)->postJson('/admin/billing/mrp-trial', ['password' => 'password'])
        ->assertConflict();
    expect($admin->tenant->fresh()->trial_ends_at->equalTo($previous))->toBeTrue();

    $this->actingAs(($this->makeUser)(['trial_ends_at' => null]))
        ->postJson('/admin/billing/mrp-trial', ['password' => 'password'])->assertForbidden();
});

it('reconciles ambiguous same-second subscription updates from the linked Stripe subscription', function (): void {
    config([
        'services.stripe.secret' => 'stripe-fixture',
        'services.stripe.webhook_secret' => 'whsec_test',
    ]);
    $this->travelTo(Carbon::parse('2026-12-16 12:00:00 UTC'));
    $tenant = Tenant::factory()->create();
    $current = fn (string $status): array => [
        'id' => 'sub_same_second',
        'customer' => 'cus_same_second',
        'status' => $status,
        'metadata' => ['tenant_id' => (string) $tenant->id],
    ];
    Http::fake(['https://api.stripe.com/v1/subscriptions/sub_same_second' => Http::response($current('canceled'))]);

    foreach (['evt_canceled_tie' => 'canceled', 'evt_stale_tie' => 'active'] as $id => $status) {
        $payload = json_encode([
            'id' => $id,
            'created' => now()->timestamp,
            'type' => 'customer.subscription.updated',
            'data' => ['object' => $current($status)],
        ], JSON_THROW_ON_ERROR);

        ($this->postStripeWebhook)($payload, ($this->stripeSignature)($payload))->assertOk();
    }

    Http::assertSentCount(1);
    expect($tenant->fresh()->billing_subscription_status)->toBe('canceled');
});

it('does not bind a signed subscription event to a tenant when provider identifiers are already owned elsewhere', function (): void {
    config(['services.stripe.webhook_secret' => 'whsec_test']);
    $owner = Tenant::factory()->create([
        'billing_provider' => 'stripe',
        'billing_provider_customer_id' => 'cus_original',
        'billing_provider_subscription_id' => 'sub_original',
        'billing_subscription_status' => 'active',
    ]);
    $other = Tenant::factory()->create();
    $payload = json_encode([
        'id' => 'evt_inconsistent_owner',
        'created' => now()->timestamp,
        'type' => 'customer.subscription.updated',
        'data' => ['object' => [
            'id' => 'sub_original',
            'customer' => 'cus_original',
            'status' => 'canceled',
            'metadata' => ['tenant_id' => (string) $other->id],
        ]],
    ], JSON_THROW_ON_ERROR);

    ($this->postStripeWebhook)($payload, ($this->stripeSignature)($payload))->assertOk();
    expect($other->fresh()->billing_provider_subscription_id)->toBeNull()
        ->and($owner->fresh()->billing_subscription_status)->toBe('active');
});

it('enforces one tenant owner per provider identifier in the database', function (string $field): void {
    $binding = [$field => 'provider_fixture_id'];
    Tenant::factory()->create($binding);

    expect(fn () => Tenant::factory()->create($binding))
        ->toThrow(UniqueConstraintViolationException::class);
})->with(['billing_provider_customer_id', 'billing_provider_subscription_id']);
