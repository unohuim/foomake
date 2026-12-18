<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Notifications\IqAgencyApproval;
use App\Support\Inertia\AuthShellPayloadBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

final class IqAgencyManagementController extends Controller
{
    /** Render the first-party controls only for the enabled agency's administrator. */
    public function index(Request $request, AuthShellPayloadBuilder $shell): Response
    {
        $user = $this->administrator($request);

        return $this->page($request, $shell, [
            'websites' => DB::table('iq_installations')->where('tenant_id', $user->tenant_id)
                ->whereNull('revoked_at')->whereNull('agency_client_id')->orderBy('site_url')
                ->get(['id', 'site_url', 'connection_revision', 'agency_management_revision']),
            'clients' => DB::table('iq_agency_clients')->where('tenant_id', $user->tenant_id)
                ->orderBy('id')->simplePaginate(25, ['id', 'name']),
            'requestUrl' => route('iq.agency.request', absolute: false),
        ]);
    }

    /** Reserve the proposed change and send an exact, short-lived approval to the verified user. */
    public function requestApproval(Request $request): RedirectResponse
    {
        $user = $this->administrator($request);
        $input = $request->validate([
            'action' => ['required', Rule::in(['trust_site', 'create_client', 'rename_client'])],
            'site_id' => ['required_if:action,trust_site', 'prohibited_unless:action,trust_site', 'uuid'],
            'client_id' => ['required_if:action,rename_client', 'prohibited_unless:action,rename_client', 'uuid'],
            'name' => ['required_unless:action,trust_site', 'prohibited_if:action,trust_site', 'string', 'max:4000'],
        ]);
        abort_unless(count($input) === count($request->except('_token')), 422);
        $site = isset($input['site_id']) ? $this->managementSite((int) $user->tenant_id, $input['site_id']) : null;
        $client = isset($input['client_id']) ? $this->client((int) $user->tenant_id, $input['client_id']) : null;
        $name = isset($input['name']) ? trim($input['name']) : null;
        abort_if($name === '', 422);
        $transport = config('mail.mailers.' . config('mail.default') . '.transport');
        abort_unless(in_array($transport, ['smtp', 'ses', 'ses-v2', 'postmark', 'resend', 'sendmail', 'array'], true), 503);
        $approval = (string) Str::uuid();
        $expires = now()->addMinutes(10);
        DB::table('iq_agency_approvals')->insert([
            'id' => $approval, 'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'action' => $input['action'],
            'email_digest' => hash('sha256', Str::lower($user->email)),
            'target_id' => $site->id ?? $client->id ?? null, 'connection_revision' => $site->connection_revision ?? null,
            'name' => $name, 'expires_at' => $expires->timestamp,
        ]);
        $user->notify(new IqAgencyApproval(URL::temporarySignedRoute('iq.agency.approval', $expires, ['approval' => $approval])));

        return redirect()->route('iq.agency.index')->with('agency_notice', __('Check your email to review and approve the change.'));
    }

    /** Present the approved target on the publisher site without altering it when email scanners follow the link. */
    public function review(Request $request, AuthShellPayloadBuilder $shell, string $approval): Response
    {
        $user = $this->administrator($request);
        $intent = $this->approval($user, $approval);
        $subject = match ($intent->action) {
            'trust_site' => $this->managementSite((int) $user->tenant_id, $intent->target_id)->site_url,
            default => $intent->name,
        };

        return $this->page($request, $shell, ['review' => [
            'action' => $intent->action, 'subject' => $subject, 'url' => $request->fullUrl(),
        ]]);
    }

    /** Consume the owner-bound approval and its stored fields in the same transaction as the change. */
    public function confirm(Request $request, string $approval): RedirectResponse
    {
        $user = $this->administrator($request);
        abort_unless(array_diff(array_keys($request->all()), ['_token', 'signature', 'expires']) === [], 422);
        DB::transaction(function () use ($user, $approval): void {
            $intent = $this->approval($user, $approval, lock: true);
            if ($intent->used_at !== null) {
                return;
            }
            $tenant = (int) $user->tenant_id;
            if ($intent->action === 'trust_site') {
                $site = $this->managementSite($tenant, $intent->target_id, lock: true);
                abort_unless((int) $site->connection_revision === (int) $intent->connection_revision, 409);
                DB::table('iq_installations')->where('tenant_id', $tenant)->where('id', $site->id)
                    ->update(['agency_management_revision' => $site->connection_revision]);
            } elseif ($intent->action === 'create_client') {
                DB::table('iq_agency_clients')->insert(['id' => $intent->id, 'tenant_id' => $tenant, 'name' => $intent->name]);
            } else {
                $client = $this->client($tenant, $intent->target_id);
                DB::table('iq_agency_clients')->where('tenant_id', $tenant)->where('id', $client->id)->update(['name' => $intent->name]);
            }
            DB::table('iq_agency_approvals')->where('id', $intent->id)->where('tenant_id', $tenant)->update(['used_at' => now()->timestamp]);
        }, 3);

        return redirect()->route('iq.agency.index')->with('agency_notice', __('Agency change confirmed.'));
    }

    /** Enforce tenant membership, email verification and agency enablement on each first-party request. */
    private function administrator(Request $request): User
    {
        $user = $request->user();
        abort_unless(app()->environment(['local', 'testing']), 404);
        abort_unless($user && $user->hasVerifiedEmail() && $user->hasRole('admin')
            && DB::table('tenants')->where('id', $user->tenant_id)->where('iq_agency_enabled', true)->exists(), 403);

        return $user;
    }

    /** Scope the pending action and its replay to the original verified user. */
    private function approval(User $user, string $id, bool $lock = false): object
    {
        $intent = DB::table('iq_agency_approvals')->where('id', $id)->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)->when($lock, fn ($query) => $query->lockForUpdate())->first();
        abort_unless($intent && (int) $intent->expires_at > now()->timestamp
            && hash_equals($intent->email_digest, hash('sha256', Str::lower($user->email))), 403);

        return $intent;
    }

    /** Only the agency's own connected websites qualify for management trust. */
    private function managementSite(int $tenant, string $id, bool $lock = false): object
    {
        $site = DB::table('iq_installations')->where('id', $id)->where('tenant_id', $tenant)
            ->whereNull('agency_client_id')->whereNull('revoked_at')->when($lock, fn ($query) => $query->lockForUpdate())->first();
        abort_unless($site, 403);

        return $site;
    }

    /** Resolve an agency's own client by opaque identifier. */
    private function client(int $tenant, string $id): object
    {
        $client = DB::table('iq_agency_clients')->where('id', $id)->where('tenant_id', $tenant)->first();
        abort_unless($client, 403);

        return $client;
    }

    /** Keep authority and the signed URL private to the first-party browser. */
    private function page(Request $request, AuthShellPayloadBuilder $shell, array $props): Response
    {
        return Inertia::render('Iq/AgencyManagement', $props + [
            'shell' => $shell->build($request), 'csrf' => csrf_token(), 'notice' => $request->session()->get('agency_notice'),
            'returnUrl' => route('iq.agency.index', absolute: false),
        ])->toResponse($request)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
