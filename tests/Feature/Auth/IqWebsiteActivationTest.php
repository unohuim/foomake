<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\IqWebsiteAccountEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

it('activates the existing IQ identity once and preserves its tenant', function (): void {
    $user = User::factory()->create(['website_activation_pending' => true]);
    $id = (string) Str::uuid();
    DB::table('iq_website_account_emails')->insert([
        'id' => $id, 'deduplication_key' => 'activation:' . $user->id,
        'user_id' => $user->id, 'site_url' => 'https://store.example.test/',
        'kind' => 'activation', 'requested_at' => now(), 'available_at' => now(),
    ]);

    $this->postJson('/login', ['email' => $user->email, 'password' => 'password'])->assertUnprocessable();
    $this->assertGuest();
    Notification::fake();
    $this->artisan('iq:deliver-website-account-emails')->assertSuccessful();
    $this->artisan('iq:deliver-website-account-emails')->assertSuccessful();
    Notification::assertCount(1);
    $link = '';
    Notification::assertSentOnDemand(IqWebsiteAccountEmail::class, function ($notice, $channels, $notifiable) use ($user, &$link): bool {
        $link = $notice->actionUrl;
        return $notifiable->routes['mail'] === $user->email;
    });

    $this->get($link)->assertOk()->assertSee($user->email);
    $this->postJson($link, ['password' => 'short', 'password_confirmation' => 'short'])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    $password = 'A long test password 420!';
    $this->post($link, ['password' => $password, 'password_confirmation' => $password])
        ->assertRedirect(route('iq.index', absolute: false));
    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->websiteActivationStatus())->toBe('activated')
        ->and($user->fresh()->tenant_id)->toBe($user->tenant_id);

    auth()->logout();
    $this->get($link)->assertGone();
    $this->post('/login', ['email' => $user->email, 'password' => $password])->assertRedirect();
    $this->assertAuthenticatedAs($user);
});

it('renews expired activation links without disclosing an account or resending before the cooldown', function (): void {
    $user = User::factory()->create(['website_activation_pending' => true]);
    $id = (string) Str::uuid();
    DB::table('iq_website_account_emails')->insert([
        'id' => $id, 'deduplication_key' => 'activation:' . $user->id,
        'user_id' => $user->id, 'site_url' => 'https://store.example.test/',
        'kind' => 'activation', 'requested_at' => now()->subMinutes(2), 'available_at' => now(),
        'sent_at' => now()->subMinutes(2),
    ]);

    $old = URL::temporarySignedRoute('website-activation.show', now()->addHour(), ['notice' => $id, 'revision' => 1]);
    $expired = URL::temporarySignedRoute('website-activation.show', now()->subMinute(), ['notice' => $id, 'revision' => 1]);
    $this->get($expired)->assertGone();
    $this->post('/account/activation/resend', ['email' => $user->email])->assertRedirect('/account/activation');
    $this->post('/account/activation/resend', ['email' => $user->email])->assertRedirect('/account/activation');
    $this->post('/account/activation/resend', ['email' => 'unknown@example.test'])->assertRedirect('/account/activation');
    $this->assertDatabaseHas('iq_website_account_emails', ['id' => $id, 'revision' => 2, 'sent_at' => null]);
    $this->get($old)->assertGone();
    $this->assertDatabaseCount('iq_website_account_emails', 1);
});

it('queues activation only for a verified human on their connected website', function (): void {
    $user = User::factory()->create(['website_activation_pending' => true]);
    $token = bin2hex(random_bytes(32));
    $installation = (string) Str::uuid();
    $session = (string) Str::uuid();
    $url = 'https://store.example.test/';
    DB::table('iq_human_sessions')->insert([
        'challenge_id' => $session, 'token_digest' => hash('sha256', $token),
        'user_id' => $user->id, 'tenant_id' => $user->tenant_id,
        'installation_uuid' => $installation, 'site_url' => $url, 'expires_at' => now()->addMinutes(10)->timestamp,
    ]);
    $endpoint = '/api/commercial/v1/iq/account-activation/emails';
    $this->postJson($endpoint)->assertForbidden();
    $this->withToken($token)->postJson($endpoint)->assertForbidden();
    DB::table('iq_installations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $user->tenant_id, 'installation_uuid' => $installation,
        'site_url' => $url, 'site_digest' => hash('sha256', $url), 'environment' => 'production',
        'public_key' => str_repeat('a', 64), 'access_digest' => str_repeat('b', 64),
        'refresh_digest' => str_repeat('c', 64), 'access_expires_at' => now()->addMinutes(15)->timestamp,
        'refresh_expires_at' => now()->addDays(90)->timestamp,
    ]);
    $message = 'activation:' . $user->id;
    app(\App\Actions\Auth\DeliverIqWebsiteAccountEmails::class)->record($user, $installation, $url);
    DB::table('iq_website_account_emails')->where('deduplication_key', $message)
        ->update(['requested_at' => now()->subMinutes(2), 'sent_at' => now()->subMinutes(2)]);
    $this->postJson($endpoint, ['email' => 'another@example.test'])->assertUnprocessable();
    $this->postJson($endpoint)->assertAccepted()->assertJsonPath('requested', true);
    $this->postJson($endpoint)->assertAccepted();
    $this->assertDatabaseHas('iq_website_account_emails', ['deduplication_key' => $message, 'revision' => 2, 'sent_at' => null]);
    DB::table('iq_website_account_emails')->where('deduplication_key', $message)->update(['sent_at' => now()]);
    $this->postJson($endpoint)->assertTooManyRequests()->assertHeader('Retry-After');
    $user->update(['website_activation_pending' => false]);
    $this->postJson($endpoint)->assertConflict();
    DB::table('iq_human_sessions')->where('challenge_id', $session)->update(['revoked_at' => now()->timestamp]);
    $this->postJson($endpoint)->assertForbidden();
});

it('renders signed activation URLs intact in plain-text mail', function (): void {
    $url = 'https://foomake.com/account/activation/example/1?expires=9876&signature=example';
    $text = view('emails.iq-website-account-text', [
        'activation' => true, 'website' => 'https://store.example.test/', 'email' => 'test@example.test',
        'actionUrl' => $url, 'supportUrl' => 'https://foomake.com/',
    ])->render();
    expect($text)->toContain($url)->not->toContain('&amp;signature=');
});
