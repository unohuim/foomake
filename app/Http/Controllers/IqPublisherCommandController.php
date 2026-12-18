<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Authorize and reconcile exact forward commands in the publisher sandbox. */
final class IqPublisherCommandController extends Controller
{
    private const PRODUCT = 'foomake-referrals';
    private const FORMAT = 'foomake-update-command-v1';
    private const VERSION_RULE = 'regex:/^\d+(?:\.\d+){1,3}$/D';

    /** Queue a forced forward update from the verified Super Admin workspace. */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('commercial-publisher-manage');
        $this->sandbox();
        $rollback = $request->routeIs('admin.iq-commercial.rollback');
        $input = $request->validate([
            'mode' => $rollback ? ['prohibited'] : ['required', 'in:force'],
            'schema_evidence_id' => $rollback ? ['required', 'string', 'max:128'] : ['prohibited'],
            'targets' => ['required', 'array', 'list', 'max:100'],
            'targets.*' => ['required', 'array:site_id,product_id'],
            'targets.*.site_id' => ['required', 'uuid', 'distinct'],
            'targets.*.product_id' => ['required', 'in:' . self::PRODUCT],
            'release_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:4000'],
            'password' => ['required', 'current_password:web'],
        ]);
        abort_if(array_diff_key($request->all(), $input) !== [], 422);
        $evidenceId = $input['schema_evidence_id'] ?? null;
        $evidence = $evidenceId ? $this->rollbackEvidence($evidenceId, $input['release_id']) : null;
        abort_if($rollback && $evidence === null, 409, 'Reviewed rollback evidence is required.');
        $ids = array_column($input['targets'], 'site_id');
        sort($ids);
        $actor = $request->user()->id;
        $key = hash('sha256', $actor . ':' . $this->requestKey($request));
        $evidenceDigest = $evidence ? $this->evidenceDigest($evidence) : null;
        $fingerprint = hash('sha256', json_encode([$ids, $input['release_id'], $input['reason'], $evidenceId, $evidenceDigest], JSON_THROW_ON_ERROR));
        $batch = DB::transaction(function () use ($input, $ids, $actor, $key, $fingerprint, $evidence, $evidenceId, $evidenceDigest): string {
            DB::table('iq_publisher_trust_state')->where('id', 1)->lockForUpdate()->firstOrFail();
            $prior = DB::table('iq_update_command_batches')->where('request_digest', $key)->first();
            if ($prior) {
                abort_unless(hash_equals($prior->input_digest, $fingerprint), 409);

                return $prior->id;
            }
            $now = now()->timestamp;
            $id = (string) Str::uuid();
            DB::table('iq_update_command_batches')->insert([
                'id' => $id, 'actor_id' => $actor, 'request_digest' => $key,
                'input_digest' => $fingerprint, 'reason' => $input['reason'], 'created_at' => $now,
            ]);
            foreach ($ids as $siteId) {
                $site = $this->paidSites()->where('site.id', $siteId)->lockForUpdate()->first();
                abort_unless($site, 403);
                $policy = IqSiteUpdatePolicyController::current($siteId, self::PRODUCT);
                abort_unless($this->release($evidence['source_release_id'] ?? $input['release_id'], $policy['channel']), 409);
                DB::table('iq_update_commands')->insert([
                    'id' => (string) Str::uuid(), 'batch_id' => $id, 'installation_id' => $siteId,
                    'release_id' => $input['release_id'], 'connection_revision' => $site->connection_revision,
                    'policy_revision' => $policy['revision'], 'channel' => $policy['channel'],
                    'expires_at' => min($now + 86400, (int) $site->paid_through),
                    'rollback_evidence_id' => $evidenceId, 'rollback_evidence_digest' => $evidenceDigest,
                ]);
            }

            return $id;
        }, 3);

        return $this->batch($batch, 202);
    }

    /** Show publisher-only outcomes for the exact batch. */
    public function show(string $batchId): JsonResponse
    {
        Gate::authorize('commercial-publisher-manage');
        $this->sandbox();
        abort_unless(DB::table('iq_update_command_batches')->where('id', $batchId)->exists(), 404);

        return $this->batch($batchId);
    }

    /** Claim one compatible command under short-lived release signing authority. */
    public function claim(Request $request, IqPublisherTrustController $trust): JsonResponse
    {
        $this->sandbox();
        $access = $this->accessDigest($request);
        $key = hash('sha256', $this->requestKey($request));
        $input = $request->validate([
            'installed' => ['required', 'array', 'list', 'size:1'],
            'installed.0' => ['required', 'array:product_id,version'],
            'installed.0.product_id' => ['required', 'in:' . self::PRODUCT],
            'installed.0.version' => ['required', 'string', 'max:32', self::VERSION_RULE],
            'supported_manifest_versions' => ['required', 'array', 'list', 'max:8'],
            'supported_manifest_versions.*' => ['string', 'max:128'],
            'compatibility' => ['required', 'array:php,wp,wc,free,iq'],
            'compatibility.php' => ['required', 'string', 'max:32', self::VERSION_RULE],
            'compatibility.wp' => ['required', 'string', 'max:32', self::VERSION_RULE],
            'compatibility.wc' => ['required', 'string', 'max:32', self::VERSION_RULE],
            'compatibility.free' => ['required', 'string', 'max:32', self::VERSION_RULE],
            'compatibility.iq' => ['required', 'string', 'max:32', self::VERSION_RULE],
            'financial_schema' => ['sometimes', 'required', 'array:free,pro'],
            'financial_schema.free' => ['required_with:financial_schema', 'string', 'regex:/^(?:absent|\d{1,16})$/D'],
            'financial_schema.pro' => ['required_with:financial_schema', 'string', 'regex:/^(?:absent|\d{1,16})$/D'],
        ]);
        ksort($input['compatibility']);
        $details = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
        $result = DB::transaction(function () use ($access, $key, $input, $details, $trust): array {
            $now = now()->timestamp;
            DB::table('iq_publisher_trust_state')->where('id', 1)->lockForUpdate()->firstOrFail();
            $site = $this->paidSites()->where('site.access_digest', $access)
                ->where('site.access_expires_at', '>', $now)->lockForUpdate()->first();
            abort_unless($site, 403);
            if (! in_array(self::FORMAT, $input['supported_manifest_versions'], true)) {
                return [];
            }
            $commands = DB::table('iq_update_commands')->where('installation_id', $site->id);
            $prior = (clone $commands)->where('claim_request', $key)->first();
            if ($prior) {
                abort_unless($prior->state === 'running' && hash_equals($prior->claim_input, $details)
                    && $prior->claim_expires_at > $now && $this->eligibleRelease($prior, $site)
                    && $trust->signingKeyDeadline('release', $prior->signer_fingerprint, issue: false), 409);

                return [$this->claimed($prior)];
            }
            if ((clone $commands)->where('state', 'running')->where('claim_expires_at', '>', $now)->exists()) {
                return [];
            }
            $command = $commands->where('state', 'queued')->where('expires_at', '>', $now)->orderBy('id')->first();
            $release = $command ? $this->eligibleRelease($command, $site) : null;
            $current = $input['installed'][0]['version'];
            $evidence = $command?->rollback_evidence_id ? $this->rollbackEvidence($command->rollback_evidence_id, $command->release_id) : null;
            if (! $release || (! $evidence && version_compare($current, $release->version, '>='))) {
                return [];
            }
            if ($evidence && ($current !== $evidence['source_version']
                || ($input['financial_schema']['free'] ?? null) !== $evidence['financial_schema']['free']
                || ($input['financial_schema']['pro'] ?? null) !== $evidence['financial_schema']['pro']
                || array_diff_assoc($evidence['runtime'], $input['compatibility']) !== [])) {
                return [];
            }
            $minimums = json_decode($release->compatibility, true, 8, JSON_THROW_ON_ERROR);
            foreach ($minimums as $field => $minimum) {
                if (! isset($input['compatibility'][$field]) || version_compare($input['compatibility'][$field], $minimum, '<')) {
                    return [];
                }
            }

            return [$this->issueClaim($command, $site, $release, $current, $key, $details, $trust, $evidence)];
        }, 3);

        return $this->json(['items' => $result]);
    }

    /** Verify the live claim, paid installation and immutable artifact before serving bytes. */
    public function download(Request $request, string $commandId, IqPublisherTrustController $trust, IqSandboxArchiveController $archives): StreamedResponse
    {
        $this->sandbox();
        $site = $this->paidSites()->where('site.access_digest', $this->accessDigest($request))
            ->where('site.access_expires_at', '>', now()->timestamp)->first();
        $command = DB::table('iq_update_commands')->where('id', $commandId)->first();
        $proof = $request->header('X-Update-Claim');
        abort_unless($site && $command && $command->state === 'running' && $command->claim_expires_at > now()->timestamp
            && $command->installation_id === $site->id && is_string($proof) && hash_equals($this->claimProof($command), $proof)
            && $trust->signingKeyDeadline('release', $command->signer_fingerprint, issue: false), 404);
        $release = $this->eligibleRelease($command, $site);
        abort_unless($release, 404);

        return $archives->verifiedReleaseDownload($release);
    }

    /** Record one scoped result and accept only exact retries of a terminal report. */
    public function report(Request $request, string $commandId): JsonResponse
    {
        $this->sandbox();
        $access = $this->accessDigest($request);
        $input = $request->validate([
            'claim_token' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'state' => ['required', 'in:succeeded,failed,blocked'],
            'installed_version' => ['sometimes', 'string', 'max:32', self::VERSION_RULE],
            'reason_code' => ['sometimes', 'in:download_denied,installation_failed,installation_changed,version_mismatch'],
            'attempted_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
        ]);
        $attempt = Carbon::parse($input['attempted_at'])->timestamp;
        $digest = hash('sha256', json_encode([$this->requestKey($request), $input], JSON_THROW_ON_ERROR));
        DB::transaction(function () use ($access, $commandId, $input, $attempt, $digest): void {
            $site = DB::table('iq_installations')->where('access_digest', $access)->whereNull('revoked_at')
                ->where('access_expires_at', '>', now()->timestamp)->lockForUpdate()->first();
            $command = DB::table('iq_update_commands')->where('id', $commandId)->lockForUpdate()->first();
            abort_unless($site && $command && $command->installation_id === $site->id
                && (int) $command->connection_revision === (int) $site->connection_revision && $command->claim_request
                && hash_equals($this->claimProof($command), $input['claim_token']), 403);
            if ($command->outcome_digest !== null) {
                abort_unless(hash_equals($command->outcome_digest, $digest), 409);

                return;
            }
            $signed = json_decode(base64_decode(explode('.', $command->signed_command, 2)[0]), true, 16, JSON_THROW_ON_ERROR);
            abort_unless($command->state === 'running' && $attempt >= $signed['issued_at'] - 60 && $attempt <= now()->timestamp + 60
                && $attempt < $command->claim_expires_at, 409);
            $target = DB::table('iq_publisher_releases')->where('id', $command->release_id)->value('version');
            abort_if($input['state'] === 'succeeded' && ($input['installed_version'] ?? null) !== $target, 409);
            DB::table('iq_update_commands')->where('id', $commandId)->update([
                'state' => $input['state'], 'outcome_digest' => $digest, 'attempted_at' => $attempt,
                'installed_version' => $input['installed_version'] ?? null, 'reason_code' => $input['reason_code'] ?? null,
            ]);
        }, 3);

        return $this->json(['id' => $commandId, 'state' => 'succeeded'], 202);
    }

    /** Sign a domain-separated command containing its exact site and release byte identity. */
    private function issueClaim(
        object $command,
        object $site,
        object $release,
        string $source,
        string $key,
        string $details,
        IqPublisherTrustController $trust,
        ?array $evidence
    ): array
    {
        $seed = base64_decode((string) config('services.iq.sandbox_release_seed'), true);
        $receiptSeed = (string) config('services.iq.sandbox_receipt_seed');
        abort_unless(function_exists('sodium_crypto_sign_seed_keypair') && is_string($seed)
            && strlen($seed) === SODIUM_CRYPTO_SIGN_SEEDBYTES && ! hash_equals($receiptSeed, base64_encode($seed)), 503);
        $pair = sodium_crypto_sign_seed_keypair($seed);
        sodium_memzero($seed);
        try {
            $fingerprint = hash('sha256', sodium_crypto_sign_publickey($pair));
            $keyEnd = $trust->signingKeyDeadline('release', $fingerprint, issue: true);
            $now = now()->timestamp;
            abort_unless($keyEnd && $keyEnd > $now && (string) config('app.key') !== '', 503);
            $expires = min($keyEnd, $now + 300, (int) $command->expires_at, (int) $site->paid_through);
            $policy = IqSiteUpdatePolicyController::current($site->id, self::PRODUCT);
            $payload = base64_encode(json_encode([
                'format' => self::FORMAT, 'kind' => $evidence ? 'rollback' : 'update', 'mode' => 'force', 'command_id' => $command->id,
                'site_id' => $site->id, 'installation_uuid' => $site->installation_uuid, 'site_url' => $site->site_url,
                'product_id' => self::PRODUCT, 'release_id' => $release->id, 'source_version' => $source,
                'target_version' => $release->version, 'sha256' => $release->sha256, 'size' => (int) $release->size,
                'compatibility' => json_decode($release->compatibility, true, 8, JSON_THROW_ON_ERROR),
                'policy_revision' => (int) $command->policy_revision, 'policy' => $policy['policy'],
                'issued_at' => $now, 'expires_at' => $expires,
            ] + ($evidence ? [
                'schema_evidence_id' => $command->rollback_evidence_id, 'schema_evidence_digest' => $command->rollback_evidence_digest,
                'financial_schema' => $evidence['financial_schema'], 'exact_runtime' => $evidence['runtime'],
                'source_tree_sha256' => $evidence['source_tree_sha256'],
            ] : []), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $secret = sodium_crypto_sign_secretkey($pair);
            try {
                $signature = base64_encode(sodium_crypto_sign_detached($payload, $secret));
            } finally {
                sodium_memzero($secret);
            }
            $fields = [
                'state' => 'running', 'claim_request' => $key, 'claim_input' => $details,
                'source_version' => $source, 'signer_fingerprint' => $fingerprint,
                'claim_expires_at' => $expires, 'signed_command' => $payload . '.' . $signature,
            ];
            DB::table('iq_update_commands')->where('id', $command->id)->update($fields);

            return $this->claimed((object) array_replace((array) $command, $fields));
        } finally {
            sodium_memzero($pair);
        }
    }

    /** Return the existing claim envelope without exposing another installation. */
    private function claimed(object $command): array
    {
        $payload = json_decode(base64_decode(explode('.', $command->signed_command, 2)[0]), true, 16, JSON_THROW_ON_ERROR);

        return [
            'id' => $command->id, 'product_id' => self::PRODUCT, 'release_id' => $command->release_id,
            'target_version' => $payload['target_version'], 'kind' => $payload['kind'], 'state' => 'running',
            'policy' => $payload['policy'], 'expires_at' => Carbon::createFromTimestampUTC($command->claim_expires_at)->toIso8601String(),
            'claim_token' => $this->claimProof($command), 'signed_command' => $command->signed_command,
        ];
    }

    /** Keep license, connection revision, policy and publication current at every artifact access. */
    private function eligibleRelease(object $command, object $site): ?object
    {
        $policy = IqSiteUpdatePolicyController::current($site->id, self::PRODUCT);
        if ((int) $command->connection_revision !== (int) $site->connection_revision
            || (int) $command->policy_revision !== $policy['revision'] || $command->channel !== $policy['channel']
            || $command->expires_at <= now()->timestamp) {
            return null;
        }

        if ($command->rollback_evidence_id === null) {
            return $this->release($command->release_id, $command->channel);
        }
        $evidence = $this->rollbackEvidence($command->rollback_evidence_id, $command->release_id);
        if (! $evidence || ! hash_equals($command->rollback_evidence_digest, $this->evidenceDigest($evidence))
            || ! $this->release($evidence['source_release_id'], $command->channel)) {
            return null;
        }

        return $this->release($command->release_id);
    }

    /** Resolve an exact approved artifact and, when supplied, the current channel assignment. */
    private function release(string $id, ?string $channel = null): ?object
    {
        return DB::table('iq_publisher_releases as release')
            ->when($channel !== null, fn ($query) => $query->join('iq_publisher_channels as pointer', 'pointer.release_id', '=', 'release.id')
                ->where('pointer.channel', $channel))
            ->where('release.id', $id)->where('release.product_id', self::PRODUCT)->where('status', 'published')
            ->first(['release.*']);
    }

    /** Accept only an explicitly configured reviewed rollback between exact published bytes. */
    private function rollbackEvidence(string $id, string $targetId): ?array
    {
        $registry = json_decode((string) config('services.iq.sandbox_rollback_evidence'), true);
        $evidence = $registry[$id] ?? null;
        if (! is_array($evidence) || ($evidence['target_release_id'] ?? null) !== $targetId
            || ! is_string($evidence['source_release_id'] ?? null) || ! Str::isUuid($evidence['source_release_id'])
            || ! is_string($evidence['rehearsal_sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $evidence['rehearsal_sha256'])
            || ! is_string($evidence['source_tree_sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $evidence['source_tree_sha256'])
            || ! is_array($evidence['financial_schema'] ?? null) || ! is_array($evidence['runtime'] ?? null)
            || ! is_string($evidence['financial_schema']['free'] ?? null) || ! is_string($evidence['financial_schema']['pro'] ?? null)
            || ! preg_match('/^\d{1,16}$/D', $evidence['financial_schema']['free'])
            || ! preg_match('/^(?:absent|\d{1,16})$/D', $evidence['financial_schema']['pro'])
            || count($evidence['financial_schema']) !== 2 || count($evidence['runtime']) !== 5) {
            return null;
        }
        foreach (['php', 'wp', 'wc', 'free', 'iq'] as $field) {
            if (! is_string($evidence['runtime'][$field] ?? null) || ! preg_match('/^\d+(?:\.\d+){1,3}$/D', $evidence['runtime'][$field])) {
                return null;
            }
        }
        $source = $this->release($evidence['source_release_id']);
        $target = $this->release($targetId);
        if (! $source || ! $target || ($evidence['source_sha256'] ?? null) !== $source->sha256
            || ($evidence['target_sha256'] ?? null) !== $target->sha256 || ! version_compare($target->version, $source->version, '<')) {
            return null;
        }
        ksort($evidence['runtime']);
        ksort($evidence['financial_schema']);
        ksort($evidence);

        return array_replace($evidence, ['source_version' => $source->version]);
    }

    /** Detect any change to the reviewed immutable claim basis. */
    private function evidenceDigest(array $evidence): string
    {
        return hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR));
    }

    /** Restrict commands to this product and its own paid, unrevoked installation. */
    private function paidSites(): Builder
    {
        return DB::table('iq_installations as site')->join('iq_commercial_allocations as seat', 'seat.installation_id', '=', 'site.id')
            ->whereNull('seat.deactivated_at')
            ->join('commercial_billing_agreements as agreement', 'agreement.id', '=', 'seat.agreement_id')
            ->whereColumn('site.tenant_id', 'agreement.tenant_id')->whereNull('site.revoked_at')
            ->where('agreement.product_id', 'foomake-referrals-pro')->where('agreement.paid_through', '>', now()->timestamp)
            ->select(['site.*', 'agreement.paid_through']);
    }

    /** Render the sandbox command progress for an authorized publisher. */
    private function batch(string $id, int $status = 200): JsonResponse
    {
        $rows = DB::table('iq_update_commands')->where('batch_id', $id)->orderBy('installation_id')->get();
        $outcomes = $rows->map(fn (object $row): array => [
            'target' => ['site_id' => $row->installation_id, 'product_id' => self::PRODUCT],
            'state' => ($row->state === 'queued' && $row->expires_at <= now()->timestamp)
                || ($row->state === 'running' && $row->claim_expires_at <= now()->timestamp) ? 'expired' : $row->state,
        ] + array_filter(['reason_code' => $row->reason_code, 'installed_version' => $row->installed_version]))->all();

        return $this->json(['id' => $id, 'outcomes' => $outcomes], $status);
    }

    /** Hash the installation bearer without retargeting it through request fields. */
    private function accessDigest(Request $request): string
    {
        $bearer = $request->bearerToken();
        abort_unless(is_string($bearer) && preg_match('/^[a-f0-9]{64}$/D', $bearer), 403);

        return hash('sha256', $bearer);
    }

    /** Enforce a bounded idempotency key. */
    private function requestKey(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/^[!-~]{16,128}$/D', $key), 422);

        return $key;
    }

    /** Bind proof to the exact retained claim and connection revision. */
    private function claimProof(object $command): string
    {
        return hash_hmac('sha256', self::FORMAT . ':' . $command->id . ':' . $command->claim_request, (string) config('app.key'));
    }

    /** Keep publisher execution disabled outside explicitly permitted test deployment. */
    public static function available(): bool
    {
        return app()->environment(['local', 'testing']) && config('services.iq.allow_release_publication') === true
            && preg_match('/^(?:sk|rk)_test_/', (string) config('services.stripe.secret')) === 1;
    }

    /** Apply the same environment guard to every command operation. */
    private function sandbox(): void
    {
        abort_unless(self::available(), 503);
    }

    /** Keep authentication and progress data out of shared caches. */
    private function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
