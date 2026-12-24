<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\DeliverIqWebsiteAccountEmails;
use App\Actions\Auth\WebsiteSignInGrants;
use App\Http\Controllers\Controller;
use App\Http\Controllers\IqDomainMigrationController;
use App\Http\Controllers\IqHandoverController;
use App\Http\Controllers\IqSiteUpdatePolicyController;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\IqVerificationCode;
use App\Support\Billing\CommercialStripeBilling;
use App\Support\Billing\IqHumanSession;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Bootstrap an IQ human identity without granting installation or commercial authority. */
final class IqHumanAuthorizationController extends Controller
{
    private const CODE_LIFETIME = 600;
    private const RESEND_DELAY = 60;
    public const DELIVERY_WINDOW = 3600;
    private const MAX_DELIVERIES = 5;
    private const MAX_FAILURES = 5;
    private const PROOF_LIFETIME = 300;
    private const SESSION_LIFETIME = 900;

    /** Reserve a delivery without querying whether the email already belongs to a user. */
    public function start(Request $request): JsonResponse
    {
        $targetRule = match ($request->input('action_id')) {
            'getSitePriority', 'putSitePriority' => 'in:foomake-referrals',
            'listSubscriptions', 'listBillingDocuments', 'createBillingPortal', 'getAgencyPortfolio', 'listClients'
                => 'regex:/^[1-9][0-9]{0,19}$/D',
            default => 'uuid',
        };
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'string', 'email', 'max:254'],
            'purpose' => ['required', Rule::in(['create_account', 'connect_site', 'step_up'])],
            'site_url' => ['required', 'string', 'max:2048', 'url:http,https'],
            'installation_uuid' => ['required', 'uuid'],
            'challenge_verifier_hash' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'display_name' => ['sometimes', 'required', 'string', 'max:4000'],
            'tenant_name' => ['sometimes', 'required', 'string', 'max:4000'],
            'action_id' => ['required_if:purpose,step_up', 'prohibited_unless:purpose,step_up',
                Rule::in(['revokeInstallationCredential', 'startCheckout', 'putUpdatePolicy',
                    'listSubscriptions', 'listBillingDocuments', 'createBillingPortal', 'confirmBillingChange',
                    'getAgencyPortfolio', 'listClients', 'createClient', 'changeSiteAssignment', 'getSitePriority', 'putSitePriority', 'startDomainMigration', 'endDomainMigration', 'createHandover', 'getHandover', 'acceptHandover'])],
            'target_ref' => ['required_if:purpose,step_up', 'prohibited_unless:purpose,step_up', 'string', $targetRule],
        ]);
        $key = $this->requestKey($request);
        if ($key === null || $validator->fails()) {
            return $this->problem('invalid_request', 422);
        }

        $mailer = (string) config('mail.default');
        $transport = config('mail.mailers.' . $mailer . '.transport');
        if (! in_array($transport, ['smtp', 'ses', 'ses-v2', 'postmark', 'resend', 'sendmail'], true)
            && ! ($transport === 'array' && app()->environment(['local', 'testing']))) {
            return $this->problem('delivery_unavailable', 503)->header('Retry-After', (string) self::RESEND_DELAY);
        }

        $input = $validator->validated();
        $input['email'] = Str::lower($input['email']);
        $input['installation_uuid'] = Str::lower($input['installation_uuid']);
        if ($input['purpose'] === 'step_up') {
            $human = IqHumanSession::administrator($request);
            $user = $human ? User::query()->find($human->user_id) : null;
            $target = $human ? $this->sensitiveTarget($human, $input) : null;
            if (! $human || ! $user || ! $target || ! hash_equals(Str::lower($user->email), $input['email'])
                || $human->installation_uuid !== $input['installation_uuid'] || $human->site_url !== $input['site_url']) {
                return $this->problem('forbidden', 403);
            }
            $input['parent_human_id'] = $human->challenge_id;
        }
        ksort($input);
        $digest = $this->digest('account', $input['email']);
        $startKey = $this->digest('start', $digest . ':' . $key);
        $body = $this->digest('request', json_encode($input, JSON_THROW_ON_ERROR));
        $now = now()->timestamp;
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $result = DB::transaction(function () use ($digest, $startKey, $body, $input, $now, $code): array {
            $this->lockAccount($digest);
            $prior = DB::table('iq_auth_challenges')->where('request_key', $startKey)->first();
            if ($prior !== null) {
                if (! hash_equals($prior->request_digest, $body)) {
                    return ['conflict' => true];
                }

                return ['id' => $prior->id, 'time' => (int) $prior->issued_at, 'pending' => $prior->delivered_at === null];
            }

            $deliveries = DB::table('iq_auth_challenges')->where('account_digest', $digest)
                ->where('issued_at', '>', $now - self::DELIVERY_WINDOW)->orderBy('issued_at')->pluck('issued_at');
            $latest = (int) $deliveries->last();
            $retry = $latest + self::RESEND_DELAY - $now;
            if ($deliveries->count() >= self::MAX_DELIVERIES) {
                $retry = max($retry, (int) $deliveries->first() + self::DELIVERY_WINDOW - $now);
            }
            if ($deliveries->isNotEmpty() && $retry > 0) {
                return ['retry' => $retry];
            }

            $id = (string) Str::uuid();
            DB::table('iq_auth_challenges')->insert([
                'id' => $id, 'account_digest' => $digest, 'request_key' => $startKey, 'request_digest' => $body,
                'identity' => Crypt::encryptString(json_encode($input, JSON_THROW_ON_ERROR)),
                'installation_uuid' => $input['installation_uuid'], 'verifier_digest' => $input['challenge_verifier_hash'],
                'issued_at' => $now, 'code_digest' => $this->digest('code', $id . ':' . $code),
            ]);

            return ['id' => $id, 'time' => $now, 'deliver' => true];
        }, 3);

        if (isset($result['conflict'])) {
            return $this->problem('idempotency_conflict', 409);
        }
        if (isset($result['retry'])) {
            return $this->problem('rate_limited', 429)->header('Retry-After', (string) $result['retry']);
        }
        if ($result['pending'] ?? false) {
            return $this->problem('delivery_unavailable', 503)->header('Retry-After', (string) self::RESEND_DELAY);
        }
        if (isset($result['deliver'])) {
            try {
                Notification::route('mail', $input['email'])->notify(new IqVerificationCode($code, $mailer));
            } catch (\Throwable) {
                return $this->problem('delivery_unavailable', 503)->header('Retry-After', (string) self::RESEND_DELAY);
            }
            DB::table('iq_auth_challenges')->where('id', $result['id'])->update(['delivered_at' => now()->timestamp]);
        }

        return $this->result([
            'id' => $result['id'], 'delivery' => 'email',
            'expires_at' => $this->time($result['time'] + self::CODE_LIFETIME),
            'resend_at' => $this->time($result['time'] + self::RESEND_DELAY),
        ], 201);
    }

    /** Verify a six-digit code under the same row lock that counts failed attempts. */
    public function verifyEmail(Request $request, string $challengeId): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'code' => ['required', 'string', 'regex:/^[0-9]{6}$/D'],
            'challenge_verifier' => ['required', 'string', 'min:16', 'max:8192'],
        ]);
        $key = $this->requestKey($request);
        if ($key === null || $validator->fails()) {
            return $this->problem('invalid_request', 422);
        }

        $result = DB::transaction(function () use ($challengeId, $validator, $key): ?array {
            $input = $validator->validated();
            $row = DB::table('iq_auth_challenges')->where('id', $challengeId)->lockForUpdate()->first();
            $now = now()->timestamp;
            if (! $row || $now >= (int) $row->issued_at + self::CODE_LIFETIME
                || (int) $row->failures >= self::MAX_FAILURES
                || ! hash_equals($row->verifier_digest, hash('sha256', $input['challenge_verifier']))) {
                return null;
            }

            $attempt = $this->digest('verify', $row->id . ':' . $key);
            $matches = hash_equals($row->code_digest, $this->digest('code', $row->id . ':' . $input['code']));
            if ($row->verification_key !== null) {
                return $matches && $row->exchange_key === null && $now < (int) $row->proof_expires_at
                    && hash_equals($row->verification_key, $attempt)
                    ? $this->proof($row->id, $attempt, (int) $row->proof_expires_at)
                    : null;
            }
            if (! $matches) {
                DB::table('iq_auth_challenges')->where('id', $row->id)->increment('failures');

                return null;
            }

            $expires = $now + self::PROOF_LIFETIME;
            DB::table('iq_auth_challenges')->where('id', $row->id)->update([
                'proof_expires_at' => $expires, 'verification_key' => $attempt,
            ]);

            return $this->proof($row->id, $attempt, $expires);
        }, 3);

        return $result === null ? $this->problem('verification_failed', 409) : $this->result($result);
    }

    /** Consume proof with the retained verifier and installation identity. */
    public function exchange(Request $request, string $challengeId): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'exchange_proof' => ['required', 'string', 'min:16', 'max:8192'],
            'challenge_verifier' => ['required', 'string', 'min:16', 'max:8192'],
            'installation_uuid' => ['required', 'uuid'],
        ]);
        $key = $this->requestKey($request);
        if ($key === null || $validator->fails()) {
            return $this->problem('invalid_request', 422);
        }
        $digest = DB::table('iq_auth_challenges')->where('id', $challengeId)->value('account_digest');
        if (! is_string($digest)) {
            return $this->problem('verification_failed', 409);
        }

        try {
            $result = DB::transaction(function () use ($digest, $challengeId, $validator, $key): ?array {
                $this->lockAccount($digest);
                $input = $validator->validated();
                $row = DB::table('iq_auth_challenges')->where('id', $challengeId)->lockForUpdate()->first();
                $now = now()->timestamp;
                if (! $row || $row->verification_key === null || $now >= (int) $row->proof_expires_at
                    || ! hash_equals($row->installation_uuid, Str::lower($input['installation_uuid']))
                    || ! hash_equals($row->verifier_digest, hash('sha256', $input['challenge_verifier']))
                    || ! hash_equals($this->digest('proof', $row->id . ':' . $row->verification_key), $input['exchange_proof'])) {
                    return null;
                }

                $exchange = $this->digest('exchange', $row->id . ':' . $key);
                $token = $this->digest('bearer', $row->id . ':' . $exchange);
                if ($row->exchange_key !== null) {
                    return hash_equals($row->exchange_key, $exchange) ? $this->sessionPayload($row->id, $token) : null;
                }

                $identity = json_decode(Crypt::decryptString($row->identity), true, flags: JSON_THROW_ON_ERROR);
                $user = User::query()->whereRaw('LOWER(email) = ?', [$identity['email']])->lockForUpdate()->first();
                if ($user !== null && (! hash_equals(Str::lower($user->email), $identity['email'])
                    || ! $user->hasVerifiedEmail() || ! $user->tenant_id)) {
                    return null;
                }
                $sensitive = [];
                if ($identity['purpose'] === 'step_up') {
                    $parent = IqHumanSession::activeAdministrator(DB::table('iq_human_sessions')
                        ->where('challenge_id', $identity['parent_human_id'])->first());
                    $target = $parent ? $this->sensitiveTarget($parent, $identity) : null;
                    if (! $parent || ! $target || ! $user || (int) $parent->user_id !== $user->id) {
                        return null;
                    }
                    $sensitive = [
                        'sensitive_action' => $identity['action_id'], 'sensitive_target' => $target->id,
                        'sensitive_digest' => hash('sha256', $this->digest('commercial', $token)),
                        'sensitive_expires_at' => $now + 600,
                    ];
                }
                if ($user === null) {
                    if ($identity['purpose'] !== 'create_account') {
                        return null;
                    }
                    $name = Str::substr($identity['display_name'] ?? Str::before($identity['email'], '@'), 0, 255);
                    $tenant = Tenant::query()->create([
                        'tenant_name' => Str::substr($identity['tenant_name'] ?? $name . "'s Organization", 0, 255),
                    ]);
                    $user = User::query()->create([
                        'tenant_id' => $tenant->id, 'name' => $name, 'email' => $identity['email'],
                        'password' => Str::random(64), 'email_verified_at' => now(),
                    ]);
                    $user->roles()->syncWithoutDetaching([Role::firstOrCreate(['name' => 'admin'])->id]);
                    app(DeliverIqWebsiteAccountEmails::class)->welcome($user, $identity['site_url']);
                }
                DB::table('iq_human_sessions')->insert([
                    ...$sensitive,
                    'challenge_id' => $row->id, 'user_id' => $user->id, 'tenant_id' => $user->tenant_id,
                    'installation_uuid' => $row->installation_uuid, 'token_digest' => hash('sha256', $token),
                    'site_url' => $identity['site_url'],
                    'expires_at' => $now + self::SESSION_LIFETIME,
                ]);
                DB::table('iq_auth_challenges')->where('id', $row->id)->update([
                    'exchange_key' => $exchange, 'identity' => '',
                ]);

                return $this->sessionPayload($row->id, $token);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return $this->problem('verification_failed', 409);
        }

        return $result === null ? $this->problem('verification_failed', 409) : $this->result($result, 201);
    }

    /** Read current website activation using only the existing verified IQ human session. */
    public function accountStatus(Request $request): JsonResponse
    {
        $token = $request->bearerToken();
        if (! is_string($token) || ! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return $this->problem('forbidden', 403);
        }
        $id = DB::table('iq_human_sessions')->where('token_digest', hash('sha256', $token))->value('challenge_id');
        $state = is_string($id) ? $this->sessionPayload($id, $token) : null;

        return $state ? $this->result(['account' => $state['account']]) : $this->problem('forbidden', 403);
    }

    /** Issue a bounded website-only credential after an email-verified bootstrap. */
    public function rememberWebsiteVerification(Request $request, WebsiteSignInGrants $grants): JsonResponse
    {
        $token = $request->bearerToken();
        if (! is_string($token) || ! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return $this->problem('forbidden', 403);
        }
        $human = DB::table('iq_human_sessions')->where('token_digest', hash('sha256', $token))->first();
        if (! $human || ! $this->sessionPayload($human->challenge_id, $token)) {
            return $this->problem('forbidden', 403);
        }
        $user = User::query()->find($human->user_id);
        if (! $user) {
            return $this->problem('forbidden', 403);
        }

        $credential = $this->digest('website-verification', $human->challenge_id . ':' . $token);
        DB::table('iq_human_sessions')->where('challenge_id', $human->challenge_id)
            ->whereNull('revoked_at')->whereNull('website_revoked_at')->where('expires_at', '>', now()->timestamp)
            ->whereNull('website_token_digest')->update([
                'website_token_digest' => hash('sha256', $credential),
                'website_email_digest' => hash('sha256', Str::lower($user->email)),
                'website_expires_at' => (int) $human->expires_at - self::SESSION_LIFETIME + 7 * 86400,
            ]);
        $verification = $grants->websiteVerification($credential);
        if (! $verification) {
            return $this->problem('forbidden', 403);
        }

        $result = ['verification_token' => $credential, 'persistent' => true];
        if (! $request->boolean('persistent')) {
            // IQ 0.2.21 still requires this local cookie hint. The publisher never uses it as a verification deadline.
            $result['expires_at'] = $this->time((int) $verification->website_expires_at);
        }

        return $this->result($result, 201);
    }

    public function websiteVerificationStatus(Request $request, WebsiteSignInGrants $grants): JsonResponse
    {
        $token = $request->bearerToken();
        $record = is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)
            ? $grants->websiteVerification($token) : null;

        return $record ? $this->result(['verified' => true, 'persistent' => true]) : $this->problem('forbidden', 403);
    }

    public function forgetWebsiteVerification(Request $request, WebsiteSignInGrants $grants): JsonResponse
    {
        $token = $request->bearerToken();
        $record = is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)
            ? $grants->websiteVerification($token) : null;
        if (! $record) {
            return $this->problem('forbidden', 403);
        }
        DB::table('iq_human_sessions')->where('challenge_id', $record->challenge_id)
            ->whereNull('revoked_at')->update(['revoked_at' => now()->timestamp]);

        return $this->result(['revoked' => true]);
    }

    /** Authorize a browser that initiated IQ sign-in on Foomake. */
    public function issueWebsiteSignIn(Request $request, WebsiteSignInGrants $grants): JsonResponse
    {
        $token = $request->bearerToken();
        if (! is_string($token) || ! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return $this->problem('forbidden', 403);
        }
        $input = $request->validate([
            'challenge' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'origin' => ['required', 'string', 'max:300'],
            'rotate' => ['sometimes', 'boolean'],
        ]);
        if ($input['rotate'] ?? false) {
            $key = $this->requestKey($request);
            if ($key === null) {
                return $this->problem('invalid_request', 422);
            }
            $response = $grants->rotateWebsiteGrant($token, $input['challenge'], $input['origin'], $key);
            $status = $response['status'];
            unset($response['status']);

            return $status === 201 ? $this->result($response, 201)
                : $this->problem($status === 403 ? 'forbidden' : 'handoff_unavailable', $status);
        }
        $human = DB::table('iq_human_sessions')->where('token_digest', hash('sha256', $token))->first();
        $websiteOnly = ! $human;
        if ($websiteOnly) {
            $human = $grants->websiteVerification($token);
        }
        if (! $human || $human->website_revoked_at !== null || ($websiteOnly && $human->website_rotation_required)
            || (! $websiteOnly && ! $this->sessionPayload($human->challenge_id, $token))) {
            return $this->problem('forbidden', 403);
        }
        $grant = $grants->issueIq($human, $input['challenge'], $input['origin'], $websiteOnly);

        return $grant ? $this->result(['grant' => $grant, 'expires_in' => 60], 201)
            : $this->problem('handoff_unavailable', 409);
    }

    /** Revoke only the presented human session without changing installation or license state. */
    public function revoke(Request $request): JsonResponse
    {
        $token = $request->bearerToken();
        if ($this->requestKey($request) === null || ! is_string($token) || ! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return $this->problem('forbidden', 403);
        }
        $now = now()->timestamp;
        $session = DB::table('iq_human_sessions')->where('token_digest', hash('sha256', $token))->first();
        if ($session === null || (int) $session->expires_at <= $now) {
            return $this->problem('forbidden', 403);
        }
        DB::table('iq_human_sessions')->where('challenge_id', $session->challenge_id)
            ->whereNull('revoked_at')->update(['revoked_at' => $now]);

        return $this->result(['revoked' => true]);
    }

    /** Serialize the limited human bootstrap session using current identity and tenancy. */
    private function sessionPayload(string $id, string $token): ?array
    {
        $session = DB::table('iq_human_sessions')->where('challenge_id', $id)->first();
        $user = $session ? User::query()->find($session->user_id) : null;
        if (! $user || ! $user->hasVerifiedEmail() || (int) $user->tenant_id !== (int) $session->tenant_id
            || $session->revoked_at !== null || now()->timestamp >= (int) $session->expires_at) {
            return null;
        }

        $data = [
            'access_token' => $token, 'expires_at' => $this->time((int) $session->expires_at), 'context_id' => $id,
            'scopes' => ['account:bootstrap'],
            'account' => [
                'user_id' => (string) $user->id, 'tenant_id' => (string) $session->tenant_id,
                'email_verified' => true, 'permissions' => [], 'product_grants' => [],
                'website_activation_status' => $user->websiteActivationStatus(),
            ],
        ];
        if ($session->sensitive_action !== null && $session->sensitive_consumed_at === null
            && now()->timestamp < (int) $session->sensitive_expires_at) {
            $data += [
                'commercial_authorization' => $this->digest('commercial', $token),
                'authorized_action' => $session->sensitive_action, 'target_ref' => $session->sensitive_target,
                'authorization_expires_at' => $this->time((int) $session->sensitive_expires_at),
            ];
        }

        return $data;
    }

    /** Serialize request budgets and first registration for the normalized email address. */
    private function lockAccount(string $digest): void
    {
        // Take the write lock directly so simultaneous requests do not upgrade shared locks.
        DB::table('iq_auth_accounts')->upsert([['digest' => $digest]], ['digest'], ['digest']);
    }

    /** Return the same proof on an authorized retry until it is exchanged. */
    private function proof(string $id, string $key, int $expires): array
    {
        return ['exchange_proof' => $this->digest('proof', $id . ':' . $key), 'expires_at' => $this->time($expires)];
    }

    /** Find only the authorized, current target in this human installation context. */
    private function sensitiveTarget(object $human, array $intent): ?object
    {
        $billingEnabled = app()->environment(['local', 'testing']) || CommercialStripeBilling::liveMode();
        if ($intent['action_id'] === 'confirmBillingChange') {
            $site = IqHumanSession::billingInstallation($human);

            return $billingEnabled && $site ? DB::table('iq_billing_changes')
                ->where('id', $intent['target_ref'])->where('tenant_id', $human->tenant_id)->where('user_id', $human->user_id)
                ->where('installation_id', $site->id)->where('connection_revision', $site->connection_revision)
                ->where('state', 'quote')->where('expires_at', '>', now()->timestamp)->first() : null;
        }
        if (in_array($intent['action_id'], ['listSubscriptions', 'listBillingDocuments', 'createBillingPortal'], true)) {
            $tenant = (string) $human->tenant_id;

            return $billingEnabled && $intent['target_ref'] === $tenant
                && IqHumanSession::billingInstallation($human) ? (object) ['id' => $tenant] : null;
        }
        if (in_array($intent['action_id'], ['getAgencyPortfolio', 'listClients'], true)) {
            $tenant = (string) $human->tenant_id;

            return app()->environment(['local', 'testing']) && $intent['target_ref'] === $tenant
                && IqHumanSession::agencyManagementInstallation($human) ? (object) ['id' => $tenant] : null;
        }
        if ($intent['action_id'] === 'createClient') {
            $site = IqHumanSession::agencyManagementInstallation($human);

            return app()->environment(['local', 'testing']) && $site ? IqHumanSession::agencyClientIntents($human, $site)
                ->where('id', $intent['target_ref'])->whereNull('accepted_at')->first() : null;
        }
        if (in_array($intent['action_id'], ['getSitePriority', 'putSitePriority'], true)) {
            return app()->environment(['local', 'testing']) && $intent['target_ref'] === 'foomake-referrals'
                && IqHumanSession::billingInstallation($human)
                && DB::table('commercial_billing_agreements')->where('tenant_id', $human->tenant_id)
                    ->where('product_id', 'foomake-referrals-pro')->exists()
                ? (object) ['id' => 'foomake-referrals'] : null;
        }
        if ($intent['action_id'] === 'changeSiteAssignment') {
            return app()->environment(['local', 'testing']) && IqHumanSession::agencyManagementInstallation($human)
                ? DB::table('iq_installations')->where('tenant_id', $human->tenant_id)
                    ->where('id', $intent['target_ref'])->first() : null;
        }
        if (in_array($intent['action_id'], ['createHandover', 'getHandover', 'acceptHandover'], true)) {
            if (! app()->environment(['local', 'testing'])) {
                return null;
            }
            if ($intent['action_id'] === 'acceptHandover') {
                return IqHandoverController::recipientInvitation($human, $intent['target_ref']);
            }
            if (! IqHumanSession::agencyManagementInstallation($human)) {
                return null;
            }

            return $intent['action_id'] === 'createHandover'
                ? DB::table('iq_installations')->where('id', $intent['target_ref'])->where('tenant_id', $human->tenant_id)
                    ->whereNotNull('agency_client_id')->first()
                : DB::table('iq_client_handovers')->where('id', $intent['target_ref'])->where('source_tenant_id', $human->tenant_id)->first();
        }
        if (in_array($intent['action_id'], ['startDomainMigration', 'endDomainMigration'], true)) {
            if (! app()->environment(['local', 'testing']) || ! IqDomainMigrationController::management($human)) {
                return null;
            }
            $table = $intent['action_id'] === 'startDomainMigration' ? 'iq_installations' : 'iq_domain_migrations';

            return DB::table($table)->where('id', $intent['target_ref'])->where('tenant_id', $human->tenant_id)->first();
        }
        if ($intent['action_id'] === 'putUpdatePolicy') {
            return IqSiteUpdatePolicyController::target($human, $intent['target_ref'], 'foomake-referrals');
        }
        $installation = DB::table('iq_installations')->where('tenant_id', $human->tenant_id)
            ->where('installation_uuid', $human->installation_uuid)->whereNull('revoked_at');
        if ($intent['action_id'] === 'revokeInstallationCredential') {
            return $installation->where('id', $intent['target_ref'])->first();
        }
        $checkoutEnabled = app()->environment(['local', 'testing']) || CommercialStripeBilling::liveSalesEnabled();
        if ($checkoutEnabled && $intent['action_id'] === 'startCheckout') {
            $quote = DB::table('iq_checkout_quotes')->where('id', $intent['target_ref'])
                ->where('tenant_id', $human->tenant_id)->where('user_id', $human->user_id)
                ->where('installation_uuid', $human->installation_uuid)->whereNull('checkout_closed_at')
                ->where('expires_at', '>', now()->timestamp)->first();
            if ($quote?->handover_id !== null) {
                $handover = IqHandoverController::recipientInvitation($human, $quote->handover_id);

                return $handover && $handover->accepted_at !== null ? $quote : null;
            }
        }
        if (! $checkoutEnabled || ! IqHumanSession::billingInstallation($human)) {
            return null;
        }

        return DB::table('iq_checkout_quotes')->where('id', $intent['target_ref'])
            ->where('tenant_id', $human->tenant_id)->where('user_id', $human->user_id)
            ->where('installation_uuid', $human->installation_uuid)->whereNull('checkout_closed_at')
            ->where('expires_at', '>', now()->timestamp)->first();
    }

    /** Validate the transport idempotency key before hashing or looking up state. */
    private function requestKey(Request $request): ?string
    {
        $key = $request->header('Idempotency-Key');

        return is_string($key) && preg_match('/^[!-~]{16,128}$/D', $key) ? $key : null;
    }

    /** Separate each secret derivation purpose and keep low-entropy codes out of the database. */
    private function digest(string $purpose, string $value): string
    {
        $key = (string) config('app.key');
        abort_if($key === '', 503);

        return hash_hmac('sha256', 'foomake:iq:' . $purpose . ':' . $value, $key);
    }

    /** Render the shared timestamp format. */
    private function time(int $time): string
    {
        return Carbon::createFromTimestampUTC($time)->toIso8601String();
    }

    /** Prevent caching any challenge or credential response. */
    private function result(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'no-store']);
    }

    /** Return an enumeration-safe error using the shared Problem fields. */
    private function problem(string $code, int $status): JsonResponse
    {
        return $this->result([
            'code' => $code,
            'message' => 'IQ could not complete verification. Check the request or try again later.',
            'request_id' => (string) Str::uuid(),
        ], $status);
    }
}
