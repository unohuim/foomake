<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Billing\CommercialStripeBilling;
use App\Support\Billing\IqDeclaredSite;
use App\Support\Billing\IqHumanSession;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** Move declared sites without contacting merchant domains or consuming another paid seat. */
final class IqDomainMigrationController extends Controller
{
    /** Scope direct owners and trusted agency administrators independently from local WordPress permissions. */
    public static function management(object $human): ?object
    {
        $agency = DB::table('tenants')->where('id', $human->tenant_id)->value('iq_agency_enabled');

        return $agency ? IqHumanSession::agencyManagementInstallation($human) : IqHumanSession::billingInstallation($human);
    }

    /** Reserve one set of allocations for independently connected old and new domains. */
    public function start(Request $request, string $siteId): JsonResponse
    {
        $human = $this->human($request);
        $input = $request->validate([
            'new_site_url' => ['required', 'string', 'max:2048'],
            'destination_site_id' => ['required_without:new_installation_uuid', 'uuid'],
            'new_installation_uuid' => ['required_without:destination_site_id', 'uuid'],
            'product_ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'product_ids.*' => ['required', 'string', 'max:128', 'distinct'],
            'expected_website_revision' => ['required', 'integer', 'min:0'],
            'expected_assignment_revisions' => ['required', 'array', 'min:1', 'max:100'],
            'expected_assignment_revisions.*' => ['required', 'integer', 'min:0'],
        ]);
        $products = $input['product_ids'];
        sort($products, SORT_STRING);
        $revisions = $input['expected_assignment_revisions'];
        ksort($revisions, SORT_STRING);
        $destinationUrl = IqDeclaredSite::canonical($input['new_site_url']);
        abort_unless($destinationUrl && count($request->all()) === 5 && $products === array_keys($revisions), 422);
        $key = $this->key($request);
        $operation = DB::transaction(function () use ($request, $human, $siteId, $destinationUrl, $input, $products, $revisions, $key): object {
            [$session, $management] = $this->approved($request, $human, 'startDomainMigration', $siteId);
            $digest = $this->digest($session, $management, 'start:' . $siteId, $key);
            $destinationField = isset($input['destination_site_id']) ? 'id' : 'installation_uuid';
            $destinationRef = Str::lower($input['destination_site_id'] ?? $input['new_installation_uuid']);
            $body = hash('sha256', json_encode([
                $destinationUrl, $destinationField, $destinationRef, (int) $input['expected_website_revision'], array_map('intval', $revisions),
            ], JSON_THROW_ON_ERROR));
            $slugs = array_map(static fn (string $id): string => $id === 'foomake-referrals' ? 'foomake-referrals-pro' : $id, $products);
            abort_unless(count(array_unique($slugs)) === count($products), 422);
            $agreements = DB::table('commercial_billing_agreements')->where('tenant_id', $session->tenant_id)
                ->whereIn('product_id', $slugs)->orderBy('id')->lockForUpdate()->get()->keyBy('product_id');
            abort_unless($agreements->count() === count($products), 403);
            $destination = DB::table('iq_installations')->where('tenant_id', $session->tenant_id)
                ->where($destinationField, $destinationRef)->where('site_url', $destinationUrl)->first();
            abort_unless($destination && $destination->id !== $siteId, 403);
            $sites = DB::table('iq_installations')->where('tenant_id', $session->tenant_id)
                ->whereIn('id', [$siteId, $destination->id, $management->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $sites->get($siteId);
            $destination = $sites->get($destination->id);
            $this->assertManagement($sites->get($management->id), $management);
            abort_unless($source && $destination && $destination->revoked_at === null && $destination->site_url === $destinationUrl
                && $destination->{$destinationField} === $destinationRef
                && ($destination->agency_client_id === null || $destination->agency_client_id === $source->agency_client_id)
                && ($source->agency_client_id === null || $destination->agency_management_revision === null), 403);
            $rows = DB::table('iq_domain_migrations');
            $prior = (clone $rows)->where('request_digest', $digest)->lockForUpdate()->first();
            if ($prior) {
                abort_unless(hash_equals($prior->body_digest, $body), 409);

                return $prior;
            }
            abort_if(IqHandoverController::assignmentLocked($source) || IqHandoverController::assignmentLocked($destination), 409);
            abort_if($session->sensitive_consumed_at !== null, 409);
            abort_unless($source->environment === $destination->environment
                && ($source->network_uuid === null) === ($destination->network_uuid === null), 409);
            $now = now()->timestamp;
            if ($source->agency_client_id !== $destination->agency_client_id) {
                abort_if(DB::table('iq_commercial_allocations')->where('installation_id', $destination->id)
                    ->whereNull('deactivated_at')->lockForUpdate()->first(), 409);
            }
            $websiteRevision = (int) ($source->website_revision ?? $source->connection_revision);
            $websiteStale = $websiteRevision !== (int) $input['expected_website_revision'];
            $assignments = DB::table('iq_commercial_allocations')->whereIn('agreement_id', $agreements->pluck('id'))
                ->whereIn('installation_id', [$source->id, $destination->id])->orderBy('agreement_id')->orderBy('installation_id')
                ->lockForUpdate()->get()->groupBy('agreement_id');
            $conflicts = [];
            $occupied = false;
            foreach ($products as $index => $product) {
                $agreement = $agreements[$slugs[$index]];
                $slots = $assignments->get($agreement->id, collect())->keyBy('installation_id');
                $assignment = $slots->get($source->id);
                $present = $assignment && $assignment->deactivated_at === null;
                $conflicts[] = ['product_id' => $product, 'state' => $present ? 'present' : 'removed',
                    'stale' => ! $present || (int) $assignment->assignment_revision !== (int) $revisions[$product]]
                    + ($present ? ['assignment_revision' => (int) $assignment->assignment_revision] : []);
                $target = $slots->get($destination->id);
                $occupied = $occupied || ($target && $target->deactivated_at === null);
                abort_unless((int) $agreement->paid_through > $now || CommercialStripeBilling::graceEndsAt($agreement, $now) > $now, 409);
            }
            if ($websiteStale || in_array(true, array_column($conflicts, 'stale'), true)) {
                throw new HttpResponseException(response()->json([
                    'code' => 'stale_revision', 'message' => 'Refresh the website and review the migration again.',
                    'request_id' => (string) Str::uuid(),
                    'details' => ['site_id' => $siteId, 'website_revision' => $websiteRevision,
                        'website_revision_stale' => $websiteStale, 'assignments' => $conflicts],
                ], 409, ['Cache-Control' => 'private, no-store']));
            }

            $sitesInMove = [$source->id, $destination->id];
            abort_if($occupied || self::activeMoves((int) $session->tenant_id, $sitesInMove, $now)->lockForUpdate()->first(), 409);
            // Do not grant another overlapping-use window for the same pair in either direction.
            abort_if((clone $rows)->where('tenant_id', $session->tenant_id)
                ->whereIn('source_id', $sitesInMove)->whereIn('destination_id', $sitesInMove)->lockForUpdate()->first(), 409);
            $record = ['id' => (string) Str::uuid(), 'tenant_id' => $session->tenant_id, 'source_id' => $source->id,
                'destination_id' => $destination->id, 'started_by' => $session->user_id, 'old_site_url' => $source->site_url, 'new_site_url' => $destinationUrl,
                'started_at' => $now, 'expires_at' => $now + 72 * 3600, 'revision' => 1, 'ended_at' => null,
                'product_ids' => json_encode($products, JSON_THROW_ON_ERROR), 'request_digest' => $digest, 'body_digest' => $body];
            $rows->insert($record);
            foreach ($agreements as $agreement) {
                $assignment = $assignments[$agreement->id]->firstWhere('installation_id', $source->id);
                $revision = CommercialStripeBilling::nextAllocationRevision($agreement);
                DB::table('iq_commercial_allocations')->where('agreement_id', $agreement->id)->where('installation_id', $source->id)
                    ->update(['deactivated_at' => $now, 'assignment_revision' => $revision]);
                DB::table('iq_commercial_allocations')->upsert([[
                    'agreement_id' => $agreement->id, 'installation_id' => $destination->id, 'issued_at' => $assignment->issued_at,
                    'assignment_revision' => $revision, 'deactivated_at' => null, 'priority_position' => $assignment->priority_position,
                ]], ['agreement_id', 'installation_id'], ['issued_at', 'assignment_revision', 'deactivated_at', 'priority_position']);
                DB::table('iq_domain_migration_products')->insert([
                    'migration_id' => $record['id'], 'agreement_id' => $agreement->id, 'destination_revision' => $revision,
                ]);
            }
            DB::table('iq_installations')->where('id', $source->id)->update(['website_revision' => $websiteRevision + 1]);
            DB::table('iq_installations')->where('id', $destination->id)->update([
                'website_revision' => (int) ($destination->website_revision ?? $destination->connection_revision) + 1,
                'agency_client_id' => $source->agency_client_id,
            ]);
            $this->consume($session, $digest);

            return (object) $record;
        }, 3);

        return $this->result($operation, 201);
    }

    /** Expose only status on the requesting merchant's authorized source and tenant. */
    public function show(Request $request, string $siteId, string $migrationId): JsonResponse
    {
        $human = $this->human($request);
        $site = self::management($human);
        abort_unless($site, 403);
        $row = DB::table('iq_domain_migrations')->where('id', $migrationId)->where('source_id', $siteId)
            ->where('tenant_id', $human->tenant_id)->first();
        abort_unless($row, 403);

        return $this->result($row);
    }

    /** End the bounded source permission without touching destination ownership or billing. */
    public function close(Request $request, string $siteId, string $migrationId): JsonResponse
    {
        $human = $this->human($request);
        $input = $request->validate(['expected_revision' => ['required', 'integer', 'min:1']]);
        $key = $this->key($request);
        abort_unless(count($request->all()) === 1, 422);
        $row = DB::transaction(function () use ($request, $human, $siteId, $migrationId, $input, $key): object {
            [$session, $management] = $this->approved($request, $human, 'endDomainMigration', $migrationId);
            $sites = DB::table('iq_installations')->where('tenant_id', $session->tenant_id)
                ->whereIn('id', [$management->id, $siteId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $this->assertManagement($sites->get($management->id), $management);
            $digest = $this->digest($session, $management, 'end:' . $migrationId . ':' . (int) $input['expected_revision'], $key);
            $query = DB::table('iq_domain_migrations')->where('tenant_id', $session->tenant_id)
                ->where('source_id', $siteId)->where('id', $migrationId);
            $row = $query->lockForUpdate()->first();
            abort_unless($row, 403);
            if ($row->end_digest === $digest) {
                return $row;
            }
            abort_if($session->sensitive_consumed_at !== null || (int) $row->revision !== (int) $input['expected_revision']
                || $row->ended_at !== null || (int) $row->expires_at <= now()->timestamp, 409);
            $row->ended_at = now()->timestamp;
            $row->revision++;
            $query->update(['ended_at' => $row->ended_at, 'ended_by' => $session->user_id, 'revision' => $row->revision, 'end_digest' => $digest]);
            $this->consume($session, $digest);

            return $row;
        }, 3);

        return $this->result($row);
    }

    /** Record each password-confirmed publisher override and its precise before/after deadlines. */
    public function extend(Request $request, string $migrationId): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        Gate::authorize('commercial-publisher-manage');
        $input = $request->validate([
            'password' => ['required', 'current_password:web'],
            'expected_revision' => ['required', 'integer', 'min:1'],
            'expires_at' => ['required', 'date', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D'],
            'reason' => ['required', 'string', 'max:4000'],
        ]);
        abort_unless(count($request->all()) === 4, 422);
        $actor = (int) $request->user()->id;
        $expires = Carbon::parse($input['expires_at'])->timestamp;
        $digest = hash('sha256', $actor . ':' . $migrationId . ':' . $this->key($request));
        $body = hash('sha256', json_encode([(int) $input['expected_revision'], $expires, $input['reason']], JSON_THROW_ON_ERROR));
        $result = DB::transaction(function () use ($migrationId, $actor, $expires, $input, $digest, $body): array {
            $query = DB::table('iq_domain_migrations')->where('id', $migrationId);
            $migration = $query->lockForUpdate()->firstOrFail();
            $extensions = DB::table('iq_domain_migration_extensions');
            $prior = (clone $extensions)->where('request_digest', $digest)->lockForUpdate()->first();
            if ($prior) {
                abort_unless(hash_equals($prior->body_digest, $body), 409);

                return json_decode($prior->result, true, flags: JSON_THROW_ON_ERROR);
            }
            $now = now()->timestamp;
            $oldExpiry = (int) $migration->expires_at;
            abort_if($migration->ended_at !== null || $oldExpiry <= $now || $expires <= $oldExpiry
                || (int) $migration->revision !== (int) $input['expected_revision'], 409);
            $migration->expires_at = $expires;
            $migration->revision++;
            $query->update(['expires_at' => $expires, 'revision' => $migration->revision]);
            $result = self::descriptor($migration);
            $extensions->insert(['id' => (string) Str::uuid(), 'migration_id' => $migrationId, 'actor_id' => $actor,
                'prior_expiry' => $oldExpiry, 'new_expiry' => $expires, 'recorded_at' => $now, 'reason' => $input['reason'],
                'request_digest' => $digest, 'body_digest' => $body, 'result' => json_encode($result, JSON_THROW_ON_ERROR)]);

            return $result;
        }, 3);

        return response()->json($result, 200, ['Cache-Control' => 'private, no-store']);
    }

    /** Find reserved endpoints without reserving a second production seat. */
    public static function activeMoves(int $tenantId, array $sites, int $now): \Illuminate\Database\Query\Builder
    {
        return DB::table('iq_domain_migrations')->where('tenant_id', $tenantId)->whereNull('ended_at')
            ->where('expires_at', '>', $now)
            ->where(fn ($query) => $query->whereIn('source_id', $sites)->orWhereIn('destination_id', $sites));
    }

    /** Serialize a status using the publisher's UTC deadline. */
    private function result(object $row, int $status = 200): JsonResponse
    {
        return response()->json(self::descriptor($row), $status, ['Cache-Control' => 'private, no-store']);
    }

    /** Return a scoped migration description without commercial or credential references. */
    public static function descriptor(object $row): array
    {
        return ['id' => $row->id, 'site_id' => $row->source_id,
            'old_site_url' => $row->old_site_url, 'new_site_url' => $row->new_site_url,
            'state' => $row->ended_at !== null ? 'ended_early' : ((int) $row->expires_at <= now()->timestamp ? 'completed' : 'active'),
            'started_at' => Carbon::createFromTimestampUTC((int) $row->started_at)->toIso8601String(),
            'expires_at' => Carbon::createFromTimestampUTC((int) ($row->ended_at ?? $row->expires_at))->toIso8601String(),
            'revision' => (int) $row->revision, 'product_ids' => json_decode($row->product_ids, true, flags: JSON_THROW_ON_ERROR)];
    }

    /** Require the publisher's sandbox human bearer. */
    private function human(Request $request): object
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        $human = IqHumanSession::administrator($request);
        abort_unless($human, 403);

        return $human;
    }

    /** Verify and lock the action-specific email grant. */
    private function approved(Request $request, object $human, string $action, string $target): array
    {
        $session = IqHumanSession::activeAdministrator(DB::table('iq_human_sessions')
            ->where('challenge_id', $human->challenge_id)->lockForUpdate()->first());
        $proof = $request->header('X-Commercial-Authorization');
        $management = $session ? self::management($session) : null;
        abort_unless($management && $session->sensitive_action === $action && $session->sensitive_target === $target
            && (int) $session->sensitive_expires_at > now()->timestamp && is_string($proof)
            && hash_equals((string) $session->sensitive_digest, hash('sha256', $proof)), 403);

        return [$session, $management];
    }

    /** Recheck the management installation after taking a current row lock. */
    private function assertManagement(?object $locked, object $management): void
    {
        abort_unless($locked && $locked->revoked_at === null && $locked->agency_client_id === null
            && (int) $locked->connection_revision === (int) $management->connection_revision
            && $locked->agency_management_revision === $management->agency_management_revision, 403);
    }

    /** Validate the request identity without trusting a caller-selected actor. */
    private function key(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/^[!-~]{16,128}$/D', $key), 422);

        return $key;
    }

    /** Scope replay to the current actor, connection and action. */
    private function digest(object $session, object $site, string $action, string $key): string
    {
        return hash('sha256', json_encode([$session->tenant_id, $session->user_id, $site->id,
            $site->connection_revision, $action, $key], JSON_THROW_ON_ERROR));
    }

    /** Consume authorization with the migration write. */
    private function consume(object $session, string $digest): void
    {
        DB::table('iq_human_sessions')->where('challenge_id', $session->challenge_id)
            ->update(['sensitive_consumed_at' => now()->timestamp, 'sensitive_idempotency' => $digest]);
    }
}
