<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Notifications\IqHandoverNotice;
use App\Support\Billing\CommercialStripeBilling;
use App\Support\Billing\IqDeclaredSite;
use App\Support\Billing\IqHumanSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use RuntimeException;

/** Transfer a licensed client website without transferring the agency's billing agreement. */
final class IqHandoverController extends Controller
{
    /** Release the existing agency seat and record the bounded licensing transition atomically. */
    public function create(Request $request): JsonResponse
    {
        $human = $this->human($request);
        $input = $request->validate([
            'site_id' => ['required', 'uuid'],
            'client_id' => ['required', 'uuid'],
            'handover_policy' => ['sometimes', 'required', 'in:atomic_acceptance'],
            'recipient_email' => ['required', 'email', 'max:254'],
            'product_ids' => ['required', 'array', 'list', 'min:1', 'max:250'],
            'product_ids.*' => ['required', 'string', 'distinct:strict', 'regex:/^[a-z][a-z0-9_-]{0,63}$/D'],
            'expected_website_revision' => ['required', 'integer', 'min:0'],
            'expected_assignment_revisions' => ['required', 'array', 'min:1', 'max:250'],
            'expected_assignment_revisions.*' => ['required', 'integer', 'min:0'],
        ]);
        abort_unless(count($request->all()) === count($input), 422);
        sort($input['product_ids'], SORT_STRING);
        ksort($input['expected_assignment_revisions'], SORT_STRING);
        abort_unless($input['product_ids'] === array_keys($input['expected_assignment_revisions']), 422);
        $multi = count($input['product_ids']) > 1;
        abort_unless($multi === isset($input['handover_policy']), 422);
        abort_unless($multi || $input['product_ids'] === ['foomake-referrals'], 422);
        $key = $this->key($request);
        return DB::transaction(function () use ($request, $human, $input, $key, $multi): JsonResponse {
            $actor = $this->approval($request, $human, 'createHandover', $input['site_id']);
            $management = IqHumanSession::agencyManagementInstallation($actor);
            abort_unless($management, 403);
            $agreement = $multi ? null : DB::table('commercial_billing_agreements')->where('tenant_id', $actor->tenant_id)
                ->where('product_id', 'foomake-referrals-pro')->lockForUpdate()->first();
            abort_unless($multi || $agreement, 403);
            $sites = DB::table('iq_installations')->where('tenant_id', $actor->tenant_id)
                ->whereIn('id', [$management->id, $input['site_id']])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $site = $sites->get($input['site_id']);
            $managed = $sites->get($management->id);
            abort_unless($site && $managed && $managed->revoked_at === null && $managed->agency_client_id === null
                && (int) $managed->connection_revision === (int) $management->connection_revision
                && $managed->agency_management_revision === $management->agency_management_revision
                && $site->agency_client_id === $input['client_id'] && $site->environment === 'production', 403);
            $recipient = Str::lower($input['recipient_email']);
            $recipientDigest = self::emailDigest($recipient);
            $digest = hash('sha256', json_encode([$actor->tenant_id, $actor->user_id, $management->id,
                $management->connection_revision, $key], JSON_THROW_ON_ERROR));
            $selection = $multi ? array_map('intval', $input['expected_assignment_revisions'])
                : (int) $input['expected_assignment_revisions']['foomake-referrals'];
            $body = hash('sha256', json_encode([$site->id, $site->agency_client_id, $recipientDigest,
                (int) $input['expected_website_revision'], $selection], JSON_THROW_ON_ERROR));
            $rows = DB::table('iq_client_handovers');
            $prior = (clone $rows)->where('request_digest', $digest)->lockForUpdate()->first();
            if ($prior) {
                abort_unless(hash_equals($prior->selection_digest, $body), 409);

                return $this->result(self::descriptor($prior), 201);
            }
            $now = now()->timestamp;
            abort_if($actor->sensitive_consumed_at !== null || $site->revoked_at !== null
                || self::assignmentLocked($site)
                || IqDomainMigrationController::activeMoves((int) $actor->tenant_id, [$site->id], $now)->lockForUpdate()->first(), 409);
            abort_unless($multi || (int) $agreement->paid_through > $now || CommercialStripeBilling::graceEndsAt($agreement, $now) > $now, 409);
            abort_if(User::query()->where('tenant_id', $actor->tenant_id)->whereRaw('LOWER(email) = ?', [$recipient])->exists(), 409);
            $slots = DB::table('iq_commercial_allocations')->where('installation_id', $site->id)->whereNull('deactivated_at');
            $allocations = $slots->orderBy('agreement_id')->lockForUpdate()->get();
            $websiteRevision = (int) ($site->website_revision ?? $site->connection_revision);
            $websiteStale = $websiteRevision !== (int) $input['expected_website_revision'];
            $sources = DB::table('commercial_billing_agreements')->where('tenant_id', $actor->tenant_id)
                ->whereIn('id', $allocations->pluck('agreement_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $snapshot = [];
            foreach ($allocations as $slot) {
                $source = $sources->get($slot->agreement_id);
                abort_unless($source, 409);
                $product = $source->product_id === 'foomake-referrals-pro' ? 'foomake-referrals' : $source->product_id;
                abort_if(isset($snapshot[$product]), 409);
                $snapshot[$product] = ['agreement' => $source->id, 'sku' => $source->product_id, 'revision' => (int) $slot->assignment_revision];
            }
            $details = [];
            foreach ($input['product_ids'] as $product) {
                $revision = $snapshot[$product]['revision'] ?? null;
                $details[] = ['product_id' => $product, 'state' => $revision === null ? 'removed' : 'present',
                    'stale' => $revision !== (int) $input['expected_assignment_revisions'][$product]]
                    + ($revision === null ? [] : ['assignment_revision' => $revision]);
            }
            if ($websiteStale || in_array(true, array_column($details, 'stale'), true)) {
                return $this->result(['code' => 'stale_revision', 'message' => 'Refresh the website before handing it over.',
                    'request_id' => (string) Str::uuid(), 'details' => ['site_id' => $site->id,
                        'website_revision' => $websiteRevision, 'website_revision_stale' => $websiteStale, 'assignments' => $details]], 409);
            }
            abort_unless(count($snapshot) === count($input['product_ids']), 409, 'Review all assigned products.');
            foreach ($sources as $source) {
                abort_unless((int) $source->paid_through > $now || CommercialStripeBilling::graceEndsAt($source, $now) > $now, 409);
            }
            $agreement = $sources->first();
            $id = (string) Str::uuid();
            $record = ['id' => $id, 'source_tenant_id' => $actor->tenant_id, 'started_by' => $actor->user_id,
                'site_id' => $site->id, 'installation_uuid' => $site->installation_uuid, 'site_url' => $site->site_url,
                'site_digest' => $site->site_digest, 'agency_client_id' => $site->agency_client_id, 'source_agreement_id' => $agreement->id,
                'recipient_email' => Crypt::encryptString($recipient), 'recipient_digest' => $recipientDigest,
                'started_at' => $now, 'expires_at' => $now + 7 * 86400, 'revision' => 1,
                'request_digest' => $digest, 'selection_digest' => $body];
            if ($multi) {
                $record['product_snapshot'] = json_encode(['website_revision' => $websiteRevision, 'products' => $snapshot], JSON_THROW_ON_ERROR);
            }
            $rows->insert($record);
            if (! $multi) {
                DB::table('iq_commercial_allocations')->where('agreement_id', $agreement->id)->where('installation_id', $site->id)
                    ->update(['assignment_revision' => CommercialStripeBilling::nextAllocationRevision($agreement), 'deactivated_at' => $now]);
                DB::table('iq_installations')->where('id', $site->id)->update(['website_revision' => $websiteRevision + 1]);
                DB::table('iq_human_sessions')->where('tenant_id', $actor->tenant_id)->where('installation_uuid', $site->installation_uuid)
                    ->whereNull('revoked_at')->update(['revoked_at' => $now]);
            }
            $this->consume($actor, $digest);
            Notification::route('mail', $recipient)->notify((new IqHandoverNotice($id, 'invitation'))->afterCommit());
            if (! $multi && ($sender = User::query()->find($actor->user_id))) {
                $sender->notify((new IqHandoverNotice($id, 'released'))->afterCommit());
            }

            return $this->result(self::descriptor((clone $rows)->where('id', $id)->firstOrFail()), 201);
        }, 3);
    }

    /** Claim the invitation with the recipient's verified account and exact WordPress context. */
    public function accept(Request $request): JsonResponse
    {
        $human = $this->human($request);
        $input = $request->validate(['invitation_token' => ['required', 'string', 'regex:/^[a-f0-9-]{36}\.[a-f0-9]{64}$/D']]);
        abort_unless(count($request->all()) === 1, 422);
        [$id] = explode('.', $input['invitation_token'], 2);
        abort_unless(Str::isUuid($id) && hash_equals(self::invitationToken($id), $input['invitation_token']), 403);
        $key = $this->key($request);
        return DB::transaction(function () use ($request, $human, $id, $key): JsonResponse {
            $actor = $this->approval($request, $human, 'acceptHandover', $id);
            $eligible = self::recipientInvitation($actor, $id, readback: true);
            abort_unless($eligible && ($eligible->paid_at !== null || (int) $eligible->expires_at > now()->timestamp), 403);
            DB::table('tenants')->where('id', $actor->tenant_id)->lockForUpdate()->firstOrFail();
            $query = DB::table('iq_client_handovers')->where('id', $id);
            $row = $query->lockForUpdate()->firstOrFail();
            $digest = hash('sha256', $actor->tenant_id . ':' . $actor->user_id . ':' . $key);
            if ($row->accepted_at !== null) {
                abort_unless($row->acceptance_digest === $digest && (int) $row->recipient_user_id === (int) $actor->user_id, 409);
            } else {
                abort_if($actor->sensitive_consumed_at !== null || (int) $row->expires_at <= now()->timestamp, 409);
                if ($row->product_snapshot !== null) {
                    return $this->acceptAll($row, $actor, $digest);
                }
                $existing = DB::table('commercial_billing_agreements')->where('tenant_id', $actor->tenant_id)
                    ->where('product_id', 'foomake-referrals-pro')->lockForUpdate()->first();
                $destination = DB::table('iq_installations')->where('tenant_id', $actor->tenant_id)
                    ->where('site_digest', IqDeclaredSite::digest((int) $actor->tenant_id, $row->site_url))->lockForUpdate()->first();
                abort_if($destination, 409, 'This account already has a website at the declared address.');
                if ($existing) {
                    abort_unless($existing->stripe_subscription_id !== null
                        && (int) $existing->paid_through > now()->timestamp
                        && $existing->renewal_cutoff_canceled_at === null, 409, 'Restore the existing subscription before accepting this website.');
                    $allocated = CommercialStripeBilling::seatAllocations($existing)->where('site.environment', 'production')
                        ->lockForUpdate()->get(['seat.installation_id'])->count();
                    $scheduled = CommercialStripeBilling::pendingSeatReduction($existing, lock: true);
                    if ($allocated >= min((int) $existing->quantity, $scheduled['quantity'] ?? PHP_INT_MAX)) {
                        return $this->result(['code' => 'production_capacity_required',
                            'message' => 'Free a production seat or increase your allowance on the existing subscription, then try again.',
                            'request_id' => (string) Str::uuid()], 409);
                    }
                }
                $query->update(['recipient_tenant_id' => $actor->tenant_id, 'recipient_user_id' => $actor->user_id,
                    'accepted_at' => now()->timestamp, 'acceptance_digest' => $digest, 'revision' => (int) $row->revision + 1]);
                if ($existing) {
                    $row->recipient_tenant_id = $actor->tenant_id;
                    $row->revision++;
                    $source = DB::table('iq_installations')->where('id', $row->site_id)->lockForUpdate()->first();
                    self::transferOwnership($source, $row, $existing, now()->timestamp);
                    DB::table('iq_commercial_allocations')->insert(['agreement_id' => $existing->id,
                        'installation_id' => $row->site_id, 'issued_at' => now()->timestamp,
                        'assignment_revision' => CommercialStripeBilling::nextAllocationRevision($existing)]);
                    $row->paid_at = now()->timestamp;
                }
                $this->consume($actor, $digest);
            }

            return $this->result(['id' => $id, 'state' => 'succeeded', 'ownership_established' => $row->paid_at !== null], 202);
        }, 3);
    }

    /** All reads, allocations, revocations and the ownership change use the caller's transaction. */
    private function acceptAll(object $row, object $actor, string $digest): JsonResponse
    {
        $now = now()->timestamp;
        $snapshot = json_decode($row->product_snapshot, true, flags: JSON_THROW_ON_ERROR);
        $items = $snapshot['products'];
        $site = DB::table('iq_installations')->where('id', $row->site_id)->lockForUpdate()->firstOrFail();
        abort_unless((int) $site->tenant_id === (int) $row->source_tenant_id && $site->revoked_at === null
            && $site->environment === 'production' && $site->agency_client_id === $row->agency_client_id
            && $site->installation_uuid === $row->installation_uuid && $site->site_url === $row->site_url
            && (int) ($site->website_revision ?? $site->connection_revision) === $snapshot['website_revision'], 409);
        if (DB::table('iq_installations')->where('tenant_id', $actor->tenant_id)
            ->where('site_digest', IqDeclaredSite::digest((int) $actor->tenant_id, $row->site_url))->lockForUpdate()->first()) {
            return $this->result(['code' => 'website_reconciliation_required',
                'message' => 'Verify and reconcile your existing website before retrying.',
                'request_id' => (string) Str::uuid()], 409);
        }
        $agreements = DB::table('commercial_billing_agreements')->whereIn('tenant_id', [$actor->tenant_id, $row->source_tenant_id])
            ->whereIn('product_id', array_column($items, 'sku'))->orderBy('id')->lockForUpdate()->get();
        $sources = $agreements->where('tenant_id', $row->source_tenant_id)->keyBy('id');
        $destinations = $agreements->where('tenant_id', $actor->tenant_id)->keyBy('product_id');
        $slots = DB::table('iq_commercial_allocations')->where('installation_id', $site->id)->whereNull('deactivated_at')
            ->orderBy('agreement_id')->lockForUpdate()->get()->keyBy('agreement_id');
        abort_unless($slots->count() === count($items), 409);
        foreach ($items as $product => $item) {
            $source = $sources->get($item['agreement']);
            $slot = $slots->get($item['agreement']);
            abort_unless($slot && $source && (int) $slot->assignment_revision === $item['revision']
                && ((int) $source->paid_through > $now || CommercialStripeBilling::graceEndsAt($source, $now) > $now), 409);
            $dest = $destinations->get($item['sku']);
            if (! $dest || ! $dest->stripe_subscription_id || (int) $dest->paid_through <= $now
                || $dest->renewal_cutoff_canceled_at !== null || CommercialStripeBilling::graceEndsAt($dest, $now) > 0
                || CommercialStripeBilling::seatAllocations($dest)->where('site.environment', 'production')->lockForUpdate()
                    ->get(['seat.installation_id'])->count() >= min($dest->quantity, CommercialStripeBilling::pendingSeatReduction($dest, lock: true)['quantity'] ?? PHP_INT_MAX)) {
                return $this->result(['code' => 'production_capacity_required', 'message' => 'Review paid capacity for every product and authorize additional seats separately.',
                    'request_id' => (string) Str::uuid()], 409);
            }
            $snapshot['products'][$product]['destination'] = $dest->id;
        }
        $now = now()->timestamp;
        abort_if($now >= (int) $row->expires_at, 409);
        foreach ($items as $item) {
            $source = $sources->get($item['agreement']);
            $dest = $destinations->get($item['sku']);
            DB::table('iq_commercial_allocations')->where('agreement_id', $source->id)->where('installation_id', $site->id)
                ->update(['deactivated_at' => $now, 'assignment_revision' => CommercialStripeBilling::nextAllocationRevision($source)]);
            DB::table('iq_commercial_allocations')->updateOrInsert(['agreement_id' => $dest->id, 'installation_id' => $site->id],
                ['issued_at' => $now, 'deactivated_at' => null, 'assignment_revision' => CommercialStripeBilling::nextAllocationRevision($dest)]);
        }
        DB::table('iq_client_handovers')->where('id', $row->id)->update(['recipient_tenant_id' => $actor->tenant_id,
            'recipient_user_id' => $actor->user_id, 'accepted_at' => $now, 'acceptance_digest' => $digest,
            'product_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        $row->recipient_tenant_id = $actor->tenant_id;
        self::transferOwnership($site, $row, $destinations->first(), $now);
        $this->consume($actor, $digest);
        if ($sender = User::query()->find($row->started_by)) {
            $sender->notify((new IqHandoverNotice($row->id, 'released'))->afterCommit());
        }

        return $this->result(['id' => $row->id, 'state' => 'succeeded', 'ownership_established' => true], 202);
    }

    /** Return only the original agency's transition status under an exact grant. */
    public function show(Request $request, string $handoverId): JsonResponse
    {
        $human = $this->human($request);
        $this->proof($request, $human, 'getHandover', $handoverId);
        abort_unless(IqHumanSession::agencyManagementInstallation($human), 403);
        $row = DB::table('iq_client_handovers')->where('id', $handoverId)->where('source_tenant_id', $human->tenant_id)->first();
        abort_unless($row, 403);

        return $this->result(self::descriptor($row));
    }

    /** Extend an active transition only under an audited, password-confirmed publisher action. */
    public function extend(Request $request, string $handoverId): JsonResponse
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
        $new = Carbon::parse($input['expires_at'])->timestamp;
        $key = hash('sha256', $actor . ':' . $handoverId . ':' . $this->key($request));
        $body = hash('sha256', json_encode([(int) $input['expected_revision'], $new, $input['reason']], JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($handoverId, $actor, $new, $input, $key, $body): JsonResponse {
            $query = DB::table('iq_client_handovers')->where('id', $handoverId);
            $row = $query->lockForUpdate()->firstOrFail();
            $history = $row->extensions ? json_decode($row->extensions, true, flags: JSON_THROW_ON_ERROR) : [];
            if (isset($history[$key])) {
                abort_unless(hash_equals($history[$key]['body'], $body), 409);

                return $this->result($history[$key]['result']);
            }
            $now = now()->timestamp;
            abort_if($row->product_snapshot !== null, 409);
            $previous = (int) $row->expires_at;
            abort_if($row->paid_at !== null || $previous <= $now || $new <= $previous || (int) $row->revision !== (int) $input['expected_revision'], 409);
            $row->expires_at = $new;
            $row->revision++;
            $result = self::descriptor($row);
            $history[$key] = ['body' => $body, 'actor' => $actor, 'recorded_at' => $now,
                'old_deadline' => $previous, 'new_deadline' => $new, 'reason' => $input['reason'], 'result' => $result];
            $query->update(['expires_at' => $new, 'revision' => $row->revision, 'extensions' => json_encode($history, JSON_THROW_ON_ERROR)]);

            return $this->result($result);
        }, 3);
    }

    /** Match the original declaring agency's departed site without relying on mutable allocation state. */
    public static function sourceRestricted(object $site): bool
    {
        return DB::table('iq_client_handovers')->where('source_tenant_id', $site->tenant_id)
            ->where('site_digest', $site->site_digest)
            ->where(fn ($q) => $q->whereNull('product_snapshot')->orWhereNotNull('paid_at'))->lockForUpdate()->first() !== null;
    }

    /** An active multi-product invitation protects the reviewed assignments until its deadline. */
    public static function assignmentLocked(object $site): bool
    {
        return self::sourceRestricted($site) || DB::table('iq_client_handovers')->where('source_tenant_id', $site->tenant_id)
            ->where('site_digest', $site->site_digest)->whereNotNull('product_snapshot')->whereNull('paid_at')
            ->where('expires_at', '>', now()->timestamp)->lockForUpdate()->first() !== null;
    }

    /** Keep a claimed recipient's destination free for the paid cutover. */
    public static function recipientReserved(int $tenantId, string $siteUrl): bool
    {
        return DB::table('iq_client_handovers')->where('recipient_tenant_id', $tenantId)
            ->where('site_url', $siteUrl)->whereNotNull('accepted_at')->whereNull('paid_at')
            ->where(fn ($query) => $query->where('expires_at', '>', now()->timestamp)->orWhereNotNull('checkout_started_at'))
            ->lockForUpdate()->first() !== null;
    }

    /** Match a human to the addressed invitation and exact installation context. */
    public static function recipientInvitation(object $human, string $id, bool $readback = false): ?object
    {
        $user = User::query()->find($human->user_id);
        if (! $user?->hasVerifiedEmail() || (int) $user->tenant_id !== (int) $human->tenant_id
            || ! is_string($human->site_url) || ! ($canonical = IqDeclaredSite::canonical($human->site_url))) {
            return null;
        }

        return DB::table('iq_client_handovers')->where('id', $id)->where('source_tenant_id', '!=', $human->tenant_id)
            ->where('installation_uuid', $human->installation_uuid)->where('site_url', $canonical)
            ->where('recipient_digest', self::emailDigest($user->email))
            ->when(! $readback, fn ($query) => $query->whereNull('paid_at')->where('expires_at', '>', now()->timestamp))
            ->where(fn ($query) => $query->whereNull('recipient_user_id')
                ->orWhere(fn ($owner) => $owner->where('recipient_user_id', $human->user_id)
                    ->where('recipient_tenant_id', $human->tenant_id)))->first();
    }

    /** Transfer the same website record after the recipient's exact hosted Checkout has settled. */
    public static function settle(object $quote, object $agreement, int $settledAt): object
    {
        $siteQuery = DB::table('iq_installations')->where('id', $quote->installation_id);
        $site = $siteQuery->lockForUpdate()->first();
        $query = DB::table('iq_client_handovers')->where('id', $quote->handover_id)->where('site_id', $quote->installation_id)
            ->where('recipient_tenant_id', $agreement->tenant_id)->where('recipient_user_id', $quote->user_id);
        $handover = $query->lockForUpdate()->first();
        if (! $handover || $handover->product_snapshot !== null || $handover->accepted_at === null || $handover->paid_at !== null
            || $handover->checkout_started_at === null || $settledAt < (int) $handover->checkout_started_at
            || (int) $quote->issued_at >= (int) $handover->expires_at
            || (int) $handover->checkout_started_at >= (int) $handover->expires_at) {
            throw new RuntimeException('Paid handover ownership could not be reconciled.');
        }
        self::transferOwnership($site, $handover, $agreement, $settledAt);

        return $site;
    }

    /** Replace installation authority while keeping the logical website and its historical references. */
    private static function transferOwnership(?object $site, object $handover, object $agreement, int $establishedAt): void
    {
        if (! $site || (int) $site->tenant_id !== (int) $handover->source_tenant_id
            || (int) $agreement->tenant_id !== (int) $handover->recipient_tenant_id
            || $site->installation_uuid !== $handover->installation_uuid || $site->site_url !== $handover->site_url
            || $site->agency_client_id !== $handover->agency_client_id) {
            throw new RuntimeException('Handover website ownership could not be reconciled.');
        }
        DB::table('iq_installations')->where('id', $site->id)->update([
            'tenant_id' => $agreement->tenant_id, 'agency_client_id' => null, 'agency_management_revision' => null,
            'site_digest' => IqDeclaredSite::digest((int) $agreement->tenant_id, $site->site_url),
            'revoked_at' => now()->timestamp, 'access_expires_at' => now()->timestamp, 'refresh_expires_at' => now()->timestamp,
            'connection_revision' => (int) $site->connection_revision + 1,
            'website_revision' => (int) ($site->website_revision ?? $site->connection_revision) + 1,
        ]);
        DB::table('iq_human_sessions')->where('tenant_id', $handover->source_tenant_id)->where('installation_uuid', $site->installation_uuid)
            ->whereNull('revoked_at')->update(['revoked_at' => now()->timestamp]);
        DB::table('iq_client_handovers')->where('id', $handover->id)->update(['paid_at' => $establishedAt,
            'destination_agreement_id' => $agreement->id, 'revision' => (int) $handover->revision + 1]);
    }

    /** Derive an unguessable invitation token without storing the plaintext secret. */
    public static function invitationToken(string $id): string
    {
        return $id . '.' . hash_hmac('sha256', 'foomake:handover:invitation:' . $id, (string) config('app.key'));
    }

    /** Normalize invitation emails exactly as passwordless IQ authentication does. */
    private static function emailDigest(string $email): string
    {
        return hash_hmac('sha256', 'foomake:handover:recipient:' . Str::lower($email), (string) config('app.key'));
    }

    /** Return only licensing transition fields, never agency billing or recipient contact details. */
    private static function descriptor(object $row): array
    {
        $state = $row->paid_at !== null ? 'paid' : ((int) $row->expires_at <= now()->timestamp ? 'expired'
            : ($row->accepted_at !== null ? 'accepted' : 'invited'));
        $began = Carbon::createFromTimestampUTC((int) $row->started_at)->toIso8601String();

        $products = $row->product_snapshot === null ? ['foomake-referrals']
            : array_keys(json_decode($row->product_snapshot, true, flags: JSON_THROW_ON_ERROR)['products']);
        $release = $row->product_snapshot === null ? $row->started_at : $row->paid_at;

        return ['id' => $row->id, 'site_id' => $row->site_id, 'state' => $state, 'product_ids' => $products,
            'expires_at' => Carbon::createFromTimestampUTC((int) $row->expires_at)->toIso8601String(),
            'transition_started_at' => $began,
            'transition_notice_status' => $row->transition_notified_at === null ? 'pending' : 'sent',
            'expiration_notice_status' => $row->expiration_notified_at === null ? 'pending' : 'sent',
            'revision' => (int) $row->revision] + ($release === null ? [] : ['agency_seat_released_at' => Carbon::createFromTimestampUTC((int) $release)->toIso8601String()]);
    }

    /** Authenticate the account before resolving a handover. */
    private function human(Request $request): object
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        $human = IqHumanSession::administrator($request);
        abort_unless($human, 403);

        return $human;
    }

    /** Lock the email grant for a state-changing request. */
    private function approval(Request $request, object $human, string $action, string $target): object
    {
        $session = IqHumanSession::activeAdministrator(DB::table('iq_human_sessions')->where('challenge_id', $human->challenge_id)
            ->lockForUpdate()->first());
        abort_unless($session, 403);
        $this->proof($request, $session, $action, $target);

        return $session;
    }

    /** Require fresh action and resource scope, independent of the WordPress administrator role. */
    private function proof(Request $request, object $human, string $action, string $target): void
    {
        $proof = $request->header('X-Commercial-Authorization');
        abort_unless($human->sensitive_action === $action && $human->sensitive_target === $target
            && (int) $human->sensitive_expires_at > now()->timestamp && is_string($proof)
            && hash_equals((string) $human->sensitive_digest, hash('sha256', $proof)), 403);
    }

    /** Consume an email grant at the same transaction boundary as its mutation. */
    private function consume(object $actor, string $digest): void
    {
        DB::table('iq_human_sessions')->where('challenge_id', $actor->challenge_id)
            ->update(['sensitive_consumed_at' => now()->timestamp, 'sensitive_idempotency' => $digest]);
    }

    /** Validate the transport's idempotency identifier. */
    private function key(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/^[!-~]{16,128}$/D', $key), 422);

        return $key;
    }

    /** Return private and non-cacheable handover data. */
    private function result(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'private, no-store']);
    }
}
