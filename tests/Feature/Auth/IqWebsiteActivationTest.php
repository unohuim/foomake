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
