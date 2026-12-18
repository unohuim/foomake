<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use App\Notifications\IqAgencyApproval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

it('lets the verified agency administrator establish management and register clients with immutable email approval', function (): void {
    $this->freezeTime();
    Notification::fake();
    $admin = User::factory()->create();
    $outsider = User::factory()->create();
    $role = Role::firstOrCreate(['name' => 'admin']);
    $admin->roles()->attach($role);
    $outsider->roles()->attach($role);
    DB::table('tenants')->whereIn('id', [$admin->tenant_id, $outsider->tenant_id])->update(['iq_agency_enabled' => true]);
    $site = (string) Str::uuid();
    $clientSite = (string) Str::uuid();
    $client = (string) Str::uuid();
    $now = now()->timestamp;
    DB::table('iq_agency_clients')->insert(['id' => $client, 'tenant_id' => $admin->tenant_id, 'name' => 'Original client']);
    foreach ([$site => null, $clientSite => $client] as $id => $label) {
        DB::table('iq_installations')->insert(['id' => $id, 'tenant_id' => $admin->tenant_id, 'installation_uuid' => (string) Str::uuid(),
            'site_url' => 'https://' . $id . '.example.test/', 'site_digest' => hash('sha256', $id), 'environment' => 'production',
            'public_key' => str_repeat('x', 44), 'access_digest' => hash('sha256', 'access' . $id), 'access_expires_at' => $now + 900,
            'refresh_digest' => hash('sha256', 'refresh' . $id), 'refresh_expires_at' => $now + 900, 'connection_revision' => 2,
            'agency_client_id' => $label]);
    }
    $setup = '/iq/agency';
    $this->actingAs($admin)->post($setup . '/approvals', ['action' => 'trust_site', 'site_id' => $clientSite])->assertForbidden();
    $this->post($setup . '/approvals', ['action' => 'trust_site', 'site_id' => $site])->assertRedirect($setup);
    $link = '';
    Notification::assertSentTo($admin, IqAgencyApproval::class, function (IqAgencyApproval $mail) use (&$link): bool {
        $link = $mail->url;

        return true;
    });
    $this->actingAs($outsider)->post($link)->assertForbidden();
    $this->actingAs($admin)->get($link)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Iq/AgencyManagement')->where('review.action', 'trust_site'));
    $this->assertDatabaseHas('iq_installations', ['id' => $site, 'agency_management_revision' => null]);
    $this->post($link, ['site_id' => $clientSite])->assertUnprocessable();
    $this->post($link)->assertRedirect($setup);
    $this->post($link)->assertRedirect($setup);
    $this->assertDatabaseHas('iq_installations', ['id' => $site, 'agency_management_revision' => 2]);
    $this->assertDatabaseHas('iq_installations', ['id' => $clientSite, 'agency_management_revision' => null]);
    $this->post($setup . '/approvals', ['action' => 'create_client', 'name' => 'Cedar Workshop'])->assertRedirect($setup);
    $link = Notification::sent($admin, IqAgencyApproval::class)->last()->url;
    $this->get($link)->assertOk()->assertSee('Cedar Workshop');
    $this->assertDatabaseMissing('iq_agency_clients', ['tenant_id' => $admin->tenant_id, 'name' => 'Cedar Workshop']);
    $this->post($link)->assertRedirect($setup);
    $this->post($link)->assertRedirect($setup);
    $this->assertDatabaseCount('iq_agency_clients', 2);
    $this->assertDatabaseHas('iq_agency_clients', ['tenant_id' => $admin->tenant_id, 'name' => 'Cedar Workshop']);
    $this->post($setup . '/approvals', ['action' => 'rename_client', 'client_id' => $client, 'name' => 'Renamed Studio'])
        ->assertRedirect($setup);
    $rename = Notification::sent($admin, IqAgencyApproval::class)->last()->url;
    $this->post($rename)->assertRedirect($setup);
    $this->assertDatabaseHas('iq_agency_clients', ['id' => $client, 'name' => 'Renamed Studio']);
    $this->post($setup . '/approvals', ['action' => 'trust_site', 'site_id' => $site])->assertRedirect($setup);
    $stale = Notification::sent($admin, IqAgencyApproval::class)->last()->url;
    DB::table('iq_installations')->where('id', $site)->update(['connection_revision' => 3]);
    $this->post($stale)->assertConflict();
    $this->assertDatabaseHas('iq_installations', ['id' => $site, 'agency_management_revision' => 2, 'connection_revision' => 3]);
});
