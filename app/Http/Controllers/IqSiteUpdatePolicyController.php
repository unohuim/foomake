<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Billing\IqDeclaredSite;
use App\Support\Billing\IqHumanSession;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Manage policy for the licensed site in the current verified IQ human context. */
final class IqSiteUpdatePolicyController extends Controller
{
    /** Read this website's selected channel and scheduling preferences. */
    public function show(Request $request, string $siteId, string $productId): JsonResponse
    {
        $human = IqHumanSession::administrator($request);
        if ($human === null || $request->query() !== [] || ! self::target($human, $siteId, $productId)) {
            return $this->problem('forbidden', 403);
        }

        return $this->result(self::current($siteId, $productId));
    }

    /** Atomically consume the exact step-up and record the accepted revision. */
    public function update(Request $request, string $siteId, string $productId): JsonResponse
    {
        $human = IqHumanSession::administrator($request);
        $proof = $request->header('X-Commercial-Authorization');
        $key = $request->header('Idempotency-Key');
        if (! $human || ! is_string($proof) || ! is_string($key) || ! preg_match('/^[!-~]{16,128}$/D', $key)
            || ! self::target($human, $siteId, $productId)) {
            return $this->problem('forbidden', 403);
        }
        $fields = ['policy', 'channel', 'revision', 'timezone', 'window_start', 'window_end', 'weekdays'];
        $input = Validator::make($request->all(), [
            'policy' => ['required', Rule::in(['manual', 'scheduled', 'automatic'])],
            'channel' => ['required', Rule::in(['stable', 'beta', 'development'])],
            'revision' => ['required', 'integer', 'min:0'],
            'timezone' => ['required_if:policy,scheduled', 'prohibited_unless:policy,scheduled', Rule::in(DateTimeZone::listIdentifiers())],
            'window_start' => ['required_if:policy,scheduled', 'prohibited_unless:policy,scheduled', 'date_format:H:i'],
            'window_end' => ['required_if:policy,scheduled', 'prohibited_unless:policy,scheduled', 'date_format:H:i', 'different:window_start'],
            'weekdays' => ['required_if:policy,scheduled', 'prohibited_unless:policy,scheduled', 'array', 'list', 'min:1', 'max:7'],
            'weekdays.*' => ['integer', 'between:1,7', 'distinct'],
        ]);
        if ($input->fails() || array_diff(array_keys($request->all()), $fields) !== []) {
            return $this->problem('invalid_policy', 422);
        }
        $policy = $input->validated();
        $policy['revision'] = (int) $policy['revision'];
        if (isset($policy['weekdays'])) {
            $policy['weekdays'] = array_map('intval', $policy['weekdays']);
            sort($policy['weekdays'], SORT_NUMERIC);
        }
        ksort($policy);
        $digest = hash('sha256', $key . ':' . $siteId . ':' . $productId . ':' . json_encode($policy, JSON_THROW_ON_ERROR));
        [$status, $result] = DB::transaction(function () use ($human, $proof, $siteId, $productId, $policy, $digest): array {
            $session = IqHumanSession::activeAdministrator(DB::table('iq_human_sessions')
                ->where('challenge_id', $human->challenge_id)->lockForUpdate()->first());
            if (! $session || $session->sensitive_action !== 'putUpdatePolicy' || $session->sensitive_target !== $siteId
                || (int) $session->sensitive_expires_at <= now()->timestamp || ! is_string($session->sensitive_digest)
                || ! hash_equals($session->sensitive_digest, hash('sha256', $proof))
                || ! self::target($session, $siteId, $productId, lock: true)) {
                return [403, []];
            }
            if ($session->sensitive_consumed_at !== null) {
                $prior = DB::table('iq_site_update_policy_audits')->where('human_id', $session->challenge_id)->first();

                return $prior && hash_equals($prior->request_digest, $digest)
                    ? [200, json_decode($prior->result, true, 8, JSON_THROW_ON_ERROR)] : [409, []];
            }
            if ($policy['revision'] !== self::current($siteId, $productId)['revision']) {
                return [409, []];
            }
            $policy['revision']++;
            $encoded = json_encode($policy, JSON_THROW_ON_ERROR);
            DB::table('iq_site_update_policies')->updateOrInsert([
                'installation_id' => $siteId, 'product_id' => $productId,
            ], ['revision' => $policy['revision'], 'policy' => $encoded]);
            DB::table('iq_site_update_policy_audits')->insert([
                'human_id' => $session->challenge_id, 'installation_id' => $siteId, 'product_id' => $productId,
                'actor_id' => $session->user_id, 'request_digest' => $digest, 'result' => $encoded, 'occurred_at' => now(),
            ]);
            DB::table('iq_human_sessions')->where('challenge_id', $session->challenge_id)->update([
                'sensitive_consumed_at' => now()->timestamp, 'sensitive_idempotency' => $digest,
            ]);

            return [200, $policy];
        }, 3);

        return $status === 200 ? $this->result($result) : $this->problem($status === 403 ? 'forbidden' : 'stale_revision', $status);
    }

    /** Return the current policy of an already authorized site-product pair. */
    public static function current(string $siteId, string $productId): array
    {
        $policy = DB::table('iq_site_update_policies')->where('installation_id', $siteId)->where('product_id', $productId)->value('policy');

        return $policy ? json_decode($policy, true, 8, JSON_THROW_ON_ERROR) : ['policy' => 'manual', 'channel' => 'stable', 'revision' => 0];
    }

    /** Cap background delivery at the first UTC minute outside the saved local window. */
    public static function automaticDeadline(array $policy, int $now): ?int
    {
        if ($policy['policy'] === 'automatic') {
            return $now + 300;
        }
        if ($policy['policy'] !== 'scheduled') {
            return null;
        }
        $timezone = new DateTimeZone($policy['timezone']);
        $start = $policy['window_start'];
        $end = $policy['window_end'];
        $weekdays = $policy['weekdays'];
        $within = static function (int $instant) use ($timezone, $start, $end, $weekdays): bool {
            $local = (new DateTimeImmutable('@' . $instant))->setTimezone($timezone);
            $time = $local->format('H:i');
            $day = (int) $local->format('N');
            if ($start < $end) {
                return in_array($day, $weekdays, true) && $start <= $time && $time < $end;
            }

            return ($time >= $start && in_array($day, $weekdays, true))
                || ($time < $end && in_array($day === 1 ? 7 : $day - 1, $weekdays, true));
        };
        if (! $within($now)) {
            return null;
        }
        for ($minute = (intdiv($now, 60) + 1) * 60; $minute < $now + 300; $minute += 60) {
            if (! $within($minute)) {
                return $minute;
            }
        }

        return $now + 300;
    }

    /** Confine the feature to the paid own-site installation and product. */
    public static function target(object $human, string $siteId, string $productId, bool $lock = false): ?object
    {
        if ($productId !== 'foomake-referrals' || ! is_string($human->site_url)) {
            return null;
        }
        return DB::table('iq_installations as site')
            ->join('iq_commercial_allocations as allocation', 'allocation.installation_id', '=', 'site.id')
            ->whereNull('allocation.deactivated_at')
            ->join('commercial_billing_agreements as agreement', 'agreement.id', '=', 'allocation.agreement_id')
            ->where('site.id', $siteId)->where('site.tenant_id', $human->tenant_id)
            ->whereColumn('agreement.tenant_id', 'site.tenant_id')->where('site.installation_uuid', $human->installation_uuid)
            ->where('site.site_url', IqDeclaredSite::canonical($human->site_url))->whereNull('site.revoked_at')
            ->where('agreement.product_id', 'foomake-referrals-pro')->where('agreement.paid_through', '>', now()->timestamp)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first(['site.id']);
    }

    /** Serialize the current authenticated policy without cache reuse. */
    private function result(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'no-store']);
    }

    /** Avoid exposing other websites or their policy revisions on error. */
    private function problem(string $code, int $status): JsonResponse
    {
        return $this->result(['code' => $code, 'message' => 'The site update policy request could not be completed.',
            'request_id' => (string) Str::uuid()], $status);
    }
}
