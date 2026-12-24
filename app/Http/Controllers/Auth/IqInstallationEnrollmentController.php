<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\DeliverIqWebsiteAccountEmails;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Http\Controllers\IqPublisherTrustController;
use App\Http\Controllers\IqHandoverController;
use App\Support\Billing\CommercialStripeBilling;
use App\Support\Billing\IqHumanSession;
use App\Support\Billing\IqDeclaredSite;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Bind an installation key to an authorized tenant declaration. */
final class IqInstallationEnrollmentController extends Controller
{
    /** Start an enrollment tied to the original verified human context. */
    public function start(Request $request): JsonResponse
    {
        $human = IqHumanSession::administrator($request);
        if (! $human) {
            return $this->problem('forbidden', 403);
        }
        $input = Validator::make($request->all(), [
            'site_url' => ['required', 'string', 'max:2048'],
            'installation_uuid' => ['required', 'uuid'],
            'environment' => ['required', Rule::in(['production', 'staging', 'development'])],
            'public_key' => ['required', 'string', 'size:44'],
            'reconnect' => ['sometimes', 'boolean'],
            'network_uuid' => ['required_with:child_site_ref', 'uuid'],
            'child_site_ref' => ['required_with:network_uuid', 'string', 'regex:/^[1-9][0-9]{0,30}$/D'],
        ]);
        if ($input->fails() || ! function_exists('sodium_crypto_sign_verify_detached')) {
            return $this->problem('invalid_request', 422);
        }
        $claim = $input->validated();
        $key = base64_decode($claim['public_key'], true);
        $site = IqDeclaredSite::canonical($claim['site_url']);
        if ($site === null || ! is_string($key) || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || base64_encode($key) !== $claim['public_key']) {
            return $this->problem('invalid_request', 422);
        }
        $knownSite = is_string($human->site_url)
            ? IqDeclaredSite::canonical($human->site_url) : null;
        if ($site !== $knownSite || $human->installation_uuid !== Str::lower($claim['installation_uuid'])) {
            return $this->problem('forbidden', 403);
        }
        $reconnect = (bool) ($claim['reconnect'] ?? false);
        unset($claim['reconnect']);
        $target = null;
        if ($reconnect) {
            if ($human->sensitive_action !== null || $human->recovery_consumed_at !== null) {
                return $this->problem('installation_conflict', 409);
            }
            $target = DB::table('iq_installations')->where('tenant_id', $human->tenant_id)
                ->where('site_digest', IqDeclaredSite::digest((int) $human->tenant_id, $site))->first();
            if (! $target) {
                return $this->problem('installation_missing', 404);
            }
            if (IqHandoverController::sourceRestricted($target) || $target->environment !== $claim['environment']) {
                return $this->problem('installation_conflict', 409);
            }
        }
        $id = (string) Str::uuid();
        $nonce = bin2hex(random_bytes(32));
        $deadline = min(now()->timestamp + 600, (int) $human->expires_at);
        DB::table('iq_installation_enrollments')->insert([
            ...$claim, 'id' => $id, 'human_id' => $human->challenge_id, 'tenant_id' => $human->tenant_id,
            'site_url' => $site, 'installation_uuid' => $human->installation_uuid,
            'network_uuid' => isset($claim['network_uuid']) ? Str::lower($claim['network_uuid']) : null,
            'nonce' => $nonce, 'deadline' => $deadline,
            'recovery_installation_id' => $target?->id, 'recovery_revision' => $target?->connection_revision,
        ]);

        return $this->result(['id' => $id, 'nonce' => $nonce, 'deadline' => $deadline] + ($reconnect ? ['reconnect' => true] : []), 201);
    }

    /** Release the exchange proof after the original human and the installation key are verified. */
    public function proof(Request $request, string $id): JsonResponse
    {
        $human = IqHumanSession::administrator($request);
        $signed = $this->signedInput($request);
        if (! $human || ! $signed) {
            return $this->problem('forbidden', 403);
        }
        $reply = DB::transaction(function () use ($human, $id, $signed): array {
            $row = DB::table('iq_installation_enrollments')->where('id', $id)->lockForUpdate()->first();
            if (! $this->belongs($row, $human) || ! $this->signature($row, 'poll', $signed['request_nonce'], $signed['signature'])) {
                return [403, null];
            }
            $now = now()->timestamp;
            if ($row->consumed_at !== null || (int) $row->deadline <= $now
                || ($row->verified_until !== null && (int) $row->verified_until <= $now)
                || DB::table('iq_installation_poll_nonces')->where('enrollment_id', $id)
                    ->where('nonce', $signed['request_nonce'])->exists()) {
                return [409, null];
            }
            DB::table('iq_installation_poll_nonces')->insert(['enrollment_id' => $id, 'nonce' => $signed['request_nonce']]);
            if ($row->verified_until === null) {
                $row->verified_until = min((int) $row->deadline, $now + 300);
                DB::table('iq_installation_enrollments')->where('id', $id)->update(['verified_until' => $row->verified_until]);
            }

            return [200, $row];
        }, 3);
        [$status, $row] = $reply;
        if (! $row) {
            return $this->problem($status === 403 ? 'forbidden' : 'proof_unavailable', $status);
        }

        return $this->result([
            'exchange_proof' => $this->exchangeProof($row),
            'expires_at' => $this->time((int) $row->verified_until),
        ]);
    }

    /** Consume the one-use proof and reserve both the installation UUID and the canonical site. */
    public function exchange(Request $request, string $id): JsonResponse
    {
        $human = IqHumanSession::administrator($request);
        $signed = $this->signedInput($request);
        $proof = $request->input('exchange_proof');
        if (! $human || ! $signed || ! is_string($proof)) {
            return $this->problem('forbidden', 403);
        }
        try {
            $issued = DB::transaction(function () use ($human, $id, $signed, $proof): ?array {
                $row = DB::table('iq_installation_enrollments')->where('id', $id)->lockForUpdate()->first();
                $now = now()->timestamp;
                if (! $this->belongs($row, $human) || (int) $row->verified_until <= $now
                    || ! hash_equals($this->exchangeProof($row), $proof)
                    || ! $this->signature($row, 'exchange', $signed['request_nonce'], $signed['signature'])) {
                    return null;
                }
                $seed = hash('sha256', 'enrollment:' . $row->id);
                $requestNonce = $signed['request_nonce'];
                if ($row->consumed_at !== null) {
                    if ($row->exchange_nonce !== $requestNonce) {
                        return null;
                    }
                    $tokens = $this->credentials($row->issued_installation_id, $seed, $requestNonce, (int) $row->consumed_at);
                    $active = DB::table('iq_installations')->where('id', $row->issued_installation_id)
                        ->whereNull('revoked_at')->where('access_digest', hash('sha256', $tokens['access_token']))->exists();

                    return $active ? $tokens : null;
                }
                $session = IqHumanSession::activeAdministrator(DB::table('iq_human_sessions')
                    ->where('challenge_id', $human->challenge_id)->lockForUpdate()->first());
                if (! $session) {
                    return null;
                }
                $reconnecting = $row->recovery_installation_id !== null;
                $siteDigest = IqDeclaredSite::digest((int) $row->tenant_id, $row->site_url);
                DB::table('tenants')->where('id', $row->tenant_id)->lockForUpdate()->firstOrFail();
                if (IqHandoverController::sourceRestricted((object) ['tenant_id' => $row->tenant_id, 'site_digest' => $siteDigest])
                    || IqHandoverController::recipientReserved((int) $row->tenant_id, $row->site_url)) {
                    return null;
                }
                $existing = $reconnecting
                    ? DB::table('iq_installations')->where('id', $row->recovery_installation_id)
                        ->where('tenant_id', $row->tenant_id)->where('site_digest', $siteDigest)->lockForUpdate()->first()
                    : DB::table('iq_installations')->where('installation_uuid', $row->installation_uuid)->lockForUpdate()->first();
                if ($reconnecting && (! $existing || $session->sensitive_action !== null || $session->recovery_consumed_at !== null
                    || (int) $existing->connection_revision !== (int) $row->recovery_revision
                    || $existing->environment !== $row->environment
                    || ($existing->network_uuid === null) !== ($row->network_uuid === null))) {
                    return null;
                }
                if (! $reconnecting && $existing && ($existing->revoked_at === null || $existing->site_url !== $row->site_url
                    || (int) $existing->tenant_id !== (int) $row->tenant_id || $existing->public_key !== $row->public_key
                    || $existing->environment !== $row->environment || $existing->network_uuid !== $row->network_uuid
                    || $existing->child_site_ref !== $row->child_site_ref)) {
                    return null;
                }
                $installation = $existing->id ?? (string) Str::uuid();
                $tokens = $this->credentials($installation, $seed, $requestNonce, $now);
                DB::table('iq_installations')->updateOrInsert(['id' => $installation], [
                    'id' => $installation, 'tenant_id' => $row->tenant_id, 'installation_uuid' => $row->installation_uuid,
                    'site_digest' => $siteDigest, 'site_url' => $row->site_url,
                    'environment' => $row->environment, 'public_key' => $row->public_key,
                    'network_uuid' => $row->network_uuid, 'child_site_ref' => $row->child_site_ref,
                    'access_digest' => hash('sha256', $tokens['access_token']), 'access_expires_at' => $now + 900,
                    'refresh_digest' => hash('sha256', $tokens['refresh_token']), 'refresh_expires_at' => $now + 90 * 86400,
                    'revoked_at' => null, 'connection_revision' => $existing ? (int) $existing->connection_revision + 1 : 0,
                    'website_revision' => isset($existing->website_revision) ? (int) $existing->website_revision + 1 : null,
                ]);
                if ($existing) {
                    DB::table('iq_spent_installation_credentials')->where('installation_id', $installation)->delete();
                }
                if ($reconnecting) {
                    DB::table('iq_human_sessions')->where('challenge_id', $session->challenge_id)->update(['recovery_consumed_at' => $now]);
                    DB::table('iq_human_sessions')->where('tenant_id', $row->tenant_id)
                        ->where('installation_uuid', $existing->installation_uuid)->where('challenge_id', '!=', $session->challenge_id)
                        ->whereNull('revoked_at')->update(['revoked_at' => $now]);
                }
                DB::table('iq_installation_enrollments')->where('id', $id)->update([
                    'consumed_at' => $now, 'issued_installation_id' => $installation, 'exchange_nonce' => $requestNonce,
                ]);
                $this->audit($installation, $reconnecting ? 'reconnected' : ($existing ? 'reauthorized' : 'enrolled'), (int) $human->user_id);
                if (! $existing) {
                    $user = User::query()->findOrFail($human->user_id);
                    app(DeliverIqWebsiteAccountEmails::class)->record($user, $installation, $row->site_url);
                }

                return $tokens;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return $this->problem('installation_conflict', 409);
        }

        return $issued ? $this->result($issued, 201) : $this->problem('proof_unavailable', 409);
    }

    /** Rotate the chain after checking the refresh credential and installation signature. */
    public function rotate(Request $request): JsonResponse
    {
        $signed = $this->signedInput($request);
        $input = Validator::make($request->all(), [
            'installation_id' => ['required', 'uuid'],
            'refresh_token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'deadline' => ['required', 'integer'],
        ]);
        if (! $signed || $input->fails()) {
            return $this->problem('forbidden', 403);
        }
        $data = $input->validated();
        $digest = hash('sha256', $data['refresh_token']);
        $id = Str::lower($data['installation_id']);
        $deadline = (int) $data['deadline'];
        $now = now()->timestamp;
        $rotation = DB::table('iq_installations')->where('id', $id)->whereNull('revoked_at')
            ->where('refresh_expires_at', '>', $now)->first();
        if (! $rotation || $deadline <= $now || $deadline > $now + 300) {
            return $this->problem('forbidden', 403);
        }
        $nonce = $signed['request_nonce'];
        $rotation->nonce = hash('sha256', $digest . ':' . $nonce);
        $rotation->deadline = $deadline;
        if (! $this->signature($rotation, 'rotate', $nonce, $signed['signature'])) {
            return $this->problem('forbidden', 403);
        }

        $tokens = DB::transaction(function () use ($id, $digest, $nonce, $deadline, $rotation): ?array {
            $now = now()->timestamp;
            $row = DB::table('iq_installations')->where('id', $id)->lockForUpdate()->first();
            if (! $row || $row->revoked_at !== null || (int) $row->refresh_expires_at <= $now || $deadline <= $now
                || (int) $row->connection_revision !== (int) $rotation->connection_revision) {
                return null;
            }
            $spent = DB::table('iq_spent_installation_credentials')->where('digest', $digest)
                ->where('installation_id', $id)->first();
            if ($spent) {
                if ($spent->request_nonce === $nonce && (int) $spent->request_deadline === $deadline) {
                    $tokens = $this->credentials($id, $digest, $nonce, (int) $spent->issued_at);

                    return hash_equals($row->refresh_digest, hash('sha256', $tokens['refresh_token'])) ? $tokens : null;
                }
                DB::table('iq_installations')->where('id', $id)->whereNull('revoked_at')->increment('connection_revision', 1, ['revoked_at' => $now]);
                $this->revokeInstallationVerification($row, $now);
                DB::table('iq_spent_installation_credentials')->where('digest', $digest)->update(['replayed_at' => $now]);
                $this->audit($id, 'refresh_replay');

                return null;
            }
            if (! hash_equals($row->refresh_digest, $digest)) {
                return null;
            }
            $tokens = $this->credentials($id, $digest, $nonce, $now);
            DB::table('iq_spent_installation_credentials')->insert([
                'digest' => $digest, 'installation_id' => $id, 'request_nonce' => $nonce,
                'request_deadline' => $deadline, 'issued_at' => $now,
            ]);
            DB::table('iq_installations')->where('id', $id)->update([
                'access_digest' => hash('sha256', $tokens['access_token']), 'access_expires_at' => $now + 900,
                'refresh_digest' => hash('sha256', $tokens['refresh_token']), 'refresh_expires_at' => $now + 90 * 86400,
            ]);

            return $tokens;
        }, 3);

        return $tokens ? $this->result($tokens) : $this->problem('forbidden', 403);
    }

    /** Reconstruct only the result of a bound and committed enrollment or rotation. */
    private function credentials(string $id, string $digest, string $nonce, int $issued): array
    {
        $key = (string) config('app.key');
        abort_if($key === '', 503);
        $scope = $id . ':' . $digest . ':' . $nonce;

        return [
            'installation_id' => $id, 'access_token' => hash_hmac('sha256', 'iq-access:' . $scope, $key),
            'refresh_token' => hash_hmac('sha256', 'iq-refresh:' . $scope, $key),
            'expires_at' => $this->time($issued + 900),
        ];
    }

    /** Return only the scope of the presented installation credential. */
    public function context(Request $request): JsonResponse
    {
        $installation = $this->installation($request);
        if (! $installation) {
            return $this->problem('forbidden', 403);
        }
        $data = ['site_id' => $installation->id, 'installation_id' => $installation->id,
            'site_url' => $installation->site_url, 'environment' => $installation->environment, 'products' => []];
        if (app()->environment(['testing', 'local'])) {
            $agreement = $this->agreement($installation);
            $paid = (int) ($agreement->paid_through ?? 0);
            $now = now()->timestamp;
            if ($paid > 0) {
                $data['products'][] = [
                    'product_id' => 'foomake-referrals', 'slug' => 'foomake-referrals-pro',
                    'state' => max($paid, CommercialStripeBilling::graceEndsAt($agreement, $now)) > $now ? 'active' : 'deactivated',
                    'assignment_revision' => (int) $agreement->assignment_revision,
                ];
            }
        }
        if ($installation->network_uuid !== null) {
            $data += ['network_uuid' => $installation->network_uuid, 'child_site_ref' => $installation->child_site_ref];
        }

        return $this->result($data);
    }

    /** Store only the allowlisted plugin observations for the authenticated installation. */
    public function reportProductInventory(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            $installation = $this->installation($request, lock: true);
            if ($installation === null) {
                return $this->problem('forbidden', 403);
            }

            $input = Validator::make($request->all(), [
                'products' => ['present', 'array', 'list', 'max:10'],
                'products.*' => ['required', 'array:slug,version,active'],
                'products.*.slug' => ['required', 'string', 'distinct:strict', Rule::in(config('iq_catalog.reportable_plugins'))],
                'products.*.version' => ['required', 'string', 'max:32', 'regex:/^[0-9][0-9A-Za-z.+_-]*$/D'],
                'products.*.active' => ['required', 'boolean'],
            ]);
            if (array_diff(array_keys($request->all()), ['products']) !== [] || $input->fails()) {
                return $this->problem('invalid_request', 422);
            }

            $now = now()->timestamp;
            DB::table('iq_installations')->where('id', $installation->id)->update([
                'product_inventory' => json_encode([
                    'site_url' => $installation->site_url,
                    'products' => $input->validated()['products'],
                ], JSON_THROW_ON_ERROR),
                'product_inventory_observed_at' => $now,
            ]);

            return $this->result(['observed_at' => $this->time($now)]);
        }, 3);
    }

    /** Issue a signed lease for the verified installation and its own paid assignment. */
    public function entitlement(Request $request, IqPublisherTrustController $trust): JsonResponse
    {
        // A replacement can only take effect before or after this receipt is authorized.
        return DB::transaction(fn () => $this->signedReceipt($request, $trust), 3);
    }

    /** Serialize lease signing against recovery or revocation of the authenticated connection. */
    private function signedReceipt(Request $request, IqPublisherTrustController $trust): JsonResponse
    {
        $live = CommercialStripeBilling::liveMode();
        if (! $live && (! app()->environment(['testing', 'local'])
            || ! preg_match('/^(?:sk|rk)_test_/', (string) config('services.stripe.secret')))) {
            return $this->problem('forbidden', 403);
        }
        $verifySigner = $live || (string) config('services.iq.publisher_roots.entitlement') !== ''
            || (string) config('services.iq.publisher_roots.release') !== '';
        if ($verifySigner) {
            DB::table('iq_publisher_trust_state')->where('id', 1)->lockForUpdate()->firstOrFail();
        }
        $installation = $this->installation($request, lock: true);
        if (! $installation) {
            return $this->problem('forbidden', 403);
        }
        $input = Validator::make($request->all(), [
            'product_id' => ['required', Rule::in(['foomake-referrals'])],
            'client_version' => ['required', 'string', 'max:4000'],
            'supported_receipt_versions' => ['required', 'array', 'max:250'],
            'supported_receipt_versions.*' => ['required', 'string', 'max:4000'],
            'trigger' => ['sometimes', Rule::in(['scheduled', 'manual', 'reconnect'])],
        ]);
        if ($input->fails()) {
            return $this->problem('invalid_request', 422);
        }
        $now = now()->timestamp;
        $agreement = $this->agreement($installation);
        $paid = (int) ($agreement->paid_through ?? 0);
        $grace = CommercialStripeBilling::graceEndsAt($agreement, $now);
        $inGrace = $paid <= $now && $grace > $now;
        $verified = ['verified_at' => $this->time($now)];
        if ($paid <= $now && ! $inGrace) {
            return $this->result(['status' => 'denied'] + $verified);
        }
        $format = 'foomake-referrals-legacy-v1';
        if (! in_array($format, $input->validated()['supported_receipt_versions'], true)) {
            return $this->problem('receipt_unavailable', 503);
        }
        $end = min($inGrace ? $grace : $paid, $now + 7 * 86400, (int) ($agreement->migration_expires_at ?? PHP_INT_MAX));
        if ($live) {
            $online = $trust->productionKey('entitlement');
            if ($online === null || $online['deadline'] <= $now) {
                return $this->problem('receipt_unavailable', 503);
            }
            $end = min($end, $online['deadline']);
            $payload = $this->receiptPayload($installation, $now, $end);
            $signature = $trust->productionSignature($online, $payload);
            if ($signature === null) {
                return $this->problem('receipt_unavailable', 503);
            }

            return $this->receiptResponse($payload, $signature, $format, $inGrace, $now, $end, $grace);
        }
        $seed = base64_decode((string) config('services.iq.sandbox_receipt_seed'), true);
        if (! function_exists('sodium_crypto_sign_seed_keypair') || ! is_string($seed)
            || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            return $this->problem('receipt_unavailable', 503);
        }
        $pair = sodium_crypto_sign_seed_keypair($seed);
        sodium_memzero($seed);
        try {
            if ($verifySigner) {
                $fingerprint = hash('sha256', sodium_crypto_sign_publickey($pair));
                $keyEnd = $trust->signingKeyDeadline('entitlement', $fingerprint, issue: true);
                if ($keyEnd === null || $keyEnd <= now()->timestamp) {
                    return $this->problem('receipt_unavailable', 503);
                }
                $end = min($end, $keyEnd);
            }
            $payload = $this->receiptPayload($installation, $now, $end);
            $key = sodium_crypto_sign_secretkey($pair);
            try {
                $signature = base64_encode(sodium_crypto_sign_detached($payload, $key));
            } finally {
                sodium_memzero($key);
            }
        } finally {
            sodium_memzero($pair);
        }

        return $this->receiptResponse($payload, $signature, $format, $inGrace, $now, $end, $grace);
    }

    /** Serialize the installation-bound receipt in the established IQ format. */
    private function receiptPayload(object $installation, int $now, int $end): string
    {
        $claims = ['product' => 'foomake-referrals-pro', 'site' => rtrim($installation->site_url, '/'),
            'installation' => $installation->installation_uuid, 'environment' => $installation->environment,
            'nbf' => $now, 'exp' => $end];

        return base64_encode(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** Return the signed validity and next verification deadline. */
    private function receiptResponse(string $payload, string $signature, string $format, bool $inGrace, int $now, int $end, int $grace): JsonResponse
    {
        return $this->result(['status' => $inGrace ? 'grace' : 'active', 'receipt' => $payload . '.' . $signature,
            'receipt_version' => $format, 'valid_until' => $this->time($end),
            'next_check_at' => $this->time(min($end, $now + 43200)), 'verified_at' => $this->time($now)]
            + ($inGrace ? ['grace_ends_at' => $this->time($grace)] : []));
    }

    /** Read only the billing deadlines of the installation's scoped assignment. */
    private function agreement(object $installation): ?object
    {
        $columns = ['agreement.paid_through', 'agreement.cancel_at_period_end', 'agreement.renewal_failure_first_at',
            'agreement.renewal_failure_invoice_id', 'agreement.renewal_failure_period_end',
            'agreement.renewal_cutoff_canceled_at', 'allocation.assignment_revision'];
        $direct = DB::table('iq_commercial_allocations as allocation')
            ->join('commercial_billing_agreements as agreement', 'agreement.id', '=', 'allocation.agreement_id')
            ->where('allocation.installation_id', $installation->id)
            ->where('agreement.tenant_id', $installation->tenant_id)->whereNull('allocation.deactivated_at')
            ->where('agreement.product_id', 'foomake-referrals-pro')->first($columns);

        $migration = $direct ?? DB::table('iq_domain_migrations as migration')
            ->join('iq_domain_migration_products as product', 'product.migration_id', '=', 'migration.id')
            ->join('iq_commercial_allocations as allocation', function ($join): void {
                $join->on('allocation.agreement_id', '=', 'product.agreement_id')
                    ->on('allocation.installation_id', '=', 'migration.destination_id')
                    ->on('allocation.assignment_revision', '=', 'product.destination_revision');
            })
            ->join('commercial_billing_agreements as agreement', 'agreement.id', '=', 'allocation.agreement_id')
            ->where('migration.source_id', $installation->id)->where('migration.tenant_id', $installation->tenant_id)
            ->whereColumn('agreement.tenant_id', 'migration.tenant_id')->where('agreement.product_id', 'foomake-referrals-pro')
            ->whereNull('allocation.deactivated_at')->whereNull('migration.ended_at')
            ->where('migration.expires_at', '>', now()->timestamp)->first([...$columns, 'migration.expires_at as migration_expires_at']);
        return $migration ?? DB::table('iq_client_handovers')->whereNull('product_snapshot')->where('source_tenant_id', $installation->tenant_id)
            ->where('site_id', $installation->id)->where('installation_uuid', $installation->installation_uuid)
            ->whereNull('paid_at')->where('expires_at', '>', now()->timestamp)->first([
                'expires_at as paid_through', 'revision as assignment_revision',
                DB::raw('NULL AS renewal_failure_invoice_id'),
            ]);

    }

    /** Revoke installation access and its refresh chain without modifying billing. */
    public function revoke(Request $request): JsonResponse
    {
        $installation = $this->installation($request);
        if (! $installation) {
            return $this->problem('forbidden', 403);
        }
        DB::transaction(function () use ($installation): void {
            $now = now()->timestamp;
            $changed = DB::table('iq_installations')->where('id', $installation->id)
                ->where('access_digest', $installation->access_digest)->whereNull('revoked_at')
                ->increment('connection_revision', 1, ['revoked_at' => $now]);
            if ($changed === 1) {
                $this->revokeInstallationVerification($installation, $now);
                $this->audit($installation->id, 'disconnected');
            }
        }, 3);

        return $this->result(['revoked' => true]);
    }

    /** Consume an exact human step-up for the owning installation's remote revocation. */
    public function revokeForTenant(Request $request, string $id): JsonResponse
    {
        $human = IqHumanSession::administrator($request);
        $proof = $request->header('X-Commercial-Authorization');
        $key = $request->header('Idempotency-Key');
        if (! $human || ! is_string($proof) || ! is_string($key) || ! preg_match('/^[!-~]{16,128}$/D', $key)) {
            return $this->problem('forbidden', 403);
        }
        $result = DB::transaction(function () use ($human, $proof, $key, $id): int {
            $session = IqHumanSession::activeAdministrator(DB::table('iq_human_sessions')
                ->where('challenge_id', $human->challenge_id)->lockForUpdate()->first());
            $now = now()->timestamp;
            if (! $session || $session->sensitive_action !== 'revokeInstallationCredential'
                || $session->sensitive_target !== $id || (int) $session->sensitive_expires_at <= $now
                || ! hash_equals($session->sensitive_digest, hash('sha256', $proof))) {
                return 403;
            }
            $idempotency = hash('sha256', $key);
            if ($session->sensitive_consumed_at !== null) {
                return hash_equals($session->sensitive_idempotency, $idempotency) ? 200 : 409;
            }
            $target = DB::table('iq_installations')->where('id', $id)->where('tenant_id', $session->tenant_id)
                ->where('installation_uuid', $session->installation_uuid)->lockForUpdate()->first();
            if (! $target || $target->revoked_at !== null) {
                return 409;
            }
            DB::table('iq_installations')->where('id', $id)->increment('connection_revision', 1, ['revoked_at' => $now]);
            $this->revokeInstallationVerification($target, $now);
            $this->audit($id, 'human_revoked', (int) $session->user_id);
            DB::table('iq_human_sessions')->where('challenge_id', $session->challenge_id)->update([
                'sensitive_consumed_at' => $now, 'sensitive_idempotency' => $idempotency,
            ]);

            return 200;
        }, 3);

        return $result === 200 ? $this->result(['revoked' => true])
            : $this->problem($result === 403 ? 'forbidden' : 'authorization_conflict', $result);
    }

    /** Remove remembered identity grants along with a disconnected or compromised installation. */
    private function revokeInstallationVerification(object $installation, int $now): void
    {
        DB::table('iq_human_sessions')->where('tenant_id', $installation->tenant_id)
            ->where('installation_uuid', $installation->installation_uuid)
            ->whereNull('website_revoked_at')->update(['website_revoked_at' => $now]);
    }

    /** Record installation authority changes without storing any credential material. */
    private function audit(string $installation, string $action, ?int $actor = null): void
    {
        DB::table('iq_installation_audits')->insert([
            'installation_id' => $installation, 'actor_id' => $actor,
            'action' => $action, 'occurred_at' => now()->timestamp,
        ]);
    }

    /** Resolve a live installation access token independently of any human session. */
    private function installation(Request $request, bool $lock = false): ?object
    {
        $token = $request->bearerToken();

        return is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)
            ? DB::table('iq_installations')->where('access_digest', hash('sha256', $token))
                ->whereNull('revoked_at')->where('access_expires_at', '>', now()->timestamp)
                ->when($lock, fn ($query) => $query->lockForUpdate())->first()
            : null;
    }

    /** Enforce the originating human context and immutable tenant ownership. */
    private function belongs(?object $row, object $human): bool
    {
        return $row && (int) $row->tenant_id === (int) $human->tenant_id && $row->human_id === $human->challenge_id;
    }

    /** Decode only the fixed proof-of-possession fields. */
    private function signedInput(Request $request): ?array
    {
        $data = Validator::make($request->all(), [
            'signature' => ['required', 'string', 'size:88'],
            'request_nonce' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/D'],
        ]);

        return $data->fails() ? null : $data->validated();
    }

    /** Verify one detached Ed25519 signature over the canonical enrollment transcript. */
    private function signature(object $row, string $action, string $requestNonce, string $value): bool
    {
        $key = base64_decode($row->public_key, true);
        $proof = base64_decode($value, true);
        if (! function_exists('sodium_crypto_sign_verify_detached') || ! is_string($key) || ! is_string($proof)
            || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($proof) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        $payload = json_encode([
            'foomake-iq-enrollment-v1', $action, $row->id, $row->nonce, $requestNonce, $row->site_url,
            $row->installation_uuid, $row->environment, $row->network_uuid ?? '', $row->child_site_ref ?? '',
            hash('sha256', $key), (int) $row->deadline,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return sodium_crypto_sign_verify_detached($proof, $payload, $key);
    }

    /** Derive a proof for this grant without storing the exchange credential in plaintext. */
    private function exchangeProof(object $row): string
    {
        $key = (string) config('app.key');
        abort_if($key === '', 503);

        return hash_hmac('sha256', 'iq-site-exchange:' . $row->id . ':' . $row->nonce, $key);
    }

    /** Render an exclusive deadline in the common API format. */
    private function time(int $time): string
    {
        return Carbon::createFromTimestampUTC($time)->toIso8601String();
    }

    /** Issue noncacheable state and credential responses. */
    private function result(array $value, int $status = 200): JsonResponse
    {
        return response()->json($value, $status, ['Cache-Control' => 'no-store']);
    }

    /** Report a scoped rejection without revealing another site's owner. */
    private function problem(string $code, int $status): JsonResponse
    {
        return $this->result(['code' => $code, 'message' => 'Installation verification is unavailable.',
            'request_id' => (string) Str::uuid()], $status);
    }
}
