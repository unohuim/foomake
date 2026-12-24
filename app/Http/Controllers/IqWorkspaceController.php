<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CommercialCatalogProduct;
use App\Models\User;
use App\Support\Billing\CommercialStripeBilling;
use App\Support\Billing\StripeBillingService;
use App\Support\Billing\TenantBillingEntitlement;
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
        $billingUrl = $user->can('billing-subscription-manage')
            ? route('admin.index', ['tab' => 'billing'], absolute: false) : null;
        $catalog = in_array($section, ['products', 'discover', 'subscriptions'], true) ? $this->portalCatalog() : [];
        $sites = $authorized && in_array($section, ['products', 'discover', 'subscriptions'], true)
            ? DB::table('iq_installations')->where('tenant_id', $user->tenant_id)->whereNull('revoked_at')
                ->where('refresh_expires_at', '>', now()->timestamp)->orderBy('site_url')
                ->get(['id', 'site_url', 'product_inventory', 'product_inventory_observed_at']) : collect();
        $wpUrl = $sites->first() ? rtrim($sites->first()->site_url, '/') . '/wp-admin/admin.php?page=foomake-iq' : null;
        $subscriptions = $authorized && in_array($section, ['products', 'subscriptions'], true)
            ? $this->portalSubscriptions($user, $catalog, $billingUrl, $wpUrl, $section === 'subscriptions') : [];

        return Inertia::render('Iq/Index', [
            'shell' => $shell->build($request),
            'section' => $section,
            'accountInventory' => $authorized ? $this->accountInventory((int) $user->tenant_id, $section) : [],
            'accountInventoryAuthorized' => $authorized,
            'portalProducts' => match ($section) {
                'products' => $authorized ? $this->ownedProducts($catalog, $sites, $subscriptions, $wpUrl) : [],
                'discover' => $this->discoverProducts($catalog, $user, $billingUrl, $wpUrl),
                default => [],
            },
            'portalSubscriptions' => $section === 'subscriptions' ? $subscriptions : [],
            'priceCurrency' => strtoupper((string) $user->tenant->currency_code) === 'CAD' ? 'CAD' : 'USD',
            'priceCatalogUrl' => '/api/commercial/v1/catalog/foomake-referrals',
            'inventoryNeedsSync' => $section === 'products' && $sites->contains(static fn (object $site): bool => $site->product_inventory === null),
            'billingUrl' => $billingUrl,
            'agencyUrl' => app()->environment(['local', 'testing']) && $request->user()->hasVerifiedEmail()
                && $request->user()->hasRole('admin')
                && DB::table('tenants')->where('id', $request->user()->tenant_id)->where('iq_agency_enabled', true)->exists()
                ? route('iq.agency.index', absolute: false) : null,
        ]);
    }

    /** Merge publisher metadata with the built-in services and shared platform vocabulary. */
    private function portalCatalog(): array
    {
        $defaults = config('iq_catalog.products');
        $records = CommercialCatalogProduct::query()->orderBy('name')->get()->keyBy('slug');
        $platforms = config('iq_catalog.platforms');
        $catalog = [];

        foreach (array_unique([...array_keys($defaults), ...$records->keys()->all()]) as $slug) {
            $record = $records->get($slug);
            $base = $defaults[$slug] ?? [];
            $directory = collect($record?->editions ?? [])->firstWhere('slug', $slug)['directory_url'] ?? null;
            $visibility = $record?->visibility ?? $base['visibility'] ?? 'draft';
            if ($slug === 'foomake-iq' && $visibility === 'draft') {
                $visibility = 'coming_soon';
            }
            $platformKeys = $record?->platforms ?: ($base['platforms'] ?? []);
            if ($platformKeys === [] && $record?->editions) {
                $platformKeys = collect($record->editions)->map(static fn (array $edition): string =>
                    filled(data_get($edition, 'compatibility.wc')) ? 'woocommerce' : 'wordpress')->unique()->all();
            }
            $catalog[$slug] = [
                'slug' => $slug,
                'name' => $slug === 'foomake-referrals' ? $base['name'] : ($record?->name ?? $base['name'] ?? $slug),
                'description' => $record?->description ?? $base['description'] ?? '',
                'visibility' => $visibility,
                'platforms' => collect($platformKeys)
                    ->map(static fn (string $key): ?string => $platforms[$key] ?? null)->filter()->unique()->values()->all(),
                'directoryUrl' => $visibility === 'published' ? $directory : null,
            ];
        }

        return $catalog;
    }

    /** Select only advertised products and the actions applicable to this customer. */
    private function discoverProducts(array $catalog, User $user, ?string $billingUrl, ?string $wpUrl): array
    {
        $mrp = app(TenantBillingEntitlement::class);
        $mrpPrice = null;
        try {
            $mrpPrice = app(StripeBillingService::class)->publishedSubscriptionPrice();
        } catch (\RuntimeException) {
            // Keep the product and trial discovery available during a pricing outage.
        }

        return collect($catalog)->whereIn('visibility', ['published', 'coming_soon'])
            ->map(function (array $product) use ($user, $mrp, $mrpPrice, $billingUrl, $wpUrl): array {
                $action = match ($product['slug']) {
                    'foomake-iq' => $wpUrl ? ['label' => 'Open IQ', 'url' => $wpUrl . '#home'] : null,
                    'foomake-mrp' => $mrp->allowsMrpFor($user) ? ['label' => 'Open MRP', 'url' => route('dashboard', absolute: false)]
                        : ($billingUrl && $user->hasVerifiedEmail()
                            ? ['label' => $user->tenant->trial_ends_at === null ? 'Start 7-day trial' : 'Manage MRP billing',
                                'url' => $billingUrl . ($user->tenant->trial_ends_at === null ? '#mrp-trial' : '')] : null),
                    'foomake-referrals-pro' => $wpUrl ? ['label' => 'Open Referrals Pro in IQ',
                        'url' => $wpUrl . '#products/foomake-referrals-pro'] : null,
                    default => $product['directoryUrl'] ? ['label' => 'View on WordPress.org', 'url' => $product['directoryUrl']] : null,
                };

                return $product + ['action' => $action, 'price' => $product['slug'] === 'foomake-mrp' ? $mrpPrice : null];
            })->values()->all();
    }

    /** Group only owned subscriptions and observed installations, without inferring a Free or Pro license. */
    private function ownedProducts(array $catalog, iterable $sites, array $subscriptions, ?string $wpUrl): array
    {
        $observed = [];
        foreach ($sites as $site) {
            $inventory = json_decode($site->product_inventory ?? '', true);
            $matches = ($inventory['site_url'] ?? null) === $site->site_url;
            $plugins = $matches ? array_column($inventory['products'] ?? [], null, 'slug') : [];
            $plugins['foomake-iq'] ??= ['version' => null, 'active' => true];
            foreach ($plugins as $slug => $plugin) {
                $observed[$slug][] = [
                    'website' => $site->site_url, 'version' => $plugin['version'], 'active' => $plugin['active'],
                    'observedAt' => $matches && $plugin['version'] ? $this->portalDate($site->product_inventory_observed_at) : null,
                ];
            }
        }
        $plans = collect($subscriptions)->filter(static fn (array $row): bool => $row['owned'])->keyBy('slug');

        return collect($catalog)->filter(static fn (array $product): bool => isset($observed[$product['slug']]) || $plans->has($product['slug']))
            ->map(static function (array $product) use ($observed, $plans, $wpUrl): array {
                $slug = $product['slug'];
                $installations = $observed[$slug] ?? [];
                $plan = $plans->get($slug);
                $action = $plan['action'] ?? ($wpUrl
                    ? ['label' => 'Open in IQ', 'url' => $wpUrl . '#products/' . $slug] : null);

                return $product + [
                    'installations' => $installations,
                    'subscription' => $plan,
                    'state' => $plan['state'] ?? ($slug === 'foomake-iq' ? 'Connected'
                        : (collect($installations)->contains('active', true) ? 'Installed' : 'Installed · inactive')),
                    'action' => $action,
                    'upgrade' => $slug === 'foomake-referrals' && ! $plans->has('foomake-referrals-pro')
                        ? route('iq.index', ['section' => 'discover'], absolute: false) . '#foomake-referrals-pro' : null,
                ];
            })->values()->all();
    }

    /** Project local entitlement and renewal state without retrieving unrelated tenant billing data. */
    private function portalSubscriptions(User $user, array $catalog, ?string $billingUrl, ?string $wpUrl, bool $withProviderTerms): array
    {
        $now = now()->timestamp;
        $tenant = $user->tenant;
        $mrp = app(TenantBillingEntitlement::class);
        $plans = DB::table('commercial_billing_agreements')->where('tenant_id', $tenant->id)
            ->whereNotNull('stripe_subscription_id')->orderBy('product_id')->get()
            ->map(function (object $agreement) use ($catalog, $now, $billingUrl, $wpUrl): array {
                $paid = (int) $agreement->paid_through > $now;
                $grace = CommercialStripeBilling::graceEndsAt($agreement, $now);
                $verified = $agreement->last_paid_invoice_id !== null;
                $state = match (true) {
                    $agreement->renewal_cutoff_canceled_at !== null => 'Canceled',
                    $paid && (bool) $agreement->cancel_at_period_end => 'Ends after the paid period',
                    $paid && $verified => 'Active',
                    $grace > $now => 'Payment grace period',
                    ! $verified => 'Payment unconfirmed',
                    default => 'Access ended',
                };

                return [
                    'slug' => $agreement->product_id, 'id' => $agreement->id,
                    'name' => $catalog[$agreement->product_id]['name'] ?? $agreement->product_id,
                    'platforms' => $catalog[$agreement->product_id]['platforms'] ?? [],
                    'kind' => 'plugin', 'state' => $state, 'owned' => $verified,
                    'interval' => $agreement->interval, 'currency' => strtoupper($agreement->currency), 'seats' => $agreement->quantity,
                    'periodEnds' => $this->portalDate($agreement->paid_through),
                    'periodLabel' => $paid && $state === 'Active' ? 'Next renewal' : 'Paid through',
                    'graceEnds' => $grace > $now ? $this->portalDate($grace) : null,
                    'action' => $billingUrl && $wpUrl ? ['label' => 'Manage in IQ', 'url' => $wpUrl . '#billing'] : null,
                ];
            })->all();

        $trial = $mrp->isTrialActive($tenant);
        $active = $mrp->hasActiveSubscription($tenant);
        $exempt = $mrp->isBillingExempt($tenant);
        if ($trial || $active || $exempt || $tenant->billing_provider_subscription_id !== null) {
            $terms = null;
            if ($withProviderTerms && $active) {
                try {
                    $terms = app(StripeBillingService::class)->tenantSubscriptionTerms($tenant);
                } catch (\RuntimeException) {
                    // The provider's local status and period remain useful if terms cannot be refreshed.
                }
            }
            $plans[] = [
                'id' => 'mrp', 'slug' => 'foomake-mrp', 'name' => $catalog['foomake-mrp']['name'],
                'platforms' => $catalog['foomake-mrp']['platforms'], 'kind' => 'web', 'owned' => $trial || $active || $exempt,
                'state' => match (true) {
                    $active && ($terms['cancelAtPeriodEnd'] ?? false) => 'Ends after the paid period',
                    $active && $tenant->billing_subscription_status === 'trialing' => 'Trial active',
                    $active => 'Active',
                    $trial => 'Trial active',
                    $exempt => 'Access granted',
                    default => $tenant->billing_subscription_status
                        ? ucfirst(str_replace('_', ' ', $tenant->billing_subscription_status)) : 'Awaiting provider confirmation',
                },
                'interval' => $terms['interval'] ?? null,
                'periodEnds' => $tenant->billing_subscription_ends_at?->utc()->toDateString(),
                'periodLabel' => $active && $terms && ! $terms['cancelAtPeriodEnd'] ? 'Next renewal' : 'Current period ends',
                'trialEnds' => $trial ? $tenant->trial_ends_at?->utc()->toDateString() : $this->portalDate($terms['trialEnd'] ?? null),
                'action' => $billingUrl ? ['label' => 'Manage MRP billing', 'url' => $billingUrl] : null,
                'open' => $mrp->allowsMrpFor($user) ? ['label' => 'Open MRP', 'url' => route('dashboard', absolute: false)] : null,
            ];
        }

        return $plans;
    }

    /** Format a recorded Unix timestamp for customer-facing UTC date labels. */
    private function portalDate(mixed $timestamp): ?string
    {
        return (int) $timestamp > 0 ? Carbon::createFromTimestampUTC((int) $timestamp)->toDateString() : null;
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
                default => null,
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
