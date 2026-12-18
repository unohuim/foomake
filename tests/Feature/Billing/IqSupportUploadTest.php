<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Http\Controllers\IqSupportUploadController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

it('quarantines exact site-scoped image bytes behind a write-only expiring upload grant', function (): void {
    $this->freezeTime();
    config(['app.url' => 'https://foomake.com']);
    Storage::fake('commercial-private');
    $site = (string) Str::uuid();
    $access = bin2hex(random_bytes(32));
    DB::table('iq_installations')->insert([
        'id' => $site, 'tenant_id' => Tenant::factory()->create()->id, 'installation_uuid' => (string) Str::uuid(),
        'site_url' => 'https://store.example.test/', 'site_digest' => hash('sha256', $site),
        'environment' => 'production', 'public_key' => str_repeat('x', 44), 'access_digest' => hash('sha256', $access),
        'access_expires_at' => now()->timestamp + 900, 'refresh_digest' => hash('sha256', 'refresh'),
        'refresh_expires_at' => now()->timestamp + 900,
    ]);
    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jBz8AAAAASUVORK5CYII=');
    $metadata = ['filename' => 'screenshot.png', 'media_type' => 'image/png', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    $header = ['Idempotency-Key' => (string) Str::uuid()];
    $path = '/api/commercial/v1/support/uploads';
    $this->postJson($path, $metadata, $header)->assertForbidden();
    $grant = $this->withToken($access)->postJson($path, $metadata, $header)->assertCreated()->json();
    $this->postJson($path, $metadata, $header)->assertCreated()->assertExactJson($grant);
    $this->postJson($path, [...$metadata, 'sha256' => str_repeat('e', 64)], $header)->assertConflict();
    $url = substr($grant['upload_url'], strlen('https://foomake.com'));
    $push = fn ($target, $body) => $this->call('PUT', $target, [], [], [], ['CONTENT_TYPE' => 'image/png'], $body);
    $push($url . '0', $bytes)->assertNotFound();
    $push($url, strrev($bytes))->assertUnprocessable();
    $push($url, $bytes)->assertNoContent();
    $push($url, $bytes)->assertNoContent();
    $this->get($url)->assertMethodNotAllowed();
    $file = 'iq-support/quarantine/' . $grant['id'];
    expect(Storage::disk('commercial-private')->get($file))->toBe($bytes);
    $this->assertDatabaseHas('iq_support_uploads', ['id' => $grant['id'], 'installation_id' => $site, 'state' => 'quarantined']);
    config(['services.iq.sandbox_support_retention' => 600]);
    $submit = '/api/commercial/v1/support/submissions';
    $form = ['product_id' => 'foomake-referrals', 'site_id' => $site, 'subject' => 'Test issue',
        'description' => 'Synthetic screenshot evidence', 'attachment_ids' => [$grant['id']]];
    $submissionKey = ['Idempotency-Key' => (string) Str::uuid()];
    $this->postJson($submit, $form, $submissionKey)->assertConflict();
    config(['services.iq.sandbox_support_scan' => true]);
    Process::fake(['*' => Process::sequence()->push(Process::result(exitCode: 2))->push(Process::result(exitCode: 0))]);
    IqSupportUploadController::scanQuarantine();
    $this->assertDatabaseHas('iq_support_uploads', ['id' => $grant['id'], 'state' => 'quarantined']);
    IqSupportUploadController::scanQuarantine();
    $this->assertDatabaseHas('iq_support_uploads', ['id' => $grant['id'], 'state' => 'scanned']);
    $this->postJson($submit, [...$form, 'site_id' => (string) Str::uuid()], $submissionKey)->assertForbidden();
    $receipt = $this->postJson($submit, $form, $submissionKey)->assertCreated()->assertJsonPath('status', 'received')->json();
    $this->postJson($submit, $form, $submissionKey)->assertCreated()->assertExactJson($receipt);
    $this->postJson($submit, $form, ['Idempotency-Key' => (string) Str::uuid()])->assertConflict();
    DB::table('iq_installations')->where('id', $site)->increment('connection_revision');
    $push($url, $bytes)->assertNotFound();
    $next = $this->postJson($path, $metadata, ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('upload_url');
    $this->travel(5)->minutes();
    $push(substr($next, strlen('https://foomake.com')), $bytes)->assertNotFound();
    IqSupportUploadController::purgeExpired();
    Storage::disk('commercial-private')->assertExists($file);
    $merchant = \App\Models\User::factory()->create();
    $publisher = \App\Models\User::factory()->create();
    $publisher->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'super-admin']));
    $close = '/admin/iq-commercial/support/submissions/' . $receipt['id'] . '/close';
    $reviewAttachment = '/admin/iq-commercial/support/attachments/' . $grant['id'] . '/retain';
    $this->actingAs($merchant)->postJson($close)->assertForbidden();
    $this->actingAs($publisher)->postJson($reviewAttachment, ['reason' => 'Reproducing the private support issue'])->assertNoContent();
    $closedAt = now()->timestamp;
    $this->postJson($close)->assertOk()->assertJsonPath('status', 'reviewed');
    $this->travel(1)->day();
    $this->postJson($close)->assertOk();
    $this->assertDatabaseHas('iq_support_submissions', ['id' => $receipt['id'], 'closed_at' => $closedAt, 'closed_by' => $publisher->id]);
    $this->postJson($reviewAttachment, ['reason' => 'Cannot extend a closed case'])->assertConflict();
    $this->travel(30)->days();
    IqSupportUploadController::purgeExpired();
    Storage::disk('commercial-private')->assertMissing($file);
    $this->assertDatabaseCount('iq_support_uploads', 0);
    $this->assertDatabaseCount('iq_support_submissions', 1);
    $this->travel(12)->months();
    IqSupportUploadController::purgeExpired();
    $this->assertDatabaseCount('iq_support_submissions', 0);
});

it('restricts support review and private attachment retrieval to the authorizing publisher operator', function (): void {
    $this->freezeTime();
    config(['app.url' => 'https://foomake.com']);
    Storage::fake('commercial-private');
    $tenant = Tenant::factory()->create();
    $merchant = \App\Models\User::factory()->create(['tenant_id' => $tenant->id]);
    $publisher = \App\Models\User::factory()->create();
    $otherPublisher = \App\Models\User::factory()->create();
    $role = \App\Models\Role::firstOrCreate(['name' => 'super-admin']);
    $publisher->roles()->attach($role);
    $otherPublisher->roles()->attach($role);
    $site = (string) Str::uuid();
    $submission = (string) Str::uuid();
    $attachment = (string) Str::uuid();
    $bytes = 'scanned screenshot fixture';
    DB::table('iq_installations')->insert([
        'id' => $site, 'tenant_id' => $tenant->id, 'installation_uuid' => (string) Str::uuid(),
        'site_url' => 'https://store.example.test/', 'site_digest' => hash('sha256', $site),
        'environment' => 'production', 'public_key' => str_repeat('x', 44),
        'access_digest' => hash('sha256', 'support-review-access'), 'access_expires_at' => now()->timestamp + 900,
        'refresh_digest' => hash('sha256', 'support-review-refresh'), 'refresh_expires_at' => now()->timestamp + 900,
    ]);
    DB::table('iq_support_submissions')->insert([
        'id' => $submission, 'installation_id' => $site, 'tenant_id' => $tenant->id, 'product_id' => 'foomake-referrals',
        'subject' => 'Test subject', 'description' => 'Private case description', 'request_digest' => hash('sha256', 'request'),
        'input_digest' => hash('sha256', 'input'), 'received_at' => now()->timestamp, 'retain_until' => now()->timestamp + 120,
    ]);
    DB::table('iq_support_uploads')->insert([
        'id' => $attachment, 'installation_id' => $site, 'connection_revision' => 1,
        'media_type' => 'image/png', 'size' => strlen($bytes),
        'sha256' => hash('sha256', $bytes), 'request_digest' => hash('sha256', 'key'), 'state' => 'attached',
        'submission_id' => $submission, 'retain_until' => now()->timestamp + 120, 'expires_at' => now()->timestamp + 60,
    ]);
    $file = 'iq-support/quarantine/' . $attachment;
    Storage::disk('commercial-private')->put($file, $bytes);
    $cases = '/api/commercial/v1/admin/support/submissions';
    $grant = '/api/commercial/v1/admin/support/attachments/' . $attachment;
    $this->getJson($cases)->assertUnauthorized();
    $this->actingAs($merchant)->getJson($cases)->assertForbidden();
    $this->getJson($grant)->assertForbidden();
    $this->actingAs($publisher)->getJson($cases)->assertOk()->assertJsonPath('items.0.id', $submission)
        ->assertJsonMissing(['description' => 'Private case description']);
    $this->getJson($cases . '/' . $submission)->assertOk()->assertJsonPath('attachment_ids.0', $attachment);
    $url = $this->getJson($grant)->assertOk()->assertJsonPath('delivery', 'private_attachment')->json('url');
    $this->actingAs($otherPublisher)->get($url)->assertForbidden();
    $this->actingAs($publisher)->get($url)->assertOk()->assertDownload('support-screenshot.png')->assertContent($bytes)
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    Storage::disk('commercial-private')->put($file, 'altered bytes');
    $this->get($url)->assertNotFound();
    $remove = '/admin/iq-commercial/support/attachments/' . $attachment;
    $this->actingAs($merchant)->deleteJson($remove)->assertForbidden();
    $this->actingAs($publisher)->deleteJson($remove)->assertNoContent();
    Storage::disk('commercial-private')->assertMissing($file);
    $this->getJson($grant)->assertNotFound();
    $this->travel(120)->seconds();
    $this->getJson($cases . '/' . $submission)->assertNotFound();
    $this->getJson($grant)->assertNotFound();
    $this->get($url)->assertNotFound();
    $this->travel(1)->seconds();
    $this->get($url)->assertForbidden();
});

it('sends one private support confirmation to the verified browser submitter only', function (): void {
    $this->freezeTime();
    config(['services.iq.sandbox_support_retention' => 600]);
    \Illuminate\Support\Facades\Notification::fake();
    $merchant = \App\Models\User::factory()->create();
    $foreign = \App\Models\User::factory()->create();
    $site = (string) Str::uuid();
    $device = bin2hex(random_bytes(32));
    DB::table('iq_installations')->insert([
        'id' => $site, 'tenant_id' => $merchant->tenant_id, 'installation_uuid' => (string) Str::uuid(),
        'site_url' => 'https://verified-support.example.test/', 'site_digest' => hash('sha256', $site),
        'environment' => 'development', 'public_key' => str_repeat('x', 44), 'access_digest' => hash('sha256', $device),
        'access_expires_at' => now()->timestamp + 900, 'refresh_digest' => hash('sha256', 'support-confirmation-fixture'),
        'refresh_expires_at' => now()->timestamp + 900,
    ]);
    $endpoint = '/api/commercial/v1/support/submissions';
    $key = ['Idempotency-Key' => 'verified-support-confirmation'];
    $form = ['site_id' => $site, 'product_id' => 'foomake-iq', 'subject' => 'Private issue', 'description' => 'Private details'];
    $this->actingAs($foreign)->postJson($endpoint, $form, $key)->assertForbidden();
    $this->actingAs($merchant)->withToken($device)->postJson($endpoint, [...$form, 'verified_submitter_email' => $merchant->email], $key)
        ->assertForbidden();
    $this->flushHeaders()->postJson($endpoint, [...$form, 'verified_submitter_email' => $foreign->email], $key)->assertForbidden();
    $case = $this->postJson($endpoint, $form, $key)->assertCreated()->json();
    $this->postJson($endpoint, $form, $key)->assertCreated()->assertExactJson($case);
    \Illuminate\Support\Facades\Notification::assertSentToTimes($merchant, \App\Notifications\IqSupportConfirmation::class, 1);
    \Illuminate\Support\Facades\Notification::assertNotSentTo($foreign, \App\Notifications\IqSupportConfirmation::class);
    $message = \Illuminate\Support\Facades\Notification::sent($merchant, \App\Notifications\IqSupportConfirmation::class)->sole();
    expect($message->shouldSend($merchant, 'mail'))->toBeTrue()
        ->and(implode(' ', $message->toMail($merchant)->introLines))->not->toContain('Private details');
    DB::table('iq_support_submissions')->where('id', $case['id'])->update(['retain_until' => now()->timestamp]);
    expect($message->shouldSend($merchant, 'mail'))->toBeFalse();
});
