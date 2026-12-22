<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Billing\IqDeclaredSite;
use App\Support\Billing\IqHumanSession;
use App\Support\Billing\CommercialStripeBilling;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Serve an operator-approved Referrals Pro archive during the isolated Stripe sandbox rehearsal. */
final class IqSandboxArchiveController extends Controller
{
    /** Expose only public release metadata to the authorized installation context. */
    public function index(Request $request): JsonResponse
    {
        if (! $this->entitledSite(IqHumanSession::administrator($request))) {
            return $this->problem('forbidden', 403);
        }
        $channel = $request->query('channel', 'stable');
        if ($request->query('product_id') !== 'foomake-referrals' || ! in_array($channel, ['stable', 'beta', 'development'], true)) {
            return $this->json(['items' => []]);
        }
        $published = $this->publishedRelease(channel: $channel);
        if ($published) {
            return $this->json(['items' => [IqPublisherReleaseController::descriptor($published)]]);
        }
        $archive = $channel === 'stable' ? $this->archive() : null;
        if (! $archive) {
            return $this->json(['items' => []]);
        }

        return $this->json(['items' => [[
            'id' => $archive['id'], 'product_id' => 'foomake-referrals', 'slug' => 'foomake-referrals-pro',
            'version' => $archive['version'], 'status' => 'published', 'origin' => 'private', 'channels' => ['stable'],
            'compatibility' => $archive['compatibility'], 'size' => $archive['size'], 'sha256' => $archive['sha256'],
            'changelog' => $archive['changelog'],
        ]]]);
    }

    /** Authorize a temporary browser attachment with the current human and site scope. */
    public function authorizeDownload(Request $request, string $releaseId): JsonResponse
    {
        $human = IqHumanSession::administrator($request);
        $site = $this->entitledSite($human);
        if (! $site) {
            return $this->problem('forbidden', 403);
        }
        $archive = $this->archive($releaseId);
        $idempotency = $request->header('Idempotency-Key');
        if (! $archive || $archive['id'] !== $releaseId || ! is_string($idempotency)
            || ! preg_match('/^[!-~]{16,128}$/D', $idempotency) || $request->filled('continuation_id')) {
            return $this->problem('release_unavailable', 409);
        }
        $key = (string) config('app.key');
        abort_if($key === '', 503);
        $token = hash_hmac('sha256', 'iq-archive:' . $human->challenge_id . ':' . $idempotency, $key);
        $digest = hash('sha256', $token);
        DB::table('iq_sandbox_archive_grants')->insertOrIgnore([
            'digest' => $digest, 'human_id' => $human->challenge_id, 'installation_id' => $site->id,
            'connection_revision' => $site->connection_revision, 'release_id' => $releaseId,
            'artifact_sha256' => $archive['sha256'],
            'expires_at' => min(now()->timestamp + 300, (int) $human->expires_at, (int) $site->paid_through),
        ]);
        $grant = DB::table('iq_sandbox_archive_grants')->where('digest', $digest)->firstOrFail();
        if (! $this->matches($grant, $site, $archive)) {
            return $this->problem('grant_stale', 409);
        }

        return $this->json([
            'url' => rtrim((string) config('app.url'), '/') . route('commercial.archive.deliver', ['grant' => $token], absolute: false),
            'expires_at' => Carbon::createFromTimestampUTC((int) $grant->expires_at)->toIso8601String(),
            'delivery' => 'browser_attachment', 'artifact_sha256' => $archive['sha256'],
        ], 201);
    }

    /** Issue a compatible forward release from the installation's authorized channel. */
    public function manifest(Request $request, IqPublisherTrustController $trust): JsonResponse
    {
        $bearer = $request->bearerToken();
        $site = $this->archiveAvailable() && is_string($bearer) && preg_match('/^[a-f0-9]{64}$/D', $bearer)
            ? $this->paidAssignment()->where('site.access_digest', hash('sha256', $bearer))
                ->where('site.access_expires_at', '>', now()->timestamp)->first($this->assignmentColumns()) : null;
        if (! $site) {
            return $this->problem('forbidden', 403);
        }
        $versionRule = ['required', 'string', 'max:32', 'regex:/^\d+(?:\.\d+){1,3}$/D'];
        $input = $request->validate([
            'product_id' => ['required', 'in:foomake-referrals'],
            'installed_version' => $versionRule,
            'compatibility' => ['required', 'array:php,wp,wc,free,iq'],
            'compatibility.php' => $versionRule, 'compatibility.wp' => $versionRule,
            'compatibility.wc' => $versionRule, 'compatibility.free' => $versionRule,
            'compatibility.iq' => ['sometimes', 'string', 'max:32', 'regex:/^\d+(?:\.\d+){1,3}$/D'],
            'supported_manifest_versions' => ['required', 'array', 'max:16'],
            'supported_manifest_versions.*' => ['string', 'max:128'],
            'trigger' => ['sometimes', 'required', 'in:manual,automatic'],
        ]);
        $policy = IqSiteUpdatePolicyController::current($site->id, $input['product_id']);
        $release = $this->publishedRelease(channel: $policy['channel']);
        if (! $release || version_compare($release->version, $input['installed_version'], '<=')) {
            return $this->json(['status' => 'current']);
        }
        if (! isset($input['trigger']) && $policy['revision'] !== 0) {
            return $this->json(['status' => 'blocked', 'reason_code' => 'update_client_required']);
        }
        $trigger = $input['trigger'] ?? 'manual';
        $now = now()->timestamp;
        $windowEnd = $trigger === 'automatic' ? IqSiteUpdatePolicyController::automaticDeadline($policy, $now) : $now + 300;
        if ($windowEnd === null) {
            $reason = $policy['policy'] === 'manual' ? 'manual_approval_required' : 'outside_maintenance_window';

            return $this->json(['status' => 'blocked', 'reason_code' => $reason]);
        }
        $metadata = IqPublisherReleaseController::descriptor($release);
        foreach ($metadata['compatibility'] as $field => $minimum) {
            if (! isset($input['compatibility'][$field]) || version_compare($input['compatibility'][$field], $minimum, '<')) {
                return $this->json(['status' => 'blocked', 'reason_code' => 'incompatible']);
            }
        }
        $requestKey = $request->header('Idempotency-Key');
        if (! is_string($requestKey) || ! preg_match('/^[!-~]{16,128}$/D', $requestKey)) {
            return $this->problem('invalid_request', 422);
        }
        if (! in_array('legacy_ed25519', $input['supported_manifest_versions'], true)) {
            return $this->json(['status' => 'blocked', 'reason_code' => 'release_signer_unavailable']);
        }
        $online = null;
        $pair = null;
        if (CommercialStripeBilling::liveMode()) {
            $online = $trust->productionKey('release');
            if ($online === null) {
                return $this->json(['status' => 'blocked', 'reason_code' => 'release_signer_unavailable']);
            }
        } else {
            $pair = $this->sandboxReleaseKey();
            if ($pair === null) {
                return $this->json(['status' => 'blocked', 'reason_code' => 'release_signer_unavailable']);
            }
        }
        try {
            $fingerprint = $online['fingerprint'] ?? hash('sha256', sodium_crypto_sign_publickey($pair));
            $keyEnd = $online['deadline'] ?? $trust->signingKeyDeadline('release', $fingerprint, issue: true);
            if ($keyEnd === null) {
                return $this->json(['status' => 'blocked', 'reason_code' => 'release_signer_unavailable']);
            }
            $appKey = (string) config('app.key');
            abort_if($appKey === '', 503);
            $token = hash_hmac('sha256', 'iq-update:' . $site->id . ':' . $site->connection_revision . ':' . $requestKey, $appKey);
            $digest = hash('sha256', $token);
            DB::table('iq_private_update_grants')->insertOrIgnore([
                'digest' => $digest, 'installation_id' => $site->id, 'connection_revision' => $site->connection_revision,
                'release_id' => $release->id, 'key_fingerprint' => $fingerprint,
                'policy_revision' => $policy['revision'], 'channel' => $policy['channel'],
                'trigger' => $trigger, 'expires_at' => min($windowEnd, (int) $site->paid_through, $keyEnd),
            ]);
            $grant = DB::table('iq_private_update_grants')->where('digest', $digest)->firstOrFail();
            if ($grant->release_id !== $release->id || $grant->key_fingerprint !== $fingerprint
                || (int) $grant->policy_revision !== $policy['revision'] || $grant->channel !== $policy['channel']
                || $grant->trigger !== $trigger || (int) $grant->expires_at > $windowEnd
                || (int) $grant->expires_at <= now()->timestamp || (int) $grant->expires_at > $keyEnd) {
                return $this->problem('grant_stale', 409);
            }
            $payload = base64_encode(json_encode([
                'slug' => $metadata['slug'], 'version' => $metadata['version'], 'expires' => (int) $grant->expires_at,
                'size' => $metadata['size'], 'sha256' => $metadata['sha256'],
                'url' => rtrim((string) config('app.url'), '/') . route('commercial.archive.deliver', ['grant' => $token], absolute: false),
            ] + (isset($input['trigger']) ? ['trigger' => $trigger] : []) + $metadata['compatibility'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            if ($online !== null) {
                $signature = $trust->productionSignature($online, $payload);
                if ($signature === null) {
                    return $this->json(['status' => 'blocked', 'reason_code' => 'release_signer_unavailable']);
                }
            } else {
                $secretKey = sodium_crypto_sign_secretkey($pair);
                try {
                    $signature = base64_encode(sodium_crypto_sign_detached($payload, $secretKey));
                } finally {
                    sodium_memzero($secretKey);
                }
            }

            return $this->json(['status' => 'available', 'format' => 'legacy_ed25519', 'envelope' => $payload . '.' . $signature]);
        } finally {
            if (is_string($pair)) {
                sodium_memzero($pair);
            }
        }
    }

    /** Keep disposable sandbox seeds out of the production signing path. */
    private function sandboxReleaseKey(): ?string
    {
        $seed = base64_decode((string) config('services.iq.sandbox_release_seed'), true);
        if (! function_exists('sodium_crypto_sign_seed_keypair') || ! is_string($seed) || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            return null;
        }
        $entitlementSeed = base64_decode((string) config('services.iq.sandbox_receipt_seed'), true);
        try {
            return is_string($entitlementSeed) && hash_equals($entitlementSeed, $seed) ? null : sodium_crypto_sign_seed_keypair($seed);
        } finally {
            sodium_memzero($seed);
            if (is_string($entitlementSeed)) {
                sodium_memzero($entitlementSeed);
            }
        }
    }

    /** Deliver the exact approved bytes and revalidate the original scoped grant at use time. */
    public function deliver(string $grant, IqPublisherTrustController $trust): StreamedResponse
    {
        abort_unless($this->archiveAvailable(), 404);
        $digest = hash('sha256', $grant);
        $update = DB::table('iq_private_update_grants')->where('digest', $digest)->first();
        if ($update) {
            return $this->deliverUpdate($update, $trust);
        }
        $record = DB::table('iq_sandbox_archive_grants')->where('digest', $digest)->first();
        abort_unless($record && (int) $record->expires_at > now()->timestamp, 404);
        $archive = $this->archive($record->release_id);
        abort_unless($archive, 404);
        $human = IqHumanSession::activeAdministrator(DB::table('iq_human_sessions')->where('challenge_id', $record->human_id)->first());
        $site = $this->entitledSite($human);
        abort_unless($site && $this->matches($record, $site, $archive), 404);

        return $this->stream($archive);
    }

    /** Recheck the live installation, publisher channel and release-key status at delivery. */
    private function deliverUpdate(object $grant, IqPublisherTrustController $trust): StreamedResponse
    {
        abort_unless((int) $grant->expires_at > now()->timestamp
            && $trust->signingKeyDeadline('release', $grant->key_fingerprint, issue: false), 404);
        $site = $this->paidAssignment()->where('site.id', $grant->installation_id)
            ->where('site.connection_revision', $grant->connection_revision)->first($this->assignmentColumns());
        $release = $this->publishedRelease(id: $grant->release_id, channel: $grant->channel);
        abort_unless($site && $release, 404);
        $policy = IqSiteUpdatePolicyController::current($site->id, 'foomake-referrals');
        abort_unless($policy['revision'] === (int) $grant->policy_revision && $policy['channel'] === $grant->channel, 404);
        abort_if($grant->trigger === 'automatic' && ! IqSiteUpdatePolicyController::automaticDeadline($policy, now()->timestamp), 404);

        return $this->verifiedReleaseDownload($release);
    }

    /** Stream the verified bytes of an already authorized private release. */
    public function verifiedReleaseDownload(object $release): StreamedResponse
    {
        return $this->stream(IqPublisherReleaseController::descriptor($release) + [
            'path' => IqPublisherReleaseController::privateDisk()->path('iq-releases/' . $release->id . '.zip'),
        ]);
    }

    /** Stream an isolated, digest-verified snapshot of the approved ZIP. */
    private function stream(array $archive): StreamedResponse
    {
        $file = @fopen($archive['path'], 'rb');
        abort_unless(is_resource($file), 404);
        $verified = fopen('php://temp', 'w+b');
        if (! is_resource($verified)) {
            fclose($file);
            abort(503);
        }
        try {
            $stat = fstat($file);
            $digest = hash_init('sha256');
            $valid = $stat && $stat['size'] === $archive['size'] && fread($file, 4) === "PK\x03\x04" && rewind($file)
                && stream_copy_to_stream($file, $verified, $archive['size'] + 1) === $archive['size'] && rewind($verified)
                && hash_update_stream($digest, $verified) === $archive['size']
                && hash_equals($archive['sha256'], hash_final($digest)) && rewind($verified);
        } finally {
            fclose($file);
        }
        if (! $valid) {
            fclose($verified);
            abort(404);
        }

        return response()->streamDownload(static function () use ($verified): void {
            try {
                fpassthru($verified);
            } finally {
                fclose($verified);
            }
        }, 'foomake-referrals-pro-' . $archive['version'] . '.zip', [
            'Content-Type' => 'application/zip', 'Content-Length' => (string) $archive['size'],
            'Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Resolve a channel-listed publisher release or the existing isolated rehearsal artifact. */
    private function archive(?string $releaseId = null): ?array
    {
        if (! $this->archiveAvailable()) {
            return null;
        }
        if ($releaseId !== null) {
            $release = $this->publishedRelease(id: $releaseId);
            if ($release) {
                return IqPublisherReleaseController::descriptor($release) + [
                    'path' => IqPublisherReleaseController::privateDisk()->path('iq-releases/' . $release->id . '.zip'),
                ];
            }
        }

        if (! $this->sandbox()) {
            return null;
        }
        $archive = json_decode((string) config('services.iq.sandbox_archive'), true);
        if (! is_array($archive) || ! preg_match('/^[a-z0-9-]{1,128}$/D', $archive['id'] ?? '')
            || ! preg_match('/^\d+(?:\.\d+){1,3}$/D', $archive['version'] ?? '')
            || ! preg_match('/^[a-f0-9]{64}$/D', $archive['sha256'] ?? '')
            || ! is_int($archive['size'] ?? null) || $archive['size'] < 4 || $archive['size'] > 64 * 1024 * 1024
            || ! is_string($archive['changelog'] ?? null) || ! is_array($archive['compatibility'] ?? null)
            || ! isset($archive['compatibility']['php'], $archive['compatibility']['wp'], $archive['compatibility']['wc'])
            || ! is_string($archive['path'] ?? null) || ! str_starts_with($archive['path'], '/') || ! is_file($archive['path'])) {
            return null;
        }

        $path = realpath($archive['path']);
        $public = realpath(public_path());
        if ($path === false || $public === false || str_starts_with($path, $public . DIRECTORY_SEPARATOR)) {
            return null;
        }
        $archive['path'] = $path;

        return $archive;
    }

    /** Resolve only approved content still assigned to an eligible private channel. */
    private function publishedRelease(?string $id = null, ?string $channel = null): ?object
    {
        return DB::table('iq_publisher_releases as release')
            ->join('iq_publisher_channels as channel', 'channel.release_id', '=', 'release.id')
            ->where('release.product_id', 'foomake-referrals')->where('release.status', 'published')
            ->when($id !== null, fn ($query) => $query->where('release.id', $id))
            ->when($channel !== null, fn ($query) => $query->where('channel.channel', $channel))
            ->first(['release.*']);
    }

    /** Read only the paid assignment matching the human's current site and tenant. */
    private function entitledSite(?object $human): ?object
    {
        if (! $human || ! $this->archiveAvailable()) {
            return null;
        }
        $site = $this->paidAssignment()->where('site.tenant_id', $human->tenant_id)
            ->where('site.installation_uuid', $human->installation_uuid)->first($this->assignmentColumns());

        return $site && is_string($human->site_url) && IqDeclaredSite::canonical($human->site_url) === $site->site_url ? $site : null;
    }

    /** Require an unrevoked installation and an exact paid assignment within its own tenant. */
    private function paidAssignment(): \Illuminate\Database\Query\Builder
    {
        return DB::table('iq_installations as site')
            ->join('iq_commercial_allocations as allocation', 'allocation.installation_id', '=', 'site.id')
            ->whereNull('allocation.deactivated_at')
            ->join('commercial_billing_agreements as agreement', 'agreement.id', '=', 'allocation.agreement_id')
            ->whereColumn('agreement.tenant_id', 'site.tenant_id')->whereNull('site.revoked_at')
            ->where('agreement.product_id', 'foomake-referrals-pro')->where('agreement.paid_through', '>', now()->timestamp);
    }

    /** Select only the site and deadline fields required to issue delivery. */
    private function assignmentColumns(): array
    {
        return ['site.id', 'site.site_url', 'site.connection_revision', 'agreement.paid_through'];
    }

    /** Keep both candidate metadata and browser grants in the test runtime. */
    private function sandbox(): bool
    {
        return app()->environment(['local', 'testing'])
            && preg_match('/^(?:sk|rk)_test_/', (string) config('services.stripe.secret')) === 1;
    }

    /** Serve published production ZIPs independently of enrollment for new sales. */
    private function archiveAvailable(): bool
    {
        return $this->sandbox() || (CommercialStripeBilling::liveMode() && IqPublisherReleaseController::approvedStable());
    }

    /** Check expiry, connection revision and the currently approved artifact. */
    private function matches(object $grant, object $site, array $archive): bool
    {
        return (int) $grant->expires_at > now()->timestamp && $grant->installation_id === $site->id
            && (int) $grant->connection_revision === (int) $site->connection_revision
            && $grant->release_id === $archive['id'] && hash_equals($grant->artifact_sha256, $archive['sha256']);
    }

    /** Return private, noncacheable metadata. */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'no-store, private']);
    }

    /** Keep inaccessible release details out of error payloads. */
    private function problem(string $code, int $status): JsonResponse
    {
        return $this->json(['code' => $code, 'message' => 'This private archive is unavailable.',
            'request_id' => (string) Str::uuid()], $status);
    }
}
