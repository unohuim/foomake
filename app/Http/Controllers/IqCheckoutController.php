<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Billing\CommercialStripeBilling;
use App\Support\Billing\IqHumanSession;
use App\Support\Billing\ReferralsProLaunchCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

/** Test-mode checkout from a verified IQ installation. */
final class IqCheckoutController extends Controller
{
    /** Quote the server-controlled volume price for the exact quantity. */
    public function quote(Request $request, CommercialStripeBilling $billing): JsonResponse
    {
        $human = $this->buyer($request, handoverId: $request->input('handover_id'));
        $key = $this->requestKey($request);
        if (! $human || $key === null) {
            return $this->problem('forbidden', 403);
        }
        $input = Validator::make($request->all(), [
            'product_id' => ['required', Rule::in(['foomake-referrals'])],
            'edition_slug' => ['required', Rule::in(['foomake-referrals-pro'])],
            'currency' => ['required', Rule::in(['CAD', 'USD'])],
            'interval' => ['required', Rule::in(['month', 'year'])],
            'production_sites' => ['required', 'integer', 'min:1', 'max:' . ReferralsProLaunchCatalog::MAXIMUM_SELF_SERVE_SITES],
            'intended_for' => ['required', Rule::in(['own_business', 'client'])],
            'handover_id' => ['prohibited_unless:intended_for,own_business', 'uuid'],
            'client_id' => ['prohibited_unless:intended_for,client', 'uuid'],
            'new_client' => ['prohibited_unless:intended_for,client', 'array:name'],
            'new_client.name' => ['required_with:new_client', 'string', 'min:1', 'max:4000'],
            'consolidate' => ['prohibited'], 'consolidation' => ['prohibited'], 'consolidation_quote_id' => ['prohibited'],
        ]);
        if ($input->fails() || count($input->validated()) !== count($request->all())) {
            return $this->problem('invalid_selection', 422);
        }
        $selection = $input->validated();
        $currency = strtolower($selection['currency']);
        $quantity = (int) $selection['production_sites'];
        $interval = $selection['interval'];
        $fingerprint = hash('sha256', "$currency:$quantity:$interval");
        $beneficiary = [];
        if (isset($selection['handover_id'])) {
            $beneficiary['handover_id'] = $selection['handover_id'];
            $fingerprint = hash('sha256', $fingerprint . ':' . $selection['handover_id']);
        }
        if ($selection['intended_for'] === 'client') {
            $client = $selection['client_id'] ?? null;
            $name = isset($selection['new_client']) ? trim($selection['new_client']['name']) : null;
            if (($client === null) === ($name === null) || $name === '') {
                return $this->problem('invalid_selection', 422);
            }
            if (! User::query()->find($human->user_id)?->hasRole('admin')
                || ($client !== null && (! IqHumanSession::agencyManagementInstallation($human)
                    || ! DB::table('iq_agency_clients')->where('tenant_id', $human->tenant_id)->where('id', $client)->exists()))) {
                return $this->problem('forbidden', 403);
            }
            $beneficiary = ['agency_client_id' => $client, 'agency_new_client_name' => $name,
                'agency_connection_revision' => $human->authorized_connection_revision];
            $fingerprint = hash('sha256', json_encode([$currency, $quantity, $interval, $client, $name, $human->authorized_connection_revision], JSON_THROW_ON_ERROR));
        }
        $idempotency = hash('sha256', "$human->tenant_id:$human->user_id:$human->installation_uuid:$key");
        $row = DB::table('iq_checkout_quotes')->where('idempotency_digest', $idempotency)->first();
        if (! $row) {
            try {
                $schedule = CommercialStripeBilling::liveMode()
                    ? app(ReferralsProLaunchCatalog::class)->enrollmentSchedule() : null;
                $price = $billing->quote($currency, $interval, $quantity, $schedule);
            } catch (\DomainException | RuntimeException) {
                return $this->problem('price_unavailable', 503);
            }
            $now = now()->timestamp;
            DB::table('iq_checkout_quotes')->insertOrIgnore([
                ...$price, ...$beneficiary, 'price_schedule' => $schedule, 'id' => (string) Str::uuid(), 'tenant_id' => $human->tenant_id,
                'user_id' => $human->user_id, 'installation_uuid' => $human->installation_uuid,
                'installation_id' => $human->authorized_installation_id,
                'currency' => $currency, 'quantity' => $quantity, 'interval' => $interval,
                'idempotency_digest' => $idempotency, 'selection_digest' => $fingerprint,
                'issued_at' => $now, 'expires_at' => $now + 600,
            ]);
            $row = DB::table('iq_checkout_quotes')->where('idempotency_digest', $idempotency)->firstOrFail();
        }
        if (! hash_equals($row->selection_digest, $fingerprint) || (int) $row->expires_at <= now()->timestamp) {
            return $this->problem('quote_stale', 409);
        }

        return $this->result([
            'id' => $row->id, 'currency' => strtoupper($row->currency), 'price_version' => $row->price_id,
            'expires_at' => $this->time((int) $row->expires_at), 'effective_at' => $this->time((int) $row->issued_at),
            'base_amount' => (int) $row->amount, 'discount_amount' => 0, 'unused_time_credit' => 0,
            'tax_estimated' => false, 'amount_due' => (int) $row->amount,
        ], 201);
    }

    /** Consume the exact approval, then start or resume Stripe Checkout using durable idempotency. */
    public function start(Request $request, string $id, CommercialStripeBilling $billing): JsonResponse
    {
        $handoverId = DB::table('iq_checkout_quotes')->where('id', $id)->value('handover_id');
        $human = $this->buyer($request, handoverId: $handoverId);
        $key = $this->requestKey($request);
        $proof = $request->header('X-Commercial-Authorization');
        if (! $human || $key === null || ! is_string($proof) || $request->filled('continuation_id')) {
            return $this->problem('forbidden', 403);
        }
        if ($this->scopedQuote($human, $id)?->checkout_closed_at !== null) {
            return $this->problem('quote_stale', 409);
        }
        $quote = DB::transaction(function () use ($human, $id, $key, $proof): ?object {
            $row = $this->scopedQuote($human, $id);
            $session = IqHumanSession::activeAdministrator(DB::table('iq_human_sessions')
                ->where('challenge_id', $human->challenge_id)->lockForUpdate()->first());
            if ($row && $row->handover_id !== null) {
                DB::table('tenants')->where('id', $human->tenant_id)->lockForUpdate()->firstOrFail();
            }
            $site = DB::table('iq_installations')->where('id', $human->authorized_installation_id)->lockForUpdate()->first();
            $now = now()->timestamp;
            $handover = $row?->handover_id !== null && $session
                ? IqHandoverController::recipientInvitation($session, $row->handover_id) : null;
            $authorized = $row?->handover_id !== null
                ? $handover && $handover->accepted_at !== null && $handover->site_id === $site?->id
                : $session && IqHumanSession::billingInstallation($session);
            if (! $row || $row->checkout_closed_at !== null || ! $session || ! $site || ! $authorized
                || $session->sensitive_action !== 'startCheckout' || $session->sensitive_target !== $id
                || ($row->agency_connection_revision !== null && ((int) $site->connection_revision !== (int) $row->agency_connection_revision
                    || ! User::query()->find($session->user_id)?->hasRole('admin')))
                || (int) $session->sensitive_expires_at <= $now || (int) $row->expires_at <= $now
                || ! hash_equals($session->sensitive_digest, hash('sha256', $proof))) {
                return null;
            }
            $idempotency = hash('sha256', $key);
            if ($session->sensitive_consumed_at !== null) {
                return hash_equals($session->sensitive_idempotency, $idempotency) ? $row : null;
            }
            if (CommercialStripeBilling::liveMode()) {
                if (! app(ReferralsProLaunchCatalog::class)->authorizeCheckout($row, $now)) {
                    return null;
                }
            }
            DB::table('iq_human_sessions')->where('challenge_id', $session->challenge_id)->update([
                'sensitive_consumed_at' => $now, 'sensitive_idempotency' => $idempotency,
            ]);
            if ($handover) {
                DB::table('iq_client_handovers')->where('id', $handover->id)->whereNull('checkout_started_at')
                    ->update(['checkout_started_at' => $now]);
            }

            return $row;
        }, 3);
        if (! $quote) {
            return $this->problem('step_up_required', 403);
        }
        try {
            $url = $billing->start(Tenant::query()->findOrFail($quote->tenant_id), $quote->currency,
                $quote->interval, (int) $quote->quantity, $quote);
        } catch (\Illuminate\Http\Client\ConnectionException | RuntimeException) {
            return $this->problem('checkout_unavailable', 409);
        }

        return $this->result(['operation_id' => $quote->id, 'url' => $url], 201);
    }

    /** Present a fixed, secret-free return page while the original IQ tab checks payment. */
    public function hostedReturn(): Response
    {
        $nonce = base64_encode(random_bytes(16));

        return response()->view('iq.checkout-return', ['nonce' => $nonce], 200, [
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-$nonce'; frame-ancestors 'none'; base-uri 'none'",
        ]);
    }

    /** Report payment from the verified agreement projection, never from the return URL. */
    public function status(Request $request, string $id, CommercialStripeBilling $billing): JsonResponse
    {
        $handoverId = DB::table('iq_checkout_quotes')->where('id', $id)->value('handover_id');
        $human = $this->buyer($request, status: true, handoverId: $handoverId);
        $quote = $human ? $this->scopedQuote($human, $id) : null;
        if (! $quote || ($human->site_only && ($quote->agency_connection_revision === null
            || (int) $quote->agency_connection_revision !== $human->authorized_connection_revision))) {
            return $this->problem('forbidden', 403);
        }
        $agreement = DB::table('commercial_billing_agreements')->where('source_quote_id', $id)
            ->where('tenant_id', $human->tenant_id)->first();
        if ($quote->checkout_closed_at !== null) {
            return $this->result(['id' => $id, 'state' => 'canceled']);
        }
        if (! $agreement) {
            return $this->problem('not_found', 404);
        }
        if (($quote->handover_id !== null || $quote->price_schedule !== null)
            && $agreement->paid_through === null && $agreement->stripe_checkout_id !== null) {
            try {
                $progress = $billing->handoverCheckoutProgress($agreement->id, $agreement->stripe_checkout_id);
            } catch (\RuntimeException) {
                return $this->problem('provider_unavailable', 503);
            }

            $result = ['id' => $id, 'state' => $progress];
            if ($progress === 'action_required' && $agreement->stripe_checkout_url !== null) {
                $url = Crypt::decryptString($agreement->stripe_checkout_url);
                if (parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST) === 'checkout.stripe.com') {
                    $result['action_url'] = $url;
                }
            }

            return $this->result($result);
        }

        return $this->result(['id' => $id, 'state' => $agreement->paid_through === null ? 'pending' : 'succeeded']);
    }

    /** Verify the human and installation, with a separate switch for new live orders. */
    private function buyer(Request $request, bool $status = false, mixed $handoverId = null): ?object
    {
        if (! app()->environment(['testing', 'local']) && ! (CommercialStripeBilling::liveMode()
            && ($status || CommercialStripeBilling::liveSalesEnabled()))) {
            return null;
        }
        $human = IqHumanSession::administrator($request);
        if ($handoverId !== null) {
            $handover = $human && is_string($handoverId) && Str::isUuid($handoverId)
                ? IqHandoverController::recipientInvitation($human, $handoverId, readback: $status) : null;
            if (! $handover || $handover->product_snapshot !== null || $handover->accepted_at === null) {
                return null;
            }
            $human->authorized_installation_id = $handover->site_id;
            $human->authorized_connection_revision = null;
            $human->site_only = false;

            return $human;
        }
        $site = $human ? IqHumanSession::billingInstallation($human) : null;
        $siteOnly = $site === null;
        if ($siteOnly && $status && $human) {
            $site = IqHumanSession::activeInstallation($human);
        }
        if (! $site) {
            return null;
        }
        $human->authorized_installation_id = $site->id;
        $human->authorized_connection_revision = (int) $site->connection_revision;
        $human->site_only = $siteOnly;

        return $human;
    }

    /** Bind reads and mutations to the original buyer, tenant and logical website. */
    private function scopedQuote(object $human, string $id): ?object
    {
        return DB::table('iq_checkout_quotes')->where('id', $id)->where('tenant_id', $human->tenant_id)
            ->where('user_id', $human->user_id)->where(function ($query) use ($human): void {
                $query->where('installation_id', $human->authorized_installation_id)
                    ->orWhere(fn ($legacy) => $legacy->whereNull('installation_id')->where('installation_uuid', $human->installation_uuid));
            })->first();
    }

    /** Read a valid idempotency key from the API request. */
    private function requestKey(Request $request): ?string
    {
        $key = $request->header('Idempotency-Key');

        return is_string($key) && preg_match('/^[!-~]{16,128}$/D', $key) ? $key : null;
    }

    /** Serialize the quoted timestamp in the shared format. */
    private function time(int $time): string
    {
        return Carbon::createFromTimestampUTC($time)->toIso8601String();
    }

    /** Return non-cacheable checkout data. */
    private function result(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'no-store']);
    }

    /** Use the shared stable problem fields without exposing provider details. */
    private function problem(string $code, int $status): JsonResponse
    {
        return $this->result(['code' => $code, 'message' => 'IQ test checkout could not complete this request.',
            'request_id' => (string) Str::uuid()], $status);
    }
}
