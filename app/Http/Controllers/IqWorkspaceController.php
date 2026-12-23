<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CommercialCatalogProduct;
use App\Support\Billing\CommercialStripeBilling;
use App\Support\Inertia\AuthShellPayloadBuilder;
use App\Support\Inertia\WordPressDirectoryAnalytics;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Provide tenant product navigation independently of MRP billing.
 */
final class IqWorkspaceController extends Controller
{
    /**
     * Render the selected tenant IQ section.
     */
    public function show(Request $request, AuthShellPayloadBuilder $shell, string $section = 'products'): Response
    {
        $user = $request->user();
        abort_unless($user->tenant_id, 403);
        $authorized = $user->hasVerifiedEmail()
            && ($user->hasRole('admin') || $user->can('billing-subscription-manage'));


        return Inertia::render('Iq/Index', [
            'shell' => $shell->build($request),
            'section' => $section,
            'accountInventory' => $authorized ? $this->accountInventory((int) $user->tenant_id, $section) : [],
            'accountInventoryAuthorized' => $authorized,
            'products' => $section === 'discover'
                ? CommercialCatalogProduct::query()->advertised()->orderBy('name')->limit(30)->get()->map->catalogEntry()
                : [],
            'billingUrl' => $request->user()->can('billing-subscription-manage')
                ? route('admin.index', ['tab' => 'billing'], absolute: false)
                : null,
            'agencyUrl' => app()->environment(['local', 'testing']) && $request->user()->hasVerifiedEmail()
                && $request->user()->hasRole('admin')
                && DB::table('tenants')->where('id', $request->user()->tenant_id)->where('iq_agency_enabled', true)->exists()
                ? route('iq.agency.index', absolute: false) : null,
        ]);
    }

    /**
     * Show connected websites and provider-backed records for this tenant.
     *
     * @return list<array<string, mixed>>
     */
    private function accountInventory(int $tenant, string $section): array
    {
        $result = match ($section) {
            'websites' => DB::table('iq_installations')->where('tenant_id', $tenant)
                ->orderBy('site_url')->limit(100)->get(['id', 'site_url', 'environment', 'revoked_at', 'refresh_expires_at']),
            'subscriptions' => DB::table('commercial_billing_agreements')->where('tenant_id', $tenant)
                ->whereNotNull('stripe_subscription_id')->orderByDesc('paid_through')->limit(100)
                ->get(['id', 'product_id', 'currency', 'interval', 'quantity', 'paid_through', 'cancel_at_period_end']),
            'licenses' => DB::table('iq_commercial_allocations as allocation')
                ->join('iq_installations as site', 'site.id', '=', 'allocation.installation_id')
                ->join('commercial_billing_agreements as agreement', 'agreement.id', '=', 'allocation.agreement_id')
                ->where('site.tenant_id', $tenant)->where('agreement.tenant_id', $tenant)
                ->whereNotNull('agreement.last_paid_invoice_id')->whereNotNull('agreement.stripe_subscription_id')
                ->orderBy('site.site_url')->limit(100)
                ->get(['site.id', 'site.site_url', 'site.revoked_at', 'agreement.product_id', 'agreement.paid_through',
                    'allocation.deactivated_at', 'agreement.renewal_failure_invoice_id',
                    'agreement.renewal_failure_period_end', 'agreement.renewal_failure_first_at',
                    'agreement.renewal_cutoff_canceled_at', 'agreement.cancel_at_period_end']),
            default => collect(),
        };

        $now = now()->timestamp;

        return $result->map(static function (object $row) use ($section, $now): array {
            $state = match ($section) {
                'websites' => $row->revoked_at !== null ? 'Disconnected'
                    : ((int) $row->refresh_expires_at > $now ? 'Connected' : 'Needs reconnection'),
                'licenses' => match (true) {
                    $row->deactivated_at !== null => 'Deactivated',
                    $row->revoked_at !== null => 'Website disconnected',
                    (int) $row->paid_through > $now => 'Paid through',
                    CommercialStripeBilling::graceEndsAt($row, $now) > $now => 'Payment grace period',
                    default => 'Outside paid period',
                },
                default => $row->cancel_at_period_end ? 'Ends after the paid period' : null,
            };

            return [
                'id' => $row->id, 'website' => $row->site_url ?? null, 'environment' => $row->environment ?? null,
                'product' => match ($row->product_id ?? null) {
                    'foomake-referrals-pro' => 'Referrals Pro',
                    default => $row->product_id ?? null,
                },
                'currency' => isset($row->currency) ? strtoupper($row->currency) : null,
                'interval' => $row->interval ?? null, 'seats' => $row->quantity ?? null,
                'paidThrough' => isset($row->paid_through) ? Carbon::createFromTimestampUTC((int) $row->paid_through)->toDateString() : null,
                'state' => $state,
            ];
        })->all();
    }

    /**
     * Render the dedicated publisher workspace for the platform owner.
     */
    public function publisher(
        Request $request,
        AuthShellPayloadBuilder $shell,
        WordPressDirectoryAnalytics $analytics,
        IqPublisherTrustController $trust
    ): Response
    {
        Gate::authorize('commercial-publisher-manage');

        $digest = config('services.iq.approved_stable_digest');

        return Inertia::render('Iq/Commercial', [
            'stableApprovalDigest' => app()->environment('production') && is_string($digest)
                && preg_match('/^[a-f0-9]{64}$/D', $digest) ? $digest : null,
            'preparedKeysets' => $trust->prepared(),
            'shell' => $shell->build($request),
            'catalogUrl' => route('admin.iq-commercial.catalog', absolute: false),
            'analyticsUrl' => route('admin.iq-commercial.analytics', absolute: false),
            'installationsUrl' => route('admin.iq-commercial.installations', absolute: false),
            'releasesUrl' => route('admin.iq-commercial.releases', absolute: false),
            'candidateUrl' => route('admin.iq-commercial.release-candidates', ['productId' => 'foomake-referrals'], false),
            'forceUpdatesUrl' => route('admin.iq-commercial.force-updates', absolute: false),
            'rollbackUrl' => route('admin.iq-commercial.rollback', absolute: false),
            'forceUpdatesAvailable' => IqPublisherCommandController::available(),
            'supportAvailable' => app()->environment(['local', 'testing']),
            'releaseApprovalAvailable' => app()->environment(['local', 'testing'])
                && config('services.iq.allow_release_publication') === true,
            'summary' => $this->publisherSummary(),
            'directoryPlugins' => $analytics->portfolio(),
            'catalogProducts' => CommercialCatalogProduct::query()->orderBy('name')->limit(5)
                ->get(['slug', 'name', 'visibility']),
        ]);
    }

    /** Report observable paid access and assignments without treating catalog or quote prices as revenue. */
    private function publisherSummary(): array
    {
        $now = now()->timestamp;
        $firstDay = now('UTC')->startOfDay()->subDays(27);
        $paid = DB::table('commercial_billing_agreements')->where('paid_through', '>', $now)
            ->whereNotNull('stripe_subscription_id')->whereNotNull('last_paid_invoice_id');
        $subscriptionGroups = (clone $paid)->select('product_id', 'currency', 'interval')
            ->selectRaw('COUNT(*) AS subscriptions')
            ->groupBy('product_id', 'currency', 'interval')
            ->orderBy('product_id')->orderBy('currency')->orderBy('interval')->get();
        $sites = DB::table('iq_commercial_allocations as assignment')
            ->joinSub((clone $paid)->select('id', 'tenant_id', 'product_id'), 'agreement', 'agreement.id', '=', 'assignment.agreement_id')
            ->join('iq_installations as site', function ($join): void {
                $join->on('site.id', '=', 'assignment.installation_id')->on('site.tenant_id', '=', 'agreement.tenant_id');
            })->whereNull('assignment.deactivated_at')->whereNull('site.revoked_at');
        $siteGroups = (clone $sites)->select('agreement.product_id', 'site.environment')
            ->selectRaw('COUNT(DISTINCT site.id) AS sites')->groupBy('agreement.product_id', 'site.environment')
            ->orderBy('agreement.product_id')->orderBy('site.environment')->get();
        $releases = DB::table('iq_publisher_channels as channel')
            ->join('iq_publisher_releases as release', 'release.id', '=', 'channel.release_id')
            ->where('release.status', 'published')->select('channel.product_id', 'channel.channel', 'release.version')
            ->orderBy('channel.product_id')->orderBy('channel.channel')->get();
        $inventory = DB::table('iq_commercial_allocations as assignment')
            ->join('commercial_billing_agreements as agreement', 'agreement.id', '=', 'assignment.agreement_id')
            ->join('iq_installations as site', function ($join): void {
                $join->on('site.id', '=', 'assignment.installation_id')->on('site.tenant_id', '=', 'agreement.tenant_id');
            })->select('agreement.product_id', 'site.site_url', 'site.environment', 'assignment.issued_at',
                'assignment.deactivated_at', 'agreement.paid_through', 'site.revoked_at')
            ->orderByDesc('assignment.issued_at')->orderBy('site.id')->orderBy('agreement.product_id')->limit(20)->get();
        $enrolled = DB::table('iq_installation_audits')->where('action', 'enrolled')
            ->selectRaw('MIN(occurred_at) AS enrolled_at')->groupBy('installation_id')
            ->havingRaw('MIN(occurred_at) >= ?', [$firstDay->timestamp])->pluck('enrolled_at')
            ->countBy(static fn ($stamp) => Carbon::createFromTimestampUTC((int) $stamp)->toDateString());

        return [
            'asOf' => now('UTC')->toIso8601String(),
            'products' => CommercialCatalogProduct::query()->where('visibility', 'published')->count(),
            'subscriptions' => $subscriptionGroups->sum('subscriptions'),
            'customers' => $paid->distinct()->count('tenant_id'),
            'sites' => (clone $sites)->distinct()->count('site.id'),
            'subscriptionGroups' => $subscriptionGroups,
            'siteGroups' => $siteGroups,
            'siteInventory' => $inventory,
            'enrollmentTrend' => array_map(static function (int $offset) use ($firstDay, $enrolled): array {
                $day = $firstDay->copy()->addDays($offset)->toDateString();

                return ['date' => $day, 'count' => $enrolled->get($day, 0)];
            }, range(0, 27)),
            'releases' => $releases,
        ];
    }

    /** Render retained WordPress.org observations for a verified publisher. */
    public function analytics(Request $request, AuthShellPayloadBuilder $shell, WordPressDirectoryAnalytics $analytics): Response
    {
        Gate::authorize('commercial-publisher-manage');
        $plugins = $analytics->portfolio();
        $slug = $request->query('plugin');
        $plugin = is_string($slug) ? collect($plugins)->firstWhere('slug', $slug) : null;
        abort_if($slug !== null && $plugin === null, 404);

        return Inertia::render('Iq/Analytics', [
            'shell' => $shell->build($request),
            'overviewUrl' => route('admin.iq-commercial.index', absolute: false),
            'analyticsUrl' => route('admin.iq-commercial.analytics', absolute: false),
            'syncUrl' => route('admin.iq-commercial.catalog.sync', absolute: false),
            'synchronization' => $analytics->synchronizationStatus(),
            'keywordUrl' => $plugin ? route('admin.iq-commercial.analytics.keywords', $slug, false) : null,
            'plugins' => $plugins,
            'selected' => $plugin,
            'metrics' => $plugin ? $analytics->detail($slug) : null,
        ]);
    }

    /** Save keywords for a verified directory listing, independently of historical observations. */
    public function saveKeywords(Request $request, string $plugin, WordPressDirectoryAnalytics $analytics): RedirectResponse
    {
        Gate::authorize('commercial-publisher-manage');
        abort_unless(collect($analytics->portfolio())->contains('slug', $plugin), 404);
        $input = $request->validate(['keywords' => ['present', 'nullable', 'string', 'max:3000']]);
        $terms = collect(preg_split('/\R/u', $input['keywords'] ?? ''))->map(trim(...))->filter()
            ->unique(static fn (string $term): string => mb_strtolower($term))->values();
        if ($terms->count() > 24 || $terms->contains(static fn (string $term): bool => mb_strlen($term) > 100)) {
            throw ValidationException::withMessages(['keywords' => 'Use up to 24 separate search terms, up to 100 characters each.']);
        }
        $analytics->replaceKeywords($plugin, $terms->all(), $request->user()->id);

        return redirect()->route('admin.iq-commercial.analytics', ['plugin' => $plugin]);
    }

    /** List only installations already registered with the publisher. */
    public function installations(Request $request, AuthShellPayloadBuilder $shell): Response
    {
        Gate::authorize('commercial-publisher-manage');
        $filters = $request->validate([
            'domain' => ['sometimes', 'nullable', 'string', 'max:120'],
            'scope' => ['sometimes', Rule::in(['paid'])],
            'environment' => ['sometimes', Rule::in(['production', 'staging', 'development', 'local'])],
            'enrolled_on' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $query = DB::table('iq_installations as site')->join('tenants as account', 'account.id', '=', 'site.tenant_id')
            ->select('site.id', 'site.site_url', 'site.environment', 'site.revoked_at', 'site.refresh_expires_at', 'account.tenant_name')
            ->selectSub(DB::table('iq_installation_audits')->whereColumn('installation_id', 'site.id')
                ->selectRaw('MIN(occurred_at)'), 'first_observed')
            ->selectSub(DB::table('iq_installation_audits')->whereColumn('installation_id', 'site.id')
                ->selectRaw('MAX(occurred_at)'), 'last_observed')
            ->when($filters['domain'] ?? null, fn ($q, $domain) => $q->whereLike('site.site_url', '%' . $domain . '%'))
            ->when($filters['environment'] ?? null, fn ($q, $environment) => $q->where('site.environment', $environment))
            ->when(($filters['scope'] ?? null) === 'paid', fn ($q) => $q->whereNull('site.revoked_at')
                ->whereExists(fn ($assignments) => $assignments->from('iq_commercial_allocations as seat')
                    ->join('commercial_billing_agreements as agreement', 'agreement.id', '=', 'seat.agreement_id')
                    ->whereColumn('seat.installation_id', 'site.id')->whereColumn('agreement.tenant_id', 'site.tenant_id')
                    ->whereNull('seat.deactivated_at')->whereNotNull('agreement.stripe_subscription_id')
                    ->whereNotNull('agreement.last_paid_invoice_id')->where('agreement.paid_through', '>', now()->timestamp)));
        if (isset($filters['enrolled_on'])) {
            $day = Carbon::parse($filters['enrolled_on'], 'UTC')->startOfDay();
            $enrollments = DB::table('iq_installation_audits')->where('action', 'enrolled')
                ->select('installation_id')->groupBy('installation_id')
                ->havingRaw('MIN(occurred_at) >= ? AND MIN(occurred_at) < ?', [$day->timestamp, $day->copy()->addDay()->timestamp]);
            $query->whereIn('site.id', $enrollments);
        }
        $installations = $query->orderByDesc('last_observed')->orderBy('site.id')->paginate(30)->appends($filters)
            ->through(fn ($site): array => $this->installationSummary($site));

        return Inertia::render('Iq/Installations', [
            'shell' => $shell->build($request),
            'overviewUrl' => route('admin.iq-commercial.index', absolute: false),
            'inventoryUrl' => route('admin.iq-commercial.installations', absolute: false),
            'installations' => $installations,
            'filters' => (object) $filters,
            'selected' => null,
        ]);
    }

    /** Explain the retained publisher records without exposing installation credentials. */
    public function installationDetail(Request $request, string $site, AuthShellPayloadBuilder $shell): Response
    {
        Gate::authorize('commercial-publisher-manage');
        $row = DB::table('iq_installations as site')->join('tenants as account', 'account.id', '=', 'site.tenant_id')
            ->where('site.id', $site)->first(['site.id', 'site.tenant_id', 'site.site_url', 'site.environment',
                'site.revoked_at', 'site.refresh_expires_at', 'account.tenant_name']);
        abort_unless($row, 404);
        $audits = DB::table('iq_installation_audits')->where('installation_id', $site);
        $row->first_observed = (clone $audits)->min('occurred_at');
        $row->last_observed = (clone $audits)->max('occurred_at');
        $account = (clone $audits)->join('users', 'users.id', '=', 'iq_installation_audits.actor_id')
            ->where('users.tenant_id', $row->tenant_id)->whereIn('action', ['enrolled', 'reconnected', 'reauthorized'])
            ->orderByDesc('occurred_at')->orderByDesc('iq_installation_audits.id')->value('users.email');
        $assignments = DB::table('iq_commercial_allocations as seat')
            ->join('commercial_billing_agreements as agreement', 'agreement.id', '=', 'seat.agreement_id')
            ->where('seat.installation_id', $site)->where('agreement.tenant_id', $row->tenant_id)
            ->get(['agreement.product_id', 'seat.issued_at', 'seat.deactivated_at', 'agreement.paid_through',
                'agreement.stripe_subscription_id', 'agreement.last_paid_invoice_id', 'agreement.cancel_at_period_end',
                'agreement.renewal_failure_invoice_id', 'agreement.renewal_failure_period_end',
                'agreement.renewal_failure_first_at', 'agreement.renewal_cutoff_canceled_at'])
            ->map(static function ($assignment) use ($row): array {
                $now = now()->timestamp;
                $graceEnd = CommercialStripeBilling::graceEndsAt($assignment, $now);
                $state = match (true) {
                    $assignment->deactivated_at !== null => 'Deactivated',
                    $row->revoked_at !== null => 'Connection revoked',
                    $assignment->stripe_subscription_id === null || $assignment->last_paid_invoice_id === null => 'Payment unverified',
                    (int) $assignment->paid_through > $now => 'Paid through',
                    $graceEnd > $now => 'Grace period',
                    default => 'Outside paid period',
                };

                return [
                    'product' => $assignment->product_id, 'issuedAt' => $assignment->issued_at,
                    'deactivatedAt' => $assignment->deactivated_at, 'paidThrough' => $assignment->paid_through,
                    'graceEndsAt' => $state === 'Grace period' ? $graceEnd : null, 'state' => $state,
                ];
            });
        $versions = DB::table('iq_update_commands as command')
            ->join('iq_publisher_releases as release', 'release.id', '=', 'command.release_id')
            ->where('command.installation_id', $site)->where('command.state', 'succeeded')
            ->whereNotNull('command.installed_version')->orderByDesc('command.attempted_at')->orderBy('command.id')
            ->limit(100)->get(['release.product_id', 'command.installed_version', 'command.attempted_at'])
            ->unique('product_id')->values();

        return Inertia::render('Iq/Installations', [
            'shell' => $shell->build($request),
            'overviewUrl' => route('admin.iq-commercial.index', absolute: false),
            'inventoryUrl' => route('admin.iq-commercial.installations', absolute: false),
            'installations' => null,
            'filters' => (object) [],
            'selected' => [
                ...$this->installationSummary($row), 'accountEmail' => $account, 'assignments' => $assignments,
                'versions' => $versions, 'events' => $audits->orderByDesc('occurred_at')->orderByDesc('id')
                    ->limit(50)->get(['action', 'occurred_at']),
            ],
        ]);
    }

    /** Project the site's known credential state rather than inferring that it is online. */
    private function installationSummary(object $site): array
    {
        return [
            'domain' => parse_url($site->site_url, PHP_URL_HOST) ?: $site->site_url,
            'environment' => $site->environment,
            'tenantName' => $site->tenant_name,
            'firstObserved' => $site->first_observed,
            'lastObserved' => $site->last_observed,
            'connection' => $site->revoked_at !== null ? 'Revoked'
                : ((int) $site->refresh_expires_at > now()->timestamp ? 'Authorized' : 'Reconnect required'),
            'url' => route('admin.iq-commercial.installations.show', $site->id, false),
        ];
    }
}
