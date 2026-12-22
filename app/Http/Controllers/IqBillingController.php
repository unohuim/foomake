<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Support\Billing\CommercialStripeBilling;
use App\Support\Billing\IqHumanSession;
use App\Support\Billing\ReferralsProLaunchCatalog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use RuntimeException;

/** Return the verified tenant's sandbox subscription state without exposing Stripe identifiers. */
final class IqBillingController extends Controller
{
    /** List commercial subscriptions for a verified browser administrator or a fresh scoped IQ administrator. */
    public function index(Request $request): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']) || CommercialStripeBilling::liveMode(), 404);
        $now = now()->timestamp;
        $tenant = $this->tenant($request, $now);
        abort_unless($tenant, 403);
        $filters = $request->validate(['limit' => ['sometimes', 'integer', 'between:1,100'], 'cursor' => ['sometimes', 'uuid']]);
        $limit = (int) ($filters['limit'] ?? 25);
        $agreements = DB::table('commercial_billing_agreements')->where('tenant_id', $tenant)
            ->when(isset($filters['cursor']), fn ($query) => $query->where('id', '>', $filters['cursor']))
            ->orderBy('id')->limit($limit + 1)->get();
        $items = $agreements->take($limit)->map(fn (object $row): array => $this->subscription($row, $now))->values();
        $response = ['items' => $items];
        if ($agreements->count() > $limit) {
            $response['next_cursor'] = $items->last()['id'];
        }

        return response()->json($response, 200, ['Cache-Control' => 'private, no-store']);
    }

    /** Return the tenant's verified commercial invoices, including canceled subscription generations. */
    public function documents(Request $request, CommercialStripeBilling $billing): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']) || CommercialStripeBilling::liveMode(), 404);
        $tenant = $this->tenant($request, now()->timestamp, 'listBillingDocuments');
        $actor = $request->headers->has('Authorization') ? IqHumanSession::administrator($request)?->user_id : $request->user()?->id;
        abort_unless($tenant && $actor, 403);
        $input = $request->validate(['limit' => ['sometimes', 'integer', 'between:1,100'], 'cursor' => ['sometimes', 'string', 'max:2048']]);
        try {
            $documents = $billing->invoiceHistory($tenant, (int) $actor, (int) ($input['limit'] ?? 25), $input['cursor'] ?? null);
        } catch (InvalidArgumentException) {
            abort(422, 'The invoice cursor has expired or does not belong to this account.');
        } catch (ConnectionException | RuntimeException) {
            abort(503, 'Commercial invoice history is temporarily unavailable.');
        }

        return $this->billingResponse($documents);
    }

    /** Exchange one fresh IQ approval for the tenant's restricted Stripe test portal session. */
    public function portal(Request $request, CommercialStripeBilling $billing): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']) || CommercialStripeBilling::liveMode(), 404);
        abort_unless($request->all() === [], 422);
        $key = $request->header('Idempotency-Key');
        $approval = $request->header('X-Commercial-Authorization');
        abort_unless(is_string($key) && preg_match('/^[!-~]{16,128}$/D', $key), 422);
        abort_unless(is_string($approval) && preg_match('/^[a-f0-9]{64}$/D', $approval), 403);

        $subject = DB::transaction(function () use ($request, $key, $approval): object {
            $human = IqHumanSession::administrator($request);
            abort_unless($human, 403);
            $row = DB::table('iq_human_sessions')->where('challenge_id', $human->challenge_id)->lockForUpdate()->first();
            abort_unless(IqHumanSession::activeAdministrator($row) && $row->sensitive_action === 'createBillingPortal'
                && (string) $row->sensitive_target === (string) $row->tenant_id && (int) $row->sensitive_expires_at > now()->timestamp
                && hash_equals((string) $row->sensitive_digest, hash('sha256', $approval))
                && IqHumanSession::billingInstallation($row), 403);
            $nonce = hash('sha256', 'iq-billing-portal:' . $row->challenge_id . ':' . $key);
            if ($row->sensitive_consumed_at !== null) {
                abort_unless(hash_equals((string) $row->sensitive_idempotency, $nonce), 409);
            } else {
                DB::table('iq_human_sessions')->where('challenge_id', $row->challenge_id)->update([
                    'sensitive_consumed_at' => now()->timestamp, 'sensitive_idempotency' => $nonce,
                ]);
            }

            return (object) ['id' => $row->challenge_id, 'tenant' => $row->tenant_id, 'nonce' => $nonce];
        }, 3);
        try {
            $url = $billing->openPortal(Tenant::query()->findOrFail($subject->tenant), $subject->nonce);
        } catch (ConnectionException | RuntimeException) {
            abort(503, 'The billing portal is temporarily unavailable.');
        }

        return response()->json(['url' => $url, 'operation_id' => $subject->id], 201, ['Cache-Control' => 'private, no-store']);
    }

    /** Preview an annual refund or a seat or interval change from an IQ billing session. */
    public function previewChange(Request $request, string $subscriptionId, CommercialStripeBilling $billing): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']) || CommercialStripeBilling::liveMode(), 404);
        $now = now()->timestamp;
        $human = IqHumanSession::administrator($request);
        $site = $human ? IqHumanSession::billingInstallation($human) : null;
        abort_unless($human && $site && $this->tenant($request, $now), 403);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['upgrade', 'downgrade', 'interval_change', 'refund_early', 'consolidation'])],
            'production_sites' => ['required_if:kind,upgrade,downgrade', 'prohibited_unless:kind,upgrade,downgrade',
                'integer', 'min:1', 'max:' . ReferralsProLaunchCatalog::MAXIMUM_SELF_SERVE_SITES],
            'interval' => ['required_if:kind,interval_change', 'prohibited_unless:kind,interval_change', Rule::in(['month', 'year'])],
            'consolidation' => ['required_if:kind,consolidation', 'prohibited_unless:kind,consolidation', 'array:date_kind,subscription_id,preferred_billing_at'],
            'consolidation.date_kind' => ['required_with:consolidation', Rule::in(['existing_renewal', 'preferred_date'])],
            'consolidation.subscription_id' => ['required_if:consolidation.date_kind,existing_renewal',
                'prohibited_unless:consolidation.date_kind,existing_renewal', 'uuid'],
            'consolidation.preferred_billing_at' => ['required_if:consolidation.date_kind,preferred_date',
                'prohibited_unless:consolidation.date_kind,preferred_date',
                'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.0+)?(?:Z|[+-]\d{2}:\d{2})$/D', 'date'],
        ]);
        abort_unless(count($data) === count($request->all()), 422);
        $key = hash('sha256', $human->tenant_id . ':' . $human->user_id . ':' . $site->id . ':' . $this->changeRequestKey($request));
        $agreement = DB::table('commercial_billing_agreements')->where('id', $subscriptionId)->where('tenant_id', $human->tenant_id)->first();
        abort_unless($agreement, 403);
        $quantity = isset($data['production_sites']) ? (int) $data['production_sites'] : (int) $agreement->quantity;
        $interval = $data['interval'] ?? $agreement->interval;
        $selection = $data['consolidation'] ?? null;
        if (isset($selection['subscription_id'])) {
            $peer = DB::table('commercial_billing_agreements')->where('id', $selection['subscription_id'])
                ->where('tenant_id', $human->tenant_id)->where('id', '!=', $agreement->id)->first();
            abort_unless($peer, 403);
            abort_unless($peer->interval === $agreement->interval && $peer->currency === $agreement->currency,
                422, 'Choose a subscription with the same currency and billing interval.');
            abort_unless((int) $peer->paid_through > $now && (int) $peer->paid_through < (int) $agreement->paid_through,
                422, 'Choose a subscription that renews earlier than this one.');
            $selection = ['date_kind' => 'existing_renewal', 'subscription_id' => $selection['subscription_id']];
        } elseif ($selection !== null) {
            $preferred = Carbon::parse($selection['preferred_billing_at'])->utc();
            abort_unless($preferred->timestamp > $now && $preferred->timestamp < (int) $agreement->paid_through,
                422, 'Choose a future date before the current renewal.');
            $selection = ['date_kind' => 'preferred_date',
                'preferred_billing_at' => $preferred->toIso8601String()];
        }
        $descriptors = [$agreement->id, $data['kind'], $quantity, $interval];
        $input = hash('sha256', json_encode($selection === null ? $descriptors : [...$descriptors, $selection], JSON_THROW_ON_ERROR));
        $rows = DB::table('iq_billing_changes');
        $change = (clone $rows)->where('request_digest', $key)->first();
        if (! $change) {
            abort_unless(($data['kind'] === 'upgrade' && $quantity > (int) $agreement->quantity)
                || ($data['kind'] === 'downgrade' && $quantity < (int) $agreement->quantity)
                || ($data['kind'] === 'interval_change' && $agreement->interval !== $interval)
                || ($data['kind'] === 'refund_early' && $agreement->interval === 'year') || $selection !== null, 422);
            abort_if((clone $rows)->where('agreement_id', $agreement->id)->whereIn('state', ['processing', 'action_required', 'scheduled'])->exists(), 409);
            if ($data['kind'] === 'downgrade') {
                $excess = CommercialStripeBilling::seatAllocations($agreement)->where('site.environment', '!=', 'production')->count()
                    - $quantity * 10;
                if ($excess > 0) {
                    return $this->billingResponse(['code' => 'non_production_capacity', 'request_id' => (string) Str::uuid(),
                        'message' => sprintf(
                            'Release %d staging or development assignment(s) before scheduling this change. The shared allowance will be %d.',
                            $excess,
                            $quantity * 10
                        )], 409);
                }
            }
            try {
                $preview = match ($data['kind']) {
                    'refund_early' => $billing->previewAnnualRefund($agreement, $now),
                    'consolidation' => $billing->previewRenewalAlignment($agreement, $selection, $now),
                    default => $billing->previewBillingChange($agreement, $quantity, $interval, $now),
                };
            } catch (ConnectionException | RuntimeException) {
                abort(503, 'Stripe could not verify the financial amounts for this change.');
            }
            $rows->insertOrIgnore([
                'id' => (string) Str::uuid(), 'agreement_id' => $agreement->id, 'tenant_id' => $human->tenant_id,
                'user_id' => $human->user_id, 'installation_id' => $site->id, 'connection_revision' => $site->connection_revision,
                'request_digest' => $key, 'input_digest' => $input, 'proration_at' => $now,
                'effective_at' => $preview['terms']['alignment_at'] ?? (($preview['terms']['scheduled'] ?? false) ? (int) $agreement->paid_through : $now),
                'expires_at' => min($now + 600, $preview['terms']['alignment_at'] ?? (int) $agreement->paid_through),
                'terms' => json_encode($preview['terms'], JSON_THROW_ON_ERROR),
                'financials' => json_encode($preview['financials'], JSON_THROW_ON_ERROR),
            ]);
            $change = (clone $rows)->where('request_digest', $key)->firstOrFail();
        }
        abort_unless(hash_equals($change->input_digest, $input) && (int) $change->expires_at > $now
            && (int) $change->connection_revision === (int) $site->connection_revision, 409);
        $terms = json_decode($change->terms, true, flags: JSON_THROW_ON_ERROR);
        $financials = json_decode($change->financials, true, flags: JSON_THROW_ON_ERROR);
        unset($financials['total']);

        return $this->billingResponse([
            'id' => $change->id, 'currency' => strtoupper($terms['currency']), 'price_version' => $terms['price'],
            'expires_at' => Carbon::createFromTimestampUTC((int) $change->expires_at)->toIso8601String(),
            'proration_at' => Carbon::createFromTimestampUTC((int) $change->proration_at)->toIso8601String(),
            'effective_at' => Carbon::createFromTimestampUTC((int) $change->effective_at)->toIso8601String(),
            'tax_estimated' => ! isset($terms['alignment_at']) && ! ($terms['annual_refund'] ?? false),
            'payment_status_required' => isset($terms['alignment_at']) || ! ($terms['scheduled'] ?? false),
        ] + $financials, 201);
    }

    /** Accept a single quote-scoped authorization, then send its immutable provider operation. */
    public function confirmChange(Request $request, string $subscriptionId, CommercialStripeBilling $billing): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']) || CommercialStripeBilling::liveMode(), 404);
        $input = $request->validate(['quote_id' => ['required', 'uuid'], 'confirmed' => ['required', 'accepted']]);
        abort_unless($input['confirmed'] === true && count($request->all()) === 2, 422);
        $key = $this->changeRequestKey($request);
        $proof = $request->header('X-Commercial-Authorization');
        $human = IqHumanSession::administrator($request);
        abort_unless($human && is_string($proof) && preg_match('/^[a-f0-9]{64}$/D', $proof), 403);
        $id = DB::transaction(function () use ($human, $subscriptionId, $input, $proof, $key, $billing): string {
            $now = now()->timestamp;
            $sessionQuery = DB::table('iq_human_sessions')->where('challenge_id', $human->challenge_id);
            $session = IqHumanSession::activeAdministrator($sessionQuery->lockForUpdate()->first());
            $site = $session ? IqHumanSession::billingInstallation($session) : null;
            abort_unless($session && $site && $session->sensitive_action === 'confirmBillingChange'
                && $session->sensitive_target === $input['quote_id'] && (int) $session->sensitive_expires_at > $now
                && hash_equals((string) $session->sensitive_digest, hash('sha256', $proof)), 403);
            $agreement = DB::table('commercial_billing_agreements')->where('id', $subscriptionId)->where('tenant_id', $session->tenant_id)
                ->lockForUpdate()->first();
            abort_unless($agreement, 403);
            $quotes = DB::table('iq_billing_changes')->where('agreement_id', $agreement->id);
            $query = (clone $quotes)->where('id', $input['quote_id'])->where('user_id', $session->user_id)
                ->where('installation_id', $site->id)->where('connection_revision', $site->connection_revision);
            $change = $query->lockForUpdate()->first();
            abort_unless($change, 403);
            $digest = hash('sha256', $change->id . ':' . $session->challenge_id . ':' . $key);
            if ($change->confirmation_digest !== null) {
                abort_unless(hash_equals($change->confirmation_digest, $digest), 409);

                return $change->id;
            }
            abort_if($session->sensitive_consumed_at !== null || (int) $change->expires_at <= $now
                || $quotes->whereIn('state', ['processing', 'action_required', 'scheduled'])->exists(), 409);
            try {
                $matches = $billing->verifyBillingChange(
                    $agreement,
                    json_decode($change->terms, true, flags: JSON_THROW_ON_ERROR),
                    json_decode($change->financials, true, flags: JSON_THROW_ON_ERROR),
                    (int) $change->proration_at
                );
            } catch (ConnectionException | RuntimeException) {
                abort(503, 'The Stripe preview could not be rechecked.');
            }
            abort_unless($matches, 409, 'The charge changed. Request a new preview.');
            $query->update(['state' => 'processing', 'confirmation_digest' => $digest]);
            $sessionQuery->update(['sensitive_consumed_at' => $now, 'sensitive_idempotency' => $digest]);

            return $change->id;
        });

        return $this->billingResponse(['id' => $id, 'state' => $this->advanceChange($billing, $id)], 202);
    }

    /** Read only a previously accepted operation owned by the same verified IQ identity. */
    public function changeStatus(Request $request, string $operationId, CommercialStripeBilling $billing): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']) || CommercialStripeBilling::liveMode(), 404);
        $human = IqHumanSession::administrator($request);
        $site = $human ? IqHumanSession::billingInstallation($human) : null;
        abort_unless($human && $site && (int) $human->sensitive_expires_at > now()->timestamp, 403);
        abort_unless(DB::table('iq_billing_changes')->where('id', $operationId)->where('tenant_id', $human->tenant_id)
            ->where('user_id', $human->user_id)->where('installation_id', $site->id)->whereNotNull('confirmation_digest')->exists(), 403);

        return $this->billingResponse(['id' => $operationId, 'state' => $this->advanceChange($billing, $operationId, false)]);
    }

    /** A recoverable provider issue leaves the accepted change available for later readback. */
    private function advanceChange(CommercialStripeBilling $billing, string $id, bool $sendAuthorized = true): string
    {
        try {
            return $billing->advanceBillingChange($id, $sendAuthorized);
        } catch (ConnectionException | RuntimeException) {
            return 'processing';
        }
    }

    /** Validate IQ's request retry key before using it to reserve a change. */
    private function changeRequestKey(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/^[!-~]{16,128}$/D', $key), 422);

        return $key;
    }

    /** Return private, noncacheable billing data. */
    private function billingResponse(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }

    /** Require the targeted fresh IQ grants without falling back to browser cookies on bearer requests. */
    private function tenant(Request $request, int $now, string $action = 'listSubscriptions'): ?int
    {
        if ($request->headers->has('Authorization')) {
            $human = IqHumanSession::administrator($request);

            return $human && $human->sensitive_action === $action
                && (string) $human->sensitive_target === (string) $human->tenant_id
                && $human->sensitive_consumed_at === null && (int) $human->sensitive_expires_at > $now
                && IqHumanSession::billingInstallation($human) ? (int) $human->tenant_id : null;
        }
        $user = $request->user();

        return $user && $user->hasVerifiedEmail() && ($user->hasRole('admin') || $user->can('billing-subscription-manage'))
            ? (int) $user->tenant_id : null;
    }

    /**
     * Derive a subscription from reconciled paid-through and grace evidence.
     *
     * @return array<string, int|string>
     */
    private function subscription(object $row, int $now): array
    {
        $grace = CommercialStripeBilling::graceEndsAt($row, $now);
        $status = match (true) {
            $row->paid_through === null => 'pending',
            (int) $row->paid_through > $now => 'active',
            (bool) $row->renewal_payment_pending => 'pending',
            $grace > $now => 'grace',
            default => 'ended',
        };
        $item = [
            'id' => $row->id, 'product_id' => $row->product_id, 'currency' => strtoupper($row->currency),
            'interval' => $row->interval, 'production_sites' => (int) $row->quantity, 'status' => $status,
        ];
        if ($row->paid_through !== null) {
            $item['paid_through'] = Carbon::createFromTimestampUTC((int) $row->paid_through)->toIso8601String();
        }
        if ($status === 'grace') {
            $item['grace_ends_at'] = Carbon::createFromTimestampUTC($grace)->toIso8601String();
        }
        $scheduledAt = DB::table('iq_billing_changes')->where('agreement_id', $row->id)->where('state', 'scheduled')->value('effective_at');
        if ($scheduledAt !== null) {
            $item['scheduled_change_at'] = Carbon::createFromTimestampUTC((int) $scheduledAt)->toIso8601String();
        }

        return $item;
    }
}
