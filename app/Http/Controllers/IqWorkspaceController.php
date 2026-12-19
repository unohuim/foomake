<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CommercialCatalogProduct;
use App\Support\Inertia\AuthShellPayloadBuilder;
use App\Support\Inertia\WordPressDirectoryAnalytics;
use Illuminate\Http\Request;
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
    public function publisher(Request $request, AuthShellPayloadBuilder $shell): Response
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
            'catalogProducts' => CommercialCatalogProduct::query()->orderBy('name')->limit(5)
                ->get(['slug', 'name', 'visibility']),
        ]);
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
