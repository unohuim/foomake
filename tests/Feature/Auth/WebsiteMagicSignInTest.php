<?php

declare(strict_types=1);

use App\Actions\Auth\WebsiteSignInGrants;
use App\Models\User;
use App\Notifications\WebsiteMagicLink;
use Illuminate\Support\Facades\Notification;

it('delivers a single-use website link without a password and rejects replay', function (): void {
    $user = User::factory()->create(['website_activation_pending' => true]);
    Notification::fake();
    $this->postJson('/sign-in/magic/request', ['email' => $user->email])->assertAccepted();
    $this->postJson('/sign-in/magic/request', ['email' => 'nobody@example.test'])->assertAccepted();
    $this->artisan('iq:deliver-website-account-emails')->assertSuccessful();
    $link = '';
    Notification::assertSentOnDemand(WebsiteMagicLink::class, function (WebsiteMagicLink $notice) use (&$link): bool {
        $link = $notice->url;

        return true;
    });
    Notification::assertCount(1);
    $token = parse_url($link, PHP_URL_FRAGMENT);
    $this->get('/sign-in/magic')->assertOk();
    $this->assertGuest();
    $this->postJson('/sign-in/magic', ['grant' => $token])->assertOk()->assertJsonPath('redirect', '/dashboard');
    $this->assertAuthenticatedAs($user);
    auth()->logout();
    $this->postJson('/sign-in/magic', ['grant' => $token])->assertGone();
    expect($user->fresh()->tenant_id)->toBe($user->tenant_id);
});

it('rejects expired grants', function (): void {
    $user = User::factory()->create();
    Notification::fake();
    $this->postJson('/sign-in/magic/request', ['email' => $user->email])->assertAccepted();
    app(WebsiteSignInGrants::class)->deliver();
    $grant = '';
    Notification::assertSentOnDemand(WebsiteMagicLink::class, function (WebsiteMagicLink $notice) use (&$grant): bool {
        $grant = parse_url($notice->url, PHP_URL_FRAGMENT);

        return true;
    });
    $this->travel(16)->minutes();
    $this->postJson('/sign-in/magic', ['grant' => $grant])->assertGone();
    $this->assertGuest();

    $existing = User::factory()->create();
    $this->actingAs($existing)->postJson('/sign-in/magic', ['grant' => $grant])->assertGone();
    $this->assertAuthenticatedAs($existing);
});

it('binds an IQ grant to a live human, installation, origin and original publisher browser', function (): void {
    $user = User::factory()->create();
    $iqBearer = bin2hex(random_bytes(32));
    $installationBearer = bin2hex(random_bytes(32));
    $origin = 'https://commerce.example.test';
    $installation = (string) \Illuminate\Support\Str::uuid();
    \Illuminate\Support\Facades\DB::table('iq_human_sessions')->insert([
        'challenge_id' => (string) \Illuminate\Support\Str::uuid(), 'token_digest' => hash('sha256', $iqBearer),
        'user_id' => $user->id, 'tenant_id' => $user->tenant_id, 'site_url' => $origin . '/',
        'installation_uuid' => $installation, 'expires_at' => now()->addMinutes(10)->timestamp,
    ]);
    \Illuminate\Support\Facades\DB::table('iq_installations')->insert([
        'id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => $user->tenant_id,
        'installation_uuid' => $installation, 'site_url' => $origin . '/',
        'site_digest' => hash('sha256', $origin . '/'), 'environment' => 'production',
        'public_key' => str_repeat('a', 64), 'access_digest' => hash('sha256', $installationBearer),
        'refresh_digest' => str_repeat('c', 64), 'access_expires_at' => now()->addMinutes(15)->timestamp,
        'refresh_expires_at' => now()->addDays(90)->timestamp,
    ]);
    $open = '/sign-in/iq?origin=' . urlencode($origin);
    $issue = '/api/commercial/v1/iq/website-sign-in/grants';
    $this->get($open)->assertOk()->assertHeader('X-Frame-Options', 'DENY');
    $binding = session('iq_browser_sign_in');
    $proposal = ['challenge' => $binding['value'], 'origin' => $origin];
    $this->postJson($issue, $proposal)->assertForbidden();
    $this->withToken($installationBearer)->postJson($issue, $proposal)->assertForbidden();
    $this->withToken($iqBearer)->postJson($issue, [...$proposal, 'origin' => 'https://elsewhere.example.test'])->assertConflict();
    $grant = $this->postJson($issue, $proposal)->assertCreated()->assertJsonPath('expires_in', 60)->json('grant');
    $this->postJson($issue, $proposal)->assertConflict();
    $this->withSession(['iq_browser_sign_in' => [...$binding, 'value' => str_repeat('d', 64)]])
        ->postJson('/sign-in/iq', ['grant' => $grant])->assertGone();
    $this->assertGuest();
    $this->withSession(['iq_browser_sign_in' => $binding])->postJson('/sign-in/iq', ['grant' => $grant])->assertOk();
    $this->assertAuthenticatedAs($user);
    auth()->logout();
    $this->withSession(['iq_browser_sign_in' => $binding])->postJson('/sign-in/iq', ['grant' => $grant])->assertGone();

    $this->get($open)->assertOk();
    $grant = $this->postJson($issue, ['challenge' => session('iq_browser_sign_in.value'), 'origin' => $origin])
        ->assertCreated()->json('grant');
    $this->travel(61)->seconds();
    $this->postJson('/sign-in/iq', ['grant' => $grant])->assertGone();
});

it('preserves password sign-in for a verified MRP user with a legacy pending flag', function (): void {
    $user = User::factory()->create(['website_activation_pending' => true]);
    $this->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => true])
        ->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
});

it('renders both welcome email formats without retired activation instructions', function (): void {
    $welcome = (new \App\Notifications\IqWebsiteAccountEmail(
        'merchant@example.test', 'https://shop.example.test/', true, 'array'
    ))->toMail(new stdClass());

    foreach ($welcome->view as $template) {
        $rendered = view($template, $welcome->viewData)->render();
        expect($rendered)->toContain('Send magic link')->not->toContain('Activate my Foomake account');
    }
});

it('keeps website verification after the commercial human session expires', function (): void {
    $user = User::factory()->create();
    $bearer = bin2hex(random_bytes(32));
    $id = (string) \Illuminate\Support\Str::uuid();
    $origin = 'https://verified.example.test';
    \Illuminate\Support\Facades\DB::table('iq_human_sessions')->insert([
        'challenge_id' => $id, 'token_digest' => hash('sha256', $bearer),
        'user_id' => $user->id, 'tenant_id' => $user->tenant_id, 'site_url' => $origin . '/',
        'installation_uuid' => (string) \Illuminate\Support\Str::uuid(),
        'expires_at' => now()->addMinutes(15)->timestamp,
    ]);
    $base = '/api/commercial/v1/iq';
    $credential = $this->withToken($bearer)->postJson($base . '/website-verification')
        ->assertCreated()->json('verification_token');
    $this->travel(8)->days();
    $this->artisan('iq:prune-human-authorization')->assertSuccessful();
    $this->getJson($base . '/human-session')->assertForbidden();
    $this->withToken($credential)->getJson($base . '/human-session')->assertForbidden();
    $this->getJson($base . '/website-verification')->assertOk()->assertJsonPath('verified', true);
    $this->get('/sign-in/iq?origin=' . urlencode($origin))->assertOk();
    $input = ['challenge' => session('iq_browser_sign_in.value'), 'origin' => $origin];
    $grant = $this->postJson($base . '/website-sign-in/grants', $input)->assertCreated()->json('grant');
    $this->postJson('/sign-in/iq', ['grant' => $grant])->assertOk();
    $this->assertAuthenticatedAs($user);
    auth()->logout();
    $this->get('/sign-in/iq?origin=' . urlencode($origin))->assertOk();
    $pending = ['challenge' => session('iq_browser_sign_in.value'), 'origin' => $origin];
    $unconsumed = $this->postJson($base . '/website-sign-in/grants', $pending)->assertCreated()->json('grant');
    $this->deleteJson($base . '/website-verification')->assertOk();
    $this->postJson('/sign-in/iq', ['grant' => $unconsumed])->assertGone();
    $this->getJson($base . '/website-verification')->assertForbidden();
});

it('rotates a website credential on sign in and revokes its family on a mismatched replay', function (): void {
    $user = User::factory()->create();
    $bearer = bin2hex(random_bytes(32));
    $origin = 'https://rotating.example.test';
    \Illuminate\Support\Facades\DB::table('iq_human_sessions')->insert([
        'challenge_id' => (string) \Illuminate\Support\Str::uuid(), 'token_digest' => hash('sha256', $bearer),
        'user_id' => $user->id, 'tenant_id' => $user->tenant_id, 'site_url' => $origin . '/',
        'installation_uuid' => (string) \Illuminate\Support\Str::uuid(), 'expires_at' => now()->addMinutes(15)->timestamp,
    ]);
    $base = '/api/commercial/v1/iq';
    $old = $this->withToken($bearer)->postJson($base . '/website-verification')->assertCreated()->json('verification_token');
    $this->get('/sign-in/iq?origin=' . urlencode($origin))->assertOk();
    $request = ['challenge' => session('iq_browser_sign_in.value'), 'origin' => $origin, 'rotate' => true];
    $key = ['Idempotency-Key' => (string) \Illuminate\Support\Str::uuid()];
    $result = $this->withToken($old)->postJson($base . '/website-sign-in/grants', $request, $key)->assertCreated()->json();
    expect($result['verification_token'])->not->toBe($old);
    $this->postJson($base . '/website-sign-in/grants', $request, $key)->assertCreated()
        ->assertJsonPath('verification_token', $result['verification_token']);
    $this->withToken($result['verification_token'])->getJson($base . '/website-verification')->assertOk();
    $this->postJson($base . '/website-sign-in/grants', array_diff_key($request, ['rotate' => true]))->assertForbidden();
    $this->withToken($old)->postJson($base . '/website-sign-in/grants', $request, [
        'Idempotency-Key' => (string) \Illuminate\Support\Str::uuid(),
    ])->assertForbidden();
    $this->withToken($result['verification_token'])->getJson($base . '/website-verification')->assertForbidden();
    $this->postJson('/sign-in/iq', ['grant' => $result['grant']])->assertGone();
});
