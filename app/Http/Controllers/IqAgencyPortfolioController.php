<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Billing\CommercialStripeBilling;
use App\Support\Billing\IqHumanSession;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;

/** Provide scoped publisher operations for an authorized agency installation. */
final class IqAgencyPortfolioController extends Controller
{
    /** List client labels owned by the current agency. */
    public function clients(Request $request): JsonResponse
    {
        return $this->read($request, 'listClients', 'iq_agency_clients', ['id', 'name']);
    }

    /** Draft an immutable client label before the separate email challenge. */
    public function createClientIntent(Request $request): JsonResponse
    {
        return $this->clientRegistration($request, false);
    }

    /** Register the exact client label authorized by email. */
    public function createClient(Request $request): JsonResponse
    {
        return $this->clientRegistration($request, true);
    }

    /** Serialize registration with the approving session and installation generation. */
    private function clientRegistration(Request $request, bool $confirm): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        $human = IqHumanSession::administrator($request);
        $proof = $request->header('X-Commercial-Authorization');
        abort_unless($human && is_string($proof) && preg_match('/^[a-f0-9]{64}$/D', $proof), 403);
        $key = $request->header('Idempotency-Key');
        $input = $request->validate(['name' => ['required', 'string', 'max:4000', 'not_regex:/[\x00-\x1F\x7F]/u']]);
        abort_unless(count($request->all()) === 1 && is_string($key) && preg_match('/^[!-~]{16,128}$/D', $key), 422);
        $payload = DB::transaction(function () use ($confirm, $human, $proof, $input, $key): array {
            $sessions = DB::table('iq_human_sessions')->where('challenge_id', $human->challenge_id);
            $session = IqHumanSession::activeAdministrator($sessions->lockForUpdate()->first());
            $management = $session ? IqHumanSession::agencyManagementInstallation($session) : null;
            $now = now()->timestamp;
            abort_unless($management && $session->sensitive_action === ($confirm ? 'createClient' : 'listClients')
                && $session->sensitive_target === ($confirm ? $key : (string) $session->tenant_id)
                && (int) $session->sensitive_expires_at > $now
                && hash_equals((string) $session->sensitive_digest, hash('sha256', $proof)), 403);
            $site = DB::table('iq_installations')->where('id', $management->id)->lockForUpdate()->first();
            abort_unless($site && $site->revoked_at === null && $site->agency_client_id === null
                && (int) $site->tenant_id === (int) $session->tenant_id
                && (int) $site->connection_revision === (int) $management->connection_revision
                && (int) $site->agency_management_revision === (int) $site->connection_revision, 403);
            $intents = IqHumanSession::agencyClientIntents($session, $site);
            if ($confirm) {
                $intent = (clone $intents)->where('id', $key)->lockForUpdate()->first();
                abort_unless($intent, 403);
                abort_unless(hash_equals($intent->name, $input['name']), 409);
                if ($intent->accepted_at !== null) {
                    abort_unless($session->sensitive_consumed_at !== null && $session->sensitive_idempotency === $intent->request_digest, 409);
                } else {
                    abort_if($session->sensitive_consumed_at !== null, 409);
                    DB::table('iq_agency_clients')->insert(['id' => $intent->id, 'tenant_id' => $session->tenant_id, 'name' => $intent->name]);
                    $intents->where('id', $intent->id)->update(['accepted_at' => $now]);
                    $sessions->update(['sensitive_consumed_at' => $now, 'sensitive_idempotency' => $intent->request_digest]);
                }

                return ['id' => $intent->id, 'name' => $intent->name];
            }

            abort_if($session->sensitive_consumed_at !== null, 403);
            $digest = hash('sha256', json_encode([
                (int) $session->tenant_id, (int) $session->user_id, $site->id, (int) $site->connection_revision, $key,
            ], JSON_THROW_ON_ERROR));
            $intent = DB::table('iq_agency_client_intents')->where('request_digest', $digest)->lockForUpdate()->first();
            if ($intent === null) {
                $record = ['id' => (string) Str::uuid(), 'tenant_id' => $session->tenant_id, 'user_id' => $session->user_id,
                    'installation_id' => $site->id, 'connection_revision' => $site->connection_revision,
                    'name' => $input['name'], 'request_digest' => $digest, 'expires_at' => $now + 600];
                DB::table('iq_agency_client_intents')->insert($record);
                $intent = (object) $record;
            }
            abort_unless((int) $intent->expires_at > $now && hash_equals($intent->name, $input['name']), 409);

            return ['id' => $intent->id, 'name' => $intent->name,
                'expires_at' => Carbon::createFromTimestampUTC((int) $intent->expires_at)->toIso8601String()];
        }, 3);

        return response()->json($payload, 201, ['Cache-Control' => 'private, no-store']);
    }

    /** List websites and product assignments in the currently authorized portfolio. */
    public function portfolio(Request $request): JsonResponse
    {
        return $this->read($request, 'getAgencyPortfolio', 'iq_installations', [
            'id', 'site_url', 'environment', 'agency_client_id', 'connection_revision', 'website_revision', 'revoked_at',
        ]);
    }

    /** Allocate, release or transfer a paid product seat within the current agency. */
    public function moveAssignment(Request $request, string $siteId, string $productId): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        $human = IqHumanSession::administrator($request);
        $proof = $request->header('X-Commercial-Authorization');
        abort_unless($human && is_string($proof) && preg_match('/^[a-f0-9]{64}$/D', $proof), 403);
        $input = $request->validate([
            'action' => ['required', 'in:activate,reactivate,deactivate,transfer'],
            'expected_revision' => ['required', 'integer', 'min:0'],
            'destination_site_id' => ['required_if:action,transfer', 'prohibited_unless:action,transfer', 'uuid'],
            'reason' => ['sometimes', 'string', 'min:1', 'max:4000'],
        ]);
        $key = $request->header('Idempotency-Key');
        $destinationId = $input['destination_site_id'] ?? $siteId;
        abort_unless($productId === 'foomake-referrals' && ($input['action'] !== 'transfer' || $siteId !== $destinationId)
            && count($input) === count($request->all()) && is_string($key) && preg_match('/^[!-~]{16,128}$/D', $key), 422);
        $operation = DB::transaction(function () use ($human, $siteId, $destinationId, $input, $proof, $key): object {
            $sessions = DB::table('iq_human_sessions')->where('challenge_id', $human->challenge_id);
            $session = IqHumanSession::activeAdministrator($sessions->lockForUpdate()->first());
            $management = $session ? IqHumanSession::agencyManagementInstallation($session) : null;
            $now = now()->timestamp;
            abort_unless($management && $session->sensitive_action === 'changeSiteAssignment'
                && $session->sensitive_target === $siteId && (int) $session->sensitive_expires_at > $now
                && hash_equals((string) $session->sensitive_digest, hash('sha256', $proof)), 403);
            $selection = [$siteId, $destinationId, (int) $input['expected_revision'], $input['reason'] ?? null];
            if ($input['action'] !== 'transfer') {
                $selection[] = $input['action'];
            }
            $fingerprint = hash('sha256', json_encode($selection, JSON_THROW_ON_ERROR));
            $requestDigest = hash('sha256', $session->tenant_id . ':' . $session->user_id . ':' . $management->id . ':' . $key);
            $agreement = DB::table('commercial_billing_agreements')->where('tenant_id', $session->tenant_id)
                ->where('product_id', 'foomake-referrals-pro')->lockForUpdate()->first();
            abort_unless($agreement, 403);
            $operations = DB::table('iq_agency_site_operations');
            $existing = (clone $operations)->where('request_digest', $requestDigest)->lockForUpdate()->first();
            if ($existing) {
                abort_unless(hash_equals($existing->body_digest, $fingerprint)
                    && (int) $existing->management_revision === (int) $management->connection_revision, 409);

                return $existing;
            }
            abort_if($session->sensitive_consumed_at !== null, 409);
            $sites = DB::table('iq_installations')->where('tenant_id', $session->tenant_id)
                ->whereIn('id', [$siteId, $destinationId, $management->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lockedManagement = $sites->get($management->id);
            abort_unless($sites->has($siteId) && $sites->has($destinationId) && $lockedManagement
                && $lockedManagement->revoked_at === null && $lockedManagement->agency_client_id === null
                && (int) $lockedManagement->connection_revision === (int) $management->connection_revision
                && (int) $lockedManagement->agency_management_revision === (int) $management->connection_revision, 403);
            abort_if(IqHandoverController::assignmentLocked($sites[$siteId])
                || IqHandoverController::assignmentLocked($sites[$destinationId]), 409);
            abort_if(IqDomainMigrationController::activeMoves((int) $session->tenant_id, [$siteId, $destinationId], $now)
                ->lockForUpdate()->first(), 409, 'Close the domain migration before changing its allocation.');
            $activePeriod = (int) $agreement->paid_through > $now || CommercialStripeBilling::graceEndsAt($agreement, $now) > $now;
            abort_unless($activePeriod || $input['action'] === 'deactivate', 409);
            $reduction = CommercialStripeBilling::pendingSeatReduction($agreement, true);
            abort_if($reduction !== null && $reduction['effective_at'] <= $now, 409, 'The renewal is being reconciled.');
            $rows = DB::table('iq_commercial_allocations')->where('agreement_id', $agreement->id);
            $source = (clone $rows)->where('installation_id', $siteId)->lockForUpdate()->first();
            $assigned = $source !== null && $source->deactivated_at === null;
            abort_unless((int) ($source->assignment_revision ?? 0) === (int) $input['expected_revision'], 409);
            abort_unless(match ($input['action']) {
                'activate' => $source === null,
                'reactivate' => $source !== null && ! $assigned,
                default => $assigned,
            }, 409);
            if ($input['action'] !== 'deactivate') {
                $destination = $sites[$destinationId];
                abort_unless($destination->revoked_at === null, 409);
                $target = (clone $rows)->where('installation_id', $destinationId)->lockForUpdate()->first();
                abort_if($target && $target->deactivated_at === null, 409);
                $production = $destination->environment === 'production';
                $count = CommercialStripeBilling::seatAllocations($agreement)
                    ->where('site.id', '!=', $siteId)->where('site.environment', $production ? '=' : '!=', 'production')
                    ->lockForUpdate()->pluck('site.id')->count();
                $limit = $production ? (int) $agreement->quantity : ($reduction['quantity'] ?? (int) $agreement->quantity) * 10;
                abort_if($count >= $limit, 409, 'No seat is available for this environment.');
            }
            $revision = CommercialStripeBilling::nextAllocationRevision($agreement);
            if ($assigned) {
                (clone $rows)->where('installation_id', $siteId)->update(['deactivated_at' => $now, 'assignment_revision' => $revision]);
            }
            if ($input['action'] !== 'deactivate') {
                DB::table('iq_commercial_allocations')->upsert([[
                    'agreement_id' => $agreement->id, 'installation_id' => $destinationId,
                    'issued_at' => $now, 'assignment_revision' => $revision, 'deactivated_at' => null,
                    'priority_position' => $assigned && $sites[$siteId]->environment === $sites[$destinationId]->environment
                        ? $source->priority_position : $revision,
                ]], ['agreement_id', 'installation_id'], ['issued_at', 'assignment_revision', 'deactivated_at', 'priority_position']);
            }

            $record = ['id' => (string) Str::uuid(), 'tenant_id' => $session->tenant_id, 'user_id' => $session->user_id,
                'management_id' => $management->id, 'management_revision' => $management->connection_revision,
                'site_id' => $siteId, 'destination_id' => $destinationId, 'agreement_id' => $agreement->id,
                'request_digest' => $requestDigest, 'body_digest' => $fingerprint, 'effective_at' => $now];
            $operations->insert($record);
            $sessions->update(['sensitive_consumed_at' => $now, 'sensitive_idempotency' => $requestDigest]);

            return (object) $record;
        }, 3);

        return $this->operationResponse($operation, 202);
    }

    /** Read the complete production order for the existing product-specific IQ editor. */
    public function sitePriority(Request $request, string $productId): JsonResponse
    {
        return $this->priority($request, $productId, false);
    }

    /** Save an exact revisioned permutation under the product allowance lock. */
    public function saveSitePriority(Request $request, string $productId): JsonResponse
    {
        return $this->priority($request, $productId, true);
    }

    /** Resolve fresh actor scope, priority state and idempotency together. */
    private function priority(Request $request, string $productId, bool $write): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']) && $productId === 'foomake-referrals', 404);
        $human = IqHumanSession::administrator($request);
        $proof = $request->header('X-Commercial-Authorization');
        abort_unless($human && is_string($proof) && preg_match('/^[a-f0-9]{64}$/D', $proof), 403);
        $input = $write ? $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'ordered_site_ids' => ['present', 'array', 'list', 'max:250'],
            'ordered_site_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
        ]) : [];
        $key = $request->header('Idempotency-Key');
        abort_if($write && (count($request->all()) !== 2 || ! is_string($key) || ! preg_match('/^[!-~]{16,128}$/D', $key)), 422);
        $result = DB::transaction(function () use ($human, $proof, $write, $input, $key, $productId): array {
            $sessions = DB::table('iq_human_sessions')->where('challenge_id', $human->challenge_id);
            $session = IqHumanSession::activeAdministrator($sessions->lockForUpdate()->first());
            $site = $session ? IqHumanSession::billingInstallation($session) : null;
            $now = now()->timestamp;
            abort_unless($site && $session->sensitive_action === ($write ? 'putSitePriority' : 'getSitePriority')
                && $session->sensitive_target === $productId && (int) $session->sensitive_expires_at > $now
                && hash_equals((string) $session->sensitive_digest, hash('sha256', $proof)), 403);
            $agreement = DB::table('commercial_billing_agreements')->where('tenant_id', $session->tenant_id)
                ->where('product_id', 'foomake-referrals-pro')->lockForUpdate()->first();
            abort_unless($agreement, 403);
            $lockedSite = DB::table('iq_installations')->where('id', $site->id)->lockForUpdate()->first();
            abort_unless($lockedSite && $lockedSite->revoked_at === null && $lockedSite->agency_client_id === null
                && (int) $lockedSite->connection_revision === (int) $site->connection_revision
                && $lockedSite->agency_management_revision === $site->agency_management_revision, 403);
            $sites = CommercialStripeBilling::seatAllocations($agreement)->where('site.environment', 'production')
                ->lockForUpdate()->get(['site.id', 'site.site_url']);
            $ordered = $sites->pluck('id')->all();
            $labels = $sites->mapWithKeys(static fn (object $row): array => [$row->id => $row->site_url])->all();
            $payload = ['ordered_site_ids' => $ordered, 'revision' => (int) $agreement->allocation_revision,
                'site_labels' => (object) $labels];
            $reduction = CommercialStripeBilling::pendingSeatReduction($agreement, true);
            if ($reduction !== null) {
                $payload['effective_at'] = Carbon::createFromTimestampUTC($reduction['effective_at'])->toIso8601String();
                $payload['retained_production_sites'] = $reduction['quantity'];
            }
            if (! $write) {
                return $payload;
            }
            $digest = hash('sha256', json_encode(['priority', $session->tenant_id, $session->user_id, $site->id, $key], JSON_THROW_ON_ERROR));
            $fingerprint = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
            $operations = DB::table('iq_agency_site_operations');
            $prior = (clone $operations)->where('request_digest', $digest)->lockForUpdate()->first();
            if ($prior) {
                abort_unless(hash_equals($prior->body_digest, $fingerprint)
                    && (int) $prior->management_revision === (int) $site->connection_revision, 409);

                return json_decode($prior->response, true, flags: JSON_THROW_ON_ERROR);
            }
            abort_if($session->sensitive_consumed_at !== null || (int) $input['revision'] !== $payload['revision']
                || ($reduction !== null && $reduction['effective_at'] <= $now)
                || count($input['ordered_site_ids']) !== count($ordered) || array_diff($input['ordered_site_ids'], $ordered), 409);
            $payload['ordered_site_ids'] = $input['ordered_site_ids'];
            $payload['revision'] = CommercialStripeBilling::nextAllocationRevision($agreement);
            foreach ($payload['ordered_site_ids'] as $index => $id) {
                DB::table('iq_commercial_allocations')->where('agreement_id', $agreement->id)->where('installation_id', $id)
                    ->update(['priority_position' => $index]);
            }
            $operations->insert(['id' => (string) Str::uuid(), 'tenant_id' => $session->tenant_id, 'user_id' => $session->user_id,
                'management_id' => $site->id, 'management_revision' => $site->connection_revision, 'site_id' => $site->id,
                'destination_id' => $site->id, 'agreement_id' => $agreement->id, 'body_digest' => $fingerprint,
                'request_digest' => $digest, 'effective_at' => $now, 'response' => json_encode($payload, JSON_THROW_ON_ERROR)]);
            $sessions->update(['sensitive_consumed_at' => $now, 'sensitive_idempotency' => $digest]);

            return $payload;
        }, 3);

        return response()->json($result, 200, ['Cache-Control' => 'private, no-store']);
    }

    /** Scope transfer status to the initiating administrator and the current trusted connection. */
    public function siteOperation(Request $request, string $siteId, string $operationId): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        $human = IqHumanSession::administrator($request);
        $management = $human ? IqHumanSession::agencyManagementInstallation($human) : null;
        abort_unless($management, 403);
        $operation = DB::table('iq_agency_site_operations')->where('id', $operationId)->where('site_id', $siteId)
            ->where('tenant_id', $human->tenant_id)->where('user_id', $human->user_id)
            ->where('management_id', $management->id)->where('management_revision', $management->connection_revision)->first();
        abort_unless($operation, 403);

        return $this->operationResponse($operation, 200);
    }

    /** The public operation result omits internal billing, client and identity references. */
    private function operationResponse(object $operation, int $status): JsonResponse
    {
        return response()->json(['id' => $operation->id, 'state' => 'succeeded',
            'effective_at' => Carbon::createFromTimestampUTC((int) $operation->effective_at)->toIso8601String()],
            $status, ['Cache-Control' => 'private, no-store']);
    }

    /** Bind each read and cursor to one current agency actor and trusted connection. */
    private function read(Request $request, string $action, string $table, array $columns): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        $human = IqHumanSession::administrator($request);
        $proof = $request->header('X-Commercial-Authorization');
        $now = now()->timestamp;
        abort_unless($human && is_string($proof) && $human->sensitive_action === $action
            && (string) $human->sensitive_target === (string) $human->tenant_id
            && (int) $human->sensitive_expires_at > $now && $human->sensitive_consumed_at === null
            && hash_equals((string) $human->sensitive_digest, hash('sha256', $proof)), 403);
        $site = IqHumanSession::agencyManagementInstallation($human);
        abort_unless($site, 403);
        $input = $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:250'], 'cursor' => ['sometimes', 'string', 'max:4000']]);
        $limit = (int) ($input['limit'] ?? 25);
        $binding = [$action, (int) $human->tenant_id, (int) $human->user_id, $site->id, (int) $site->connection_revision];
        $after = isset($input['cursor']) ? $this->decodeCursor($input['cursor'], $binding, $now) : null;
        $page = DB::table($table)->where('tenant_id', $human->tenant_id)
            ->when($after, static fn (Builder $query) => $query->where('id', '>', $after))
            ->orderBy('id')->limit($limit + 1)->get($columns);
        $rows = $page->take($limit);
        $items = $action === 'getAgencyPortfolio' ? $this->sites((int) $human->tenant_id, $rows->all(), $now) : $rows->all();
        $response = ['items' => $items];
        if ($page->count() > $limit) {
            $response['next_cursor'] = Crypt::encryptString(json_encode([
                'scope' => $binding, 'after' => $rows->last()->id, 'expires' => (int) $human->sensitive_expires_at,
            ], JSON_THROW_ON_ERROR));
        }

        return response()->json($response, 200, ['Cache-Control' => 'private, no-store']);
    }

    /** Reject a replayed, modified or foreign cursor before reading agency data. */
    private function decodeCursor(string $cursor, array $binding, int $now): string
    {
        $decoded = base64_decode($cursor, true);
        abort_unless($decoded !== false && base64_encode($decoded) === $cursor, 422);
        try {
            $contents = json_decode(Crypt::decryptString($cursor), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException | JsonException) {
            abort(422, 'The agency cursor is invalid.');
        }
        abort_unless(($contents['scope'] ?? null) === $binding && ($contents['expires'] ?? 0) > $now
            && is_string($contents['after'] ?? null) && Str::isUuid($contents['after']), 422);

        return $contents['after'];
    }

    /** Build the existing Site representation without billing identifiers or installation credentials. */
    private function sites(int $tenant, array $rows, int $now): array
    {
        $assignments = DB::table('iq_commercial_allocations as allocation')
            ->join('commercial_billing_agreements as agreement', 'agreement.id', '=', 'allocation.agreement_id')
            ->where('agreement.tenant_id', $tenant)->whereIn('allocation.installation_id', array_column($rows, 'id'))
            ->orderBy('agreement.product_id')
            ->get(['allocation.installation_id', 'allocation.assignment_revision', 'agreement.product_id', 'agreement.paid_through',
                'agreement.renewal_failure_invoice_id', 'agreement.renewal_failure_first_at', 'agreement.renewal_failure_period_end',
                'agreement.cancel_at_period_end', 'agreement.renewal_cutoff_canceled_at', 'allocation.deactivated_at'])->groupBy('installation_id');
        $agreement = DB::table('commercial_billing_agreements')->where('tenant_id', $tenant)
            ->where('product_id', 'foomake-referrals-pro')->first();
        $allocatable = (int) ($agreement->paid_through ?? 0) > $now || CommercialStripeBilling::graceEndsAt($agreement, $now) > $now;

        $reduction = $agreement ? CommercialStripeBilling::pendingSeatReduction($agreement) : null;
        $scheduled = $reduction === null ? [] : CommercialStripeBilling::seatAllocations($agreement)
            ->where('site.environment', 'production')->pluck('site.id')->slice($reduction['quantity'])->all();

        $migrations = IqDomainMigrationController::activeMoves($tenant, array_column($rows, 'id'), $now)->get();
        $migrating = [];
        foreach ($migrations as $migration) {
            $migrating[$migration->source_id] = $migrating[$migration->destination_id] = IqDomainMigrationController::descriptor($migration);
        }

        return array_map(static function (object $row) use ($assignments, $now, $allocatable, $reduction, $scheduled, $migrating): array {
            $records = $assignments->get($row->id, collect());
            $products = $records->whereNull('deactivated_at')->values()->map(static function (object $record) use ($row, $now, $reduction, $scheduled): array {
                $active = (int) $record->paid_through > $now || CommercialStripeBilling::graceEndsAt($record, $now) > $now;

                $transition = $record->product_id === 'foomake-referrals-pro' && in_array($row->id, $scheduled, true)
                    ? ['scheduled_state' => 'deactivated',
                        'effective_at' => Carbon::createFromTimestampUTC($reduction['effective_at'])->toIso8601String()] : [];

                return $transition + ['product_id' => $record->product_id === 'foomake-referrals-pro' ? 'foomake-referrals' : $record->product_id,
                    'slug' => $record->product_id,
                    'assignment_revision' => (int) $record->assignment_revision,
                    'state' => $record->deactivated_at !== null || $row->revoked_at !== null ? 'deactivated' : ($active ? 'active' : 'suspended')];
            })->all();
            $view = ['id' => $row->id, 'site_url' => $row->site_url, 'environment' => $row->environment,
                'proof_state' => $row->revoked_at === null ? 'verified' : 'rejected',
                'website_revision' => (int) ($row->website_revision ?? $row->connection_revision), 'products' => $products];
            if ($row->agency_client_id !== null) {
                $view['client_id'] = $row->agency_client_id;
            }
            $referrals = $records->firstWhere('product_id', 'foomake-referrals-pro');
            if (isset($migrating[$row->id])) {
                $view['active_migration'] = $migrating[$row->id];
            }
            if ($allocatable && ! isset($migrating[$row->id]) && $row->revoked_at === null && ($referrals === null || $referrals->deactivated_at !== null)) {
                $view['assignable_products'] = [['product_id' => 'foomake-referrals',
                    'assignment_revision' => (int) ($referrals->assignment_revision ?? 0)]];
            }

            return $view;
        }, $rows);
    }
}
