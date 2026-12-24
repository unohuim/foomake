<?php

declare(strict_types=1);

use App\Actions\Auth\WebsiteSignInGrants;
use App\Models\User;
use App\Notifications\WebsiteMagicLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

it('replaces an authenticated browser only after a valid password', function (): void {
    $previous = User::factory()->create(['remember_token' => Str::random(60)]);
    $incoming = User::factory()->create();
    $this->actingAs($previous)->withSession(['auth.password_confirmed_at' => time(), 'url.intended' => '/admin']);
    $session = session()->getId();
    $this->withCookie(config('session.cookie'), $session)->withCredentials();
    $remember = $previous->remember_token;
    $this->postJson('/login', ['email' => $incoming->email, 'password' => 'wrong'])->assertUnprocessable();
    $this->assertAuthenticatedAs($previous);
    expect(session()->getId())->toBe($session);
    $this->post('/login', ['email' => $incoming->email, 'password' => 'password'])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($incoming);
    expect(session()->getId())->not->toBe($session)
        ->and(session()->has('auth.password_confirmed_at'))->toBeFalse()
        ->and($previous->fresh()->remember_token)->toBe($remember);
    $this->withCookie(config('session.cookie'), session()->getId());
    $this->postJson('/logout')->assertStatus(419);
    $this->assertAuthenticatedAs($incoming);
    $this->withHeader('X-CSRF-TOKEN', csrf_token())->post('/logout')->assertRedirect('/');
    $this->assertGuest();
});

it('switches from an authenticated browser using a valid magic link and leaves it signed in on replay', function (): void {
    $previous = User::factory()->create();
    $incoming = User::factory()->create();
    Notification::fake();
    $this->actingAs($previous)->postJson('/sign-in/magic/request', ['email' => $incoming->email])->assertAccepted();
    app(WebsiteSignInGrants::class)->deliver();
    $grant = '';
    Notification::assertSentOnDemand(WebsiteMagicLink::class, function (WebsiteMagicLink $notice) use (&$grant): bool {
        $grant = parse_url($notice->url, PHP_URL_FRAGMENT);

        return true;
    });
    $this->postJson('/sign-in/magic', ['grant' => $grant])->assertOk();
    $this->assertAuthenticatedAs($incoming);
    $this->withCookie(config('session.cookie'), session()->getId())->withCredentials();
    $this->withHeader('X-CSRF-TOKEN', csrf_token())->postJson('/sign-in/magic', ['grant' => $grant])->assertGone();
    $this->assertAuthenticatedAs($incoming);
});

it('replaces the browser account only after a fresh IQ grant matches its browser challenge', function (): void {
    $previous = User::factory()->create();
    $incoming = User::factory()->create();
    $grants = app(WebsiteSignInGrants::class);
    $origin = 'https://merchant.example.test';
    $human = [
        'challenge_id' => (string) Str::uuid(),
        'user_id' => $incoming->id,
        'tenant_id' => $incoming->tenant_id,
        'site_url' => $origin . '/',
        'installation_uuid' => (string) Str::uuid(),
        'token_digest' => hash('sha256', Str::random(64)),
        'website_token_digest' => hash('sha256', Str::random(64)),
        'website_email_digest' => hash('sha256', Str::lower($incoming->email)),
        'expires_at' => now()->addMinutes(15)->timestamp,
    ];
    DB::table('iq_human_sessions')->insert($human);
    $this->actingAs($previous)->get('/sign-in/iq?origin=' . urlencode($origin))->assertOk();
    $binding = session('iq_browser_sign_in');
    $session = session()->getId();
    $this->withCookie(config('session.cookie'), $session)->withCredentials();
    $grant = $grants->issueIq((object) $human, $binding['value'], $origin, true);
    expect($grant)->toBeString();
    $this->withSession(['iq_browser_sign_in' => [...$binding, 'value' => str_repeat('a', 64)]]);
    session()->save();
    $this->postJson('/sign-in/iq', ['grant' => $grant])->assertGone();
    $this->assertAuthenticatedAs($previous);
    expect(session()->getId())->toBe($session);
    $this->withSession(['iq_browser_sign_in' => $binding]);
    session()->save();
    $this->postJson('/sign-in/iq', ['grant' => $grant])->assertOk();
    $this->assertAuthenticatedAs($incoming);
    expect(session()->getId())->not->toBe($session);
});

it('destroys the old administrator session and retains sessions on another browser', function (): void {
    config(['session.driver' => 'database']);
    $administrator = User::factory()->create();
    $administrator->roles()->attach(\App\Models\Role::query()->create(['name' => 'super-admin']));
    $customer = User::factory()->create();
    $cookie = config('session.cookie');
    $credentials = ['email' => $administrator->email, 'password' => 'password'];

    $this->post('/login', $credentials)->assertRedirect('/dashboard');
    $anotherBrowser = session()->getId();
    app('auth')->forgetGuards();
    $this->post('/login', $credentials)->assertRedirect('/dashboard');
    $prior = session()->getId();
    $priorToken = csrf_token();

    app('auth')->forgetGuards();
    $this->withCookie($cookie, $prior)->withCredentials()
        ->post('/login', ['email' => $customer->email, 'password' => 'password'])->assertRedirect('/dashboard');
    $replacement = session()->getId();
    $currentToken = csrf_token();
    $this->assertAuthenticatedAs($customer);
    $this->assertDatabaseMissing('sessions', ['id' => $prior]);
    $this->assertDatabaseHas('sessions', ['id' => $anotherBrowser, 'user_id' => $administrator->id]);
    expect($replacement)->not->toBe($prior)
        ->and($currentToken)->not->toBe($priorToken);

    app('auth')->forgetGuards();
    $this->withCookie($cookie, $replacement)->withHeader('X-CSRF-TOKEN', $priorToken)
        ->postJson('/admin/iq-commercial/catalog/sync')->assertStatus(419);
    $this->get('/admin/iq-commercial/catalog', ['X-Inertia' => 'true'])
        ->assertStatus(409)->assertHeader('X-Inertia-Location', url('/admin/iq-commercial/catalog'));
    $this->withHeader('X-CSRF-TOKEN', $currentToken)
        ->postJson('/admin/iq-commercial/catalog/sync')->assertForbidden();

    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    app('auth')->forgetGuards();
    $this->withCookie($cookie, $prior)->getJson('/api/commercial/v1/admin/releases')->assertUnauthorized();
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    app('auth')->forgetGuards();
    $this->withCookie($cookie, $anotherBrowser)->getJson('/api/commercial/v1/admin/releases')->assertOk();
    $this->assertAuthenticatedAs($administrator);
});
