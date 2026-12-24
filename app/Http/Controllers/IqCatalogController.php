<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CommercialCatalogProduct;
use App\Support\Billing\CommercialStripeBilling;
use App\Support\Billing\ReferralsProLaunchCatalog;
use App\Support\Inertia\AuthShellPayloadBuilder;
use App\Support\Inertia\WordPressDirectoryAnalytics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use DomainException;

final class IqCatalogController extends Controller
{
    /** List publicly advertised products for IQ discovery. */
    public function list(Request $request): JsonResponse
    {
        $input = Validator::make($request->query(), [
            'currency' => ['sometimes', Rule::in(['USD', 'CAD'])],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'cursor' => ['sometimes', 'string', 'max:2048'],
        ]);

        if ($input->fails()) {
            return $this->problem('invalid_request', 'Check the catalog filters.', 422, $input->errors()->toArray());
        }

        $encodedCursor = $request->query('cursor');
        $cursor = null;
        if (is_string($encodedCursor)) {
            $decoded = base64_decode(strtr($encodedCursor, '-_', '+/'), true);
            $parameters = is_string($decoded) ? json_decode($decoded, true, 8) : null;
            if (! is_array($parameters) || ! is_int($parameters['id'] ?? null) || $parameters['id'] < 1
                || ! is_bool($parameters['_pointsToNextItems'] ?? null)) {
                return $this->problem('invalid_request', 'Check the catalog cursor.', 422);
            }

            $cursor = new Cursor(['id' => $parameters['id']], $parameters['_pointsToNextItems']);
        }

        $page = CommercialCatalogProduct::query()->advertised()->orderBy('id')
            ->cursorPaginate((int) $request->query('limit', 25), ['*'], 'cursor', $cursor);
        $data = ['items' => $page->getCollection()->map->catalogEntry()->all()];
        if ($page->nextCursor()) {
            $data['next_cursor'] = $page->nextCursor()->encode();
        }

        return response()->json($data);
    }

    /** Show one publicly advertised product identified by its stable slug. */
    public function show(Request $request, string $productId, CommercialStripeBilling $billing): JsonResponse
    {
        $input = Validator::make($request->query(), ['currency' => ['sometimes', Rule::in(['USD', 'CAD'])]]);
        if ($input->fails()) {
            return $this->problem('invalid_request', 'Check the catalog currency.', 422, $input->errors()->toArray());
        }

        $product = CommercialCatalogProduct::query()->advertised()->where('slug', $productId)->first();

        if (! $product) {
            return $this->problem('not_found', 'Product not found.', 404);
        }
        $entry = $product->catalogEntry();
        if ($productId === 'foomake-referrals' && $product->visibility === 'published'
            && (CommercialStripeBilling::liveSalesEnabled()
                || (app()->environment(['local', 'testing']) && filled(config('services.stripe.commercial_test_prices'))))) {
            try {
                $currency = strtolower($request->query('currency', 'USD'));
                $schedule = CommercialStripeBilling::liveMode() ? app(ReferralsProLaunchCatalog::class)->enrollmentSchedule() : null;
                $entry['prices'] = [...$billing->priceTiers($currency, 'month', $schedule), ...$billing->priceTiers($currency, 'year', $schedule)];
            } catch (\DomainException | \RuntimeException | ConnectionException) {
                return $this->problem('price_unavailable', 'Pricing is currently unavailable.', 503);
            }
            return response()->json($entry, headers: ['Cache-Control' => 'no-store']);
        }

        return response()->json($entry);
    }

    /** Show catalog management for the publisher only. */
    public function publisher(
        Request $request,
        AuthShellPayloadBuilder $shell,
        WordPressDirectoryAnalytics $analytics,
        ReferralsProLaunchCatalog $launchCatalog
    ): Response {
        Gate::authorize('commercial-publisher-manage');
        $selected = $request->query('product');

        return Inertia::render('Iq/Catalog', [
            'shell' => $shell->build($request),
            'directoryListings' => $analytics->portfolio(),
            'synchronization' => $analytics->synchronizationStatus(),
            'syncUrl' => route('admin.iq-commercial.catalog.sync', absolute: false),
            'selectedProductSlug' => is_string($selected) ? $selected : '',
            'launchPricing' => $launchCatalog->overview(),
            'foundingEnrollmentUrl' => route('admin.iq-commercial.catalog.founding-enrollment', absolute: false),
            'sandboxPriceMode' => app()->environment(['local', 'testing']),
            'referralsProSource' => json_decode(file_get_contents(database_path('data/referrals-pro-catalog-source.json')), true, flags: JSON_THROW_ON_ERROR),
            'referralsProReleases' => DB::table('iq_publisher_releases')->whereIn('product_id', ['foomake-referrals', 'foomake-referrals-pro'])
                ->orderByDesc('uploaded_at')->limit(10)->get(['version', 'status', 'released_at']),
            'products' => CommercialCatalogProduct::query()->with('latestPriceDraft')->orderBy('name')->get()->map(
                static fn (CommercialCatalogProduct $product): array => [
                    ...$product->catalogEntry(),
                    'platforms' => $product->platforms ?? config('iq_catalog.products.' . $product->slug . '.platforms', []),
                    'revision' => $product->revision,
                    'priceDraftUrl' => route('admin.iq-commercial.catalog.price-draft', $product->slug, absolute: false),
                    'priceDraft' => $product->latestPriceDraft?->only(['annual_suggested_discount_bps', 'tiers', 'warnings']),
                    'editUrl' => route('admin.iq-commercial.catalog.update', $product->slug, absolute: false),
                ]
            ),
            'storeUrl' => route('admin.iq-commercial.catalog.store', absolute: false),
            'platformChoices' => config('iq_catalog.platforms'),
        ]);
    }

    /** Change enrollment for new founders without modifying existing subscriptions. */
    public function setFoundingEnrollment(Request $request, ReferralsProLaunchCatalog $catalog): RedirectResponse
    {
        Gate::authorize('commercial-publisher-manage');
        $input = $request->validate(['open' => ['required', 'boolean'], 'password' => ['required', 'current_password:web']]);
        $catalog->setFoundingEnrollment((bool) $input['open'], (int) $request->user()->getAuthIdentifier());

        return to_route('admin.iq-commercial.catalog', ['product' => 'foomake-referrals-pro']);
    }

    /** Gate seller verification and inactive preparation behind the designated automation credential. */
    public function launchStripeCatalog(Request $request, ReferralsProLaunchCatalog $catalog): JsonResponse
    {
        $digest = (string) config('services.iq.referrals_catalog_digest');
        $token = $request->bearerToken();
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $digest) && is_string($token)
            && preg_match('/^[A-Za-z0-9_-]{64}$/D', $token) && hash_equals($digest, hash('sha256', $token)), 403);
        $mode = $request->header('X-Foomake-Catalog-Mode');
        abort_unless(in_array($mode, ['inspect', 'prepare', 'readiness', 'persistence', 'persistence-mark',
            'prepare-billing', 'protect-default-portal', 'recovery-preview', 'recover-mappings', 'prepare-commercial-webhook'], true), 422);
        try {
            return response()->json(match ($mode) {
                'readiness' => $catalog->inspectReadiness(),
                'persistence' => $catalog->inspectPersistence(),
                'persistence-mark' => $catalog->inspectPersistence(mark: true),
                'recovery-preview', 'recover-mappings' => $catalog->recoverMappings(apply: $mode === 'recover-mappings'),
                'prepare-billing' => $catalog->prepareBilling(),
                'prepare-commercial-webhook' => $catalog->prepareCommercialWebhook(),
                'protect-default-portal' => $catalog->protectDefaultPortal(),
                default => $catalog->prepare($mode === 'prepare'),
            });
        } catch (ConnectionException) {
            return response()->json(['message' => 'Stripe is unreachable from the production app.'], 503);
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    /** Let a verified publisher run the same import as the scheduled collector. */
    public function sync(Request $request, WordPressDirectoryAnalytics $analytics): RedirectResponse
    {
        Gate::authorize('commercial-publisher-manage');
        $target = $request->validate([
            'return_to' => ['sometimes', Rule::in(['analytics'])],
            'plugin' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z0-9][a-z0-9-]{0,99}$/D'],
        ]);
        $failures = $analytics->collect('manual');

        $analyticsView = ($target['return_to'] ?? null) === 'analytics';

        return redirect()->route($analyticsView ? 'admin.iq-commercial.analytics' : 'admin.iq-commercial.catalog',
            $analyticsView ? array_filter(['plugin' => $target['plugin'] ?? null]) : [])->withErrors(
            $failures === [] ? [] : ['directory_sync' => implode('. ', $failures)],
        );
    }

    /** Accept only the isolated GitHub runner credential for a directory-only refresh. */
    public function scheduledSync(Request $request, WordPressDirectoryAnalytics $analytics): JsonResponse
    {
        $digest = (string) config('services.iq.directory_sync_digest');
        $token = $request->bearerToken();
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $digest) && is_string($token)
            && preg_match('/^[A-Za-z0-9_-]{64}$/D', $token) && hash_equals($digest, hash('sha256', $token)), 403);
        $trigger = $request->header('X-Foomake-Sync-Trigger');
        abort_unless(in_array($trigger, ['schedule', 'workflow_dispatch'], true), 422);
        $operation = $request->header('X-Foomake-Directory-Operation', 'collect');
        if ($operation !== 'collect') {
            abort_unless($trigger === 'workflow_dispatch' && in_array($operation, ['recovery-preview', 'recover-history'], true), 422);

            return response()->json($analytics->recoverReferralsHistory(apply: $operation === 'recover-history'));
        }

        $source = $trigger === 'schedule' ? 'github-scheduled' : 'github-manual';
        $failures = $analytics->collect($source);
        $observations = array_map(static function (array $plugin) use ($analytics): array {
            $detail = $analytics->detail($plugin['slug']);
            $terms = $detail['search']['data'] ?? [];

            return [
                ...$plugin, 'reportedDays' => count($detail['daily']),
                'observedKeywords' => count($terms),
                'deepestSearchSample' => max([0, ...array_column($terms, 'limit')]),
            ];
        }, $analytics->portfolio());
        return response()->json([
            'source' => $source,
            'failures' => $failures,
            'status' => $analytics->synchronizationStatus(),
            'observations' => $observations,
        ], $failures === [] ? 200 : 503);
    }

    /** Create product metadata after publisher authorization and password confirmation. */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('commercial-publisher-manage');
        CommercialCatalogProduct::query()->create($this->validateProduct($request));

        return redirect()->route('admin.iq-commercial.catalog');
    }

    /** Serialize changes to a product and preserve its public identity. */
    public function update(Request $request, string $productId): RedirectResponse
    {
        Gate::authorize('commercial-publisher-manage');
        $input = $this->validateProduct($request, $productId);

        DB::transaction(function () use ($productId, $input): void {
            $product = CommercialCatalogProduct::query()->where('slug', $productId)->lockForUpdate()->firstOrFail();
            abort_unless($product->revision === (int) $input['expected_revision'], 409, 'Refresh this product before making changes.');

            $product->fill($input);
            $product->revision++;
            $product->save();
        }, 3);

        return redirect()->route('admin.iq-commercial.catalog');
    }

    /**
     * Validate the complete catalog metadata and limit directory links to its official origin.
     *
     * @return array<string, mixed>
     */
    private function validateProduct(Request $request, ?string $productId = null): array
    {
        $slug = ['required', 'string', 'max:128', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'];
        $validator = Validator::make($request->all(), [
            'password' => ['required', 'current_password:web'],
            'slug' => [...$slug, $productId === null
                ? Rule::unique('commercial_catalog_products', 'slug')
                : Rule::in([$productId])],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:4000'],
            'visibility' => ['required', Rule::in(CommercialCatalogProduct::VISIBILITIES)],
            'images' => ['present', 'array', 'list', 'max:10'],
            'images.*' => ['required', 'url:https', 'max:2048'],
            'features' => ['present', 'array', 'list', 'max:30'],
            'features.*' => ['required', 'string', 'max:500'],
            'platforms' => ['sometimes', 'array', 'list', 'max:10'],
            'platforms.*' => ['required', 'string', 'distinct:strict', Rule::in(array_keys(config('iq_catalog.platforms')))],
            'editions' => ['required', 'array', 'list', 'max:10'],
            'editions.*' => ['required', 'array:slug,distribution,commercial,dependency_slugs,compatibility,directory_url'],
            'editions.*.slug' => [...$slug, 'distinct:strict'],
            'editions.*.distribution' => ['required', Rule::in(['directory', 'private'])],
            'editions.*.commercial' => ['required', 'boolean'],
            'editions.*.dependency_slugs' => ['present', 'array', 'list', 'max:30'],
            'editions.*.dependency_slugs.*' => $slug,
            'editions.*.compatibility' => ['required', 'array:php,wp,wc,free'],
            'editions.*.compatibility.php' => ['required', 'string', 'max:32'],
            'editions.*.compatibility.wp' => ['required', 'string', 'max:32'],
            'editions.*.compatibility.wc' => ['sometimes', 'required', 'string', 'max:32'],
            'editions.*.compatibility.free' => ['sometimes', 'string', 'max:32'],
            'editions.*.directory_url' => ['sometimes', 'url:https', 'max:2048'],
            'expected_revision' => [$productId === null ? 'prohibited' : 'required', 'integer', 'min:0'],
        ]);

        $validator->after(function ($validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            foreach ($validator->getData()['editions'] as $index => $edition) {
                if ($edition['distribution'] === 'directory' && (bool) $edition['commercial']) {
                    $validator->errors()->add("editions.$index.commercial", 'Directory editions must be free.');
                }

                if (isset($edition['directory_url']) && ($edition['distribution'] !== 'directory'
                    || $edition['directory_url'] !== "https://wordpress.org/plugins/{$edition['slug']}/")) {
                    $validator->errors()->add("editions.$index.directory_url", 'Use the official WordPress.org page for the edition.');
                }
            }
        });

        $validated = $validator->validate();
        unset($validated['password']);

        foreach ($validated['editions'] as &$edition) {
            $edition['commercial'] = (bool) $edition['commercial'];
        }

        return $validated;
    }

    /** @param array<string, mixed> $errors */
    private function problem(string $code, string $message, int $status, array $errors = []): JsonResponse
    {
        return response()->json(array_filter([
            'code' => $code,
            'message' => $message,
            'request_id' => (string) Str::uuid(),
            'errors' => $errors,
        ]), $status);
    }
}
