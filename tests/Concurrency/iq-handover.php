<?php

declare(strict_types=1);

use App\Http\Controllers\IqHandoverController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'Concurrency qualification failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
});
if (!app()->environment('testing') || DB::getDriverName() !== 'mysql'
    || !preg_match('/^iq_handover_test_[0-9]+$/D', DB::getDatabaseName())) {
    throw new RuntimeException('Requires a disposable migrated MySQL IQ handover test database.');
}
Notification::fake();
require_once dirname(__DIR__) . '/Support/iq-handover-scenario.php';

/** Exercise normal routing and action-scoped grants with distinct HTTP requests. */
function postHandover(string $route, array $body, array $headers): array
{
    $request = Request::create($route, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        json_encode($body, JSON_THROW_ON_ERROR));
    $request->headers->add($headers);
    $response = app(Illuminate\Contracts\Http\Kernel::class)->handle($request);

    return [$response->getStatusCode(), json_decode($response->getContent(), true)];
}

if (($argv[1] ?? '') === 'accept') {
    [$proof, $grant] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    [$status, $data] = postHandover('/api/commercial/v1/handover/accept', $proof, $grant);
    echo json_encode([$status, $data['code'] ?? null, $data['ownership_established'] ?? false]), PHP_EOL;
    exit;
}

[
        'now' => $now,
        'agency' => $agency,
        'recipient' => $recipient,
        'client' => $client,
        'install' => $install,
        'management' => $management,
        'site' => $site,
        'agreementId' => $agreementId,
        'grant' => $grant,
        'path' => $path,
        'input' => $input,
    ] = iqHandoverScenario();
$seats = DB::table('iq_commercial_allocations');
$bills = DB::table('commercial_billing_agreements');
$peerSite = $install('second-source', $client);
$extra = (string) Str::uuid();
$base = ['price_id' => 'price_race', 'currency' => 'cad', 'interval' => 'month', 'quantity' => 1, 'paid_through' => $now + 86400];
$bills->insert(array_replace($base, ['id' => $extra, 'product_id' => 'second-pro', 'quantity' => 2,
    'tenant_id' => $agency->tenant_id, 'stripe_subscription_id' => 'sub_extra']));
(clone $bills)->where('id', $agreementId)->update(['quantity' => 2]);
foreach (['foomake-referrals-pro', 'second-pro'] as $slug) {
    $bills->insert($base + ['id' => (string) Str::uuid(), 'product_id' => $slug, 'tenant_id' => $recipient->tenant_id,
        'stripe_subscription_id' => 'sub_dest_' . $slug]);
}
$workers = [];
foreach ([$site, $peerSite] as $index => $source) {
    if ($index) {
        $seats->insert(['agreement_id' => $agreementId, 'installation_id' => $source['id'], 'issued_at' => $now, 'assignment_revision' => 6]);
    }
    $seats->insert(['agreement_id' => $extra, 'installation_id' => $source['id'], 'issued_at' => $now, 'assignment_revision' => 4]);
    $input['handover_policy'] = 'atomic_acceptance';
    $input['site_id'] = $source['id'];
    $input['product_ids'] = ['foomake-referrals', 'second-pro'];
    $input['expected_assignment_revisions']['second-pro'] = 4;
    [$status, $invite] = postHandover($path, $input, $grant($agency, $management, 'createHandover', $source['id']));
    if ($status !== 201) {
        throw new RuntimeException('Failed to create the race fixture: ' . $status);
    }
    $worker = new Process([PHP_BINARY, __FILE__, 'accept']);
    $worker->setInput(json_encode([['invitation_token' => IqHandoverController::invitationToken($invite['id'])],
        $grant($recipient, $source, 'acceptHandover', $invite['id'])], JSON_THROW_ON_ERROR));
    $workers[] = $worker;
}
DB::transaction(function () use ($recipient, $workers): void {
    DB::table('tenants')->where('id', $recipient->tenant_id)->lockForUpdate()->firstOrFail();
    foreach ($workers as $worker) {
        $worker->start();
    }
    $deadline = microtime(true) + 12;
    do {
        $blocked = DB::selectOne('SELECT COUNT(DISTINCT w.REQUESTING_THREAD_ID) AS total
            FROM performance_schema.data_lock_waits w JOIN performance_schema.threads t
            ON t.THREAD_ID = w.BLOCKING_THREAD_ID WHERE t.PROCESSLIST_ID = CONNECTION_ID()');
        if ((int) $blocked->total === 2) {
            return;
        }
        usleep(20000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Both independent requests must reach the InnoDB capacity lock.');
});
$results = [];
foreach ($workers as $worker) {
    if ($worker->wait() !== 0) {
        throw new RuntimeException('Concurrent HTTP worker failed.');
    }
    $lines = explode("\n", trim($worker->getOutput()));
    $results[] = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
}
sort($results);
if ($results !== [[202, null, true], [409, 'production_capacity_required', false]]) {
    throw new RuntimeException('Unexpected concurrent acceptance results: ' . json_encode($results));
}
foreach ([$site, $peerSite] as $source) {
    $owner = DB::table('iq_installations')->where('id', $source['id'])->firstOrFail();
    $active = DB::table('iq_commercial_allocations as slot')->join('commercial_billing_agreements as a', 'slot.agreement_id', '=', 'a.id')
        ->where('slot.installation_id', $source['id'])->whereNull('slot.deactivated_at')->pluck('a.tenant_id');
    if ($active->count() !== 2 || $active->unique()->count() !== 1 || (int) $active->first() !== (int) $owner->tenant_id
        || (($owner->revoked_at !== null) !== ((int) $owner->tenant_id === (int) $recipient->tenant_id))) {
        throw new RuntimeException('Ownership, assignments or installation revocation differed after the race.');
    }
}
echo "Two concurrent HTTP accepts, one complete two-product transfer, one capacity conflict. Both websites retained consistent assignments and credentials.\n";
