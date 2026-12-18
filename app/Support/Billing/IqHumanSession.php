<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Resolve a verified human site administrator with current tenant membership. */
final class IqHumanSession
{
    /** Only a human session can administer an installation. */
    public static function administrator(Request $request): ?object
    {
        $token = $request->bearerToken();
        if (! is_string($token) || ! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }

        return self::activeAdministrator(DB::table('iq_human_sessions')->where('token_digest', hash('sha256', $token))->first());
    }

    /** Recheck current user and membership whenever a stored parent session is used. */
    public static function activeAdministrator(?object $session): ?object
    {
        if (! $session || $session->revoked_at !== null || (int) $session->expires_at <= now()->timestamp) {
            return null;
        }
        $user = User::query()->find($session->user_id);

        return $user && $user->hasVerifiedEmail() && (int) $user->tenant_id === (int) $session->tenant_id
            && ($user->hasRole('admin') || $user->can('billing-subscription-manage')) ? $session : null;
    }

    /** Match an active installation to the human session's tenant and declared website. */
    public static function activeInstallation(object $session): ?object
    {
        $site = DB::table('iq_installations')->where('tenant_id', $session->tenant_id)
            ->where('installation_uuid', $session->installation_uuid)->whereNull('revoked_at')->first();

        return $site && is_string($session->site_url) && IqDeclaredSite::canonical($session->site_url) === $site->site_url
            ? $site : null;
    }

    /** Client installations never receive tenant billing data, including from an authenticated agency administrator. */
    public static function billingInstallation(object $session): ?object
    {
        $site = self::activeInstallation($session);
        if (! $site || $site->agency_client_id !== null) {
            return null;
        }
        $agency = (bool) DB::table('tenants')->where('id', $session->tenant_id)->value('iq_agency_enabled');

        return ! $agency || self::isAgencyManagementRevision($site) ? $site : null;
    }

    /** Additional portfolio authority belongs to an agency administrator on a publisher-trusted connection. */
    public static function agencyManagementInstallation(object $session): ?object
    {
        $site = self::activeInstallation($session);
        $user = User::query()->find($session->user_id);

        return $site && $site->agency_client_id === null && self::isAgencyManagementRevision($site)
            && $user?->hasRole('admin')
            && DB::table('tenants')->where('id', $session->tenant_id)->where('iq_agency_enabled', true)->exists() ? $site : null;
    }

    /** Scope a client registration intent to the current administrator and connection. */
    public static function agencyClientIntents(object $session, object $site): Builder
    {
        return DB::table('iq_agency_client_intents')->where('tenant_id', $session->tenant_id)
            ->where('user_id', $session->user_id)->where('installation_id', $site->id)
            ->where('connection_revision', $site->connection_revision)->where('expires_at', '>', now()->timestamp);
    }

    /** Reconnecting a website invalidates trust from the previous installation credential generation. */
    private static function isAgencyManagementRevision(object $site): bool
    {
        return $site->agency_management_revision !== null
            && (int) $site->agency_management_revision === (int) $site->connection_revision;
    }
}
