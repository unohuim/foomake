<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CommercialCatalogProduct;
use App\Support\Inertia\AuthShellPayloadBuilder;
use App\Support\Inertia\WordPressDirectoryAnalytics;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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
        abort_unless($request->user()->tenant_id, 403);

        return Inertia::render('Iq/Index', [
            'shell' => $shell->build($request),
            'section' => $section,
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
     * Render the dedicated publisher workspace for the platform owner.
     */
    public function publisher(
        Request $request,
        AuthShellPayloadBuilder $shell,
        WordPressDirectoryAnalytics $analytics
    ): Response
    {
        Gate::authorize('commercial-publisher-manage');

        return Inertia::render('Iq/Commercial', [
            'shell' => $shell->build($request),
            'catalogUrl' => route('admin.iq-commercial.catalog', absolute: false),
            'analyticsUrl' => route('admin.iq-commercial.analytics', absolute: false),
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
            'plugins' => $plugins,
            'selected' => $plugin,
            'metrics' => $plugin ? $analytics->detail($slug) : null,
        ]);
    }
}
