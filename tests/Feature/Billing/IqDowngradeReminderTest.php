<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use App\Notifications\IqDowngradeReminder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

it('queues each downgrade reminder once and renders the current affected website only to the verified merchant', function (): void {
    $this->freezeTime();
    Notification::fake();
    $owner = User::factory()->create();
    $owner->roles()->attach(Role::firstOrCreate(['name' => 'admin']));
    $foreign = User::factory()->create();
    $agreement = (string) Str::uuid();
    $change = (string) Str::uuid();
    $now = now()->timestamp;
    $effective = $now + 6 * 86400;
    $sites = [];
    foreach (['keep', 'release'] as $rank => $name) {
        $id = (string) Str::uuid();
        DB::table('iq_installations')->insert([
            'id' => $id, 'tenant_id' => $owner->tenant_id, 'installation_uuid' => (string) Str::uuid(),
            'site_url' => "https://$name.example.test/", 'environment' => 'production', 'public_key' => str_repeat('x', 44),
            'site_digest' => hash('sha256', $name), 'access_digest' => hash('sha256', "access:$id"),
            'refresh_digest' => hash('sha256', "refresh:$id"), 'access_expires_at' => $now + 900, 'refresh_expires_at' => $now + 900,
        ]);
        $sites[$name] = $id;
    }
    DB::table('commercial_billing_agreements')->insert([
        'id' => $agreement, 'tenant_id' => $owner->tenant_id, 'product_id' => 'foomake-referrals-pro', 'price_id' => 'price_confirmed',
        'currency' => 'cad', 'interval' => 'month', 'quantity' => 2, 'paid_through' => $effective,
    ]);
    foreach (array_values($sites) as $index => $id) {
        DB::table('iq_commercial_allocations')->insert([
            'agreement_id' => $agreement, 'installation_id' => $id, 'issued_at' => $now, 'priority_position' => $index,
        ]);
    }
    DB::table('iq_billing_changes')->insert([
        'id' => $change, 'agreement_id' => $agreement, 'tenant_id' => $owner->tenant_id, 'user_id' => $owner->id,
        'installation_id' => $sites['keep'], 'connection_revision' => 0, 'request_digest' => hash('sha256', $change),
        'input_digest' => hash('sha256', 'reminder'), 'confirmation_digest' => hash('sha256', 'confirmed notice'),
        'state' => 'scheduled', 'effective_at' => $effective, 'expires_at' => $now + 600, 'proration_at' => $now,
        'terms' => json_encode(['scheduled' => true, 'quantity' => 1, 'prior_end' => $effective], JSON_THROW_ON_ERROR),
        'financials' => '{}',
    ]);

    $this->artisan('billing:remind-commercial-downgrades')->assertSuccessful();
    $this->artisan('billing:remind-commercial-downgrades')->assertSuccessful();
    Notification::assertSentToTimes($owner, IqDowngradeReminder::class, 1);
    Notification::assertNotSentTo($foreign, IqDowngradeReminder::class);
    $notice = Notification::sent($owner, IqDowngradeReminder::class)->first();
    expect($notice->shouldSend($owner, 'mail'))->toBeTrue()
        ->and($notice->shouldSend($foreign, 'mail'))->toBeFalse();
    expect(implode(' ', $notice->toMail($owner)->introLines))->toContain('https://release.example.test/')
        ->not->toContain('https://keep.example.test/');
    DB::table('iq_commercial_allocations')->where('installation_id', $sites['release'])->update(['priority_position' => 0, 'issued_at' => $now - 1]);
    expect(implode(' ', $notice->toMail($owner)->introLines))->toContain('https://keep.example.test/');
    $this->travel(5)->days();
    $this->artisan('billing:remind-commercial-downgrades')->assertSuccessful();
    Notification::assertSentToTimes($owner, IqDowngradeReminder::class, 2);
    $this->travel(1)->days();
    expect($notice->shouldSend($owner, 'mail'))->toBeFalse();
});
