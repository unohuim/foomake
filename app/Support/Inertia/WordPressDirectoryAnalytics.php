<?php

declare(strict_types=1);

namespace App\Support\Inertia;

use App\Models\CommercialCatalogProduct;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Record public directory observations for the Foomake publisher and read them for the admin workspace.
 */
final class WordPressDirectoryAnalytics
{
    private const INFO = 'https://api.wordpress.org/plugins/info/1.2/';
    private const STATS = 'https://api.wordpress.org/stats/plugin/1.0/';
    private const TABLE = 'iq_wordpress_directory_observations';
    private const SEARCH_PAGE_SIZE = 100;
    private const SEARCH_PAGES = 2;
    private bool $rateLimited = false;

    /** Import the reviewed historical observations without updating any existing day. */
    public function recoverReferralsHistory(bool $apply): array
    {
        $history = json_decode(file_get_contents(database_path('data/referrals-directory-recovery-dec22.json')), true, flags: JSON_THROW_ON_ERROR);
        if (($history['slug'] ?? null) !== 'foomake-referrals') {
            throw new \DomainException('The recovery archive names an unexpected directory listing.');
        }
        $rows = [];
        $daily = $history['downloads'];
        $downloadObservedAt = Carbon::parse($daily['observed_at'])->utc();
        foreach ($daily['counts'] as $day => $count) {
            $rows[] = [
                'kind' => 'downloads', 'observed_on' => $day, 'collected_at' => $downloadObservedAt,
                'payload' => ['count' => $count],
            ];
        }
        foreach ($history['search'] as $snapshot) {
            $observedAt = Carbon::parse($snapshot['observed_at'])->utc();
            $rows[] = [
                'kind' => 'search', 'observed_on' => $observedAt->toDateString(), 'collected_at' => $observedAt,
                'payload' => $snapshot['rankings'],
            ];
        }

        return DB::transaction(function () use ($history, $rows, $apply): array {
            $result = ['applied' => $apply, 'inserted' => 0, 'existing' => 0, 'missing' => 0];
            foreach ($rows as $row) {
                $key = ['plugin_slug' => $history['slug'], 'kind' => $row['kind'], 'observed_on' => $row['observed_on']];
                if ($apply) {
                    $inserted = DB::table(self::TABLE)->insertOrIgnore($key + [
                        'payload' => json_encode($row['payload'], JSON_THROW_ON_ERROR), 'collected_at' => $row['collected_at'],
                    ]);
                    $result[$inserted === 1 ? 'inserted' : 'existing']++;
                } else {
                    $result[DB::table(self::TABLE)->where($key)->exists() ? 'existing' : 'missing']++;
                }
            }

            return $result;
        }, 3);
    }

    /** Return slugs with a failed feed so the scheduled collection can alert operators. */
    public function collect(string $source = 'cli'): array
    {
        $lock = Cache::lock('iq-wordpress-directory-sync', 600);
        if (! $lock->get()) {
            return ['A directory synchronization is already running'];
        }

        try {
            return $this->synchronize($source);
        } finally {
            $lock->release();
        }
    }

    /** Reconcile public listing metadata and independently store each available statistics feed. */
    private function synchronize(string $source): array
    {
        $this->rateLimited = false;
        $now = now('UTC');
        $plugins = $this->discover();
        if ($plugins === null) {
            return $this->finish($source, $now, 0, ['WordPress.org publisher discovery']);
        }

        $failures = [];
        $verified = 0;

        foreach ($plugins as $slug => $name) {
            $metadata = $this->get(self::INFO, [
                'action' => 'plugin_information',
                'request' => ['slug' => $slug, 'fields' => [
                    'active_installs' => 1, 'downloaded' => 1, 'ratings' => 1,
                    'versions' => 1, 'sections' => 0, 'short_description' => 1,
                    'banners' => 1, 'icons' => 1, 'requires_plugins' => 1,
                ]],
            ]);

            $owned = ($metadata['slug'] ?? null) === $slug
                && ($metadata['author_profile'] ?? null) === 'https://profiles.wordpress.org/foomake/';
            if (! $owned) {
                $failures[] = "$slug (publisher listing)";
                continue;
            }

            $this->reconcileCatalog($slug, $name, $metadata);
            $verified++;
            $sources = [
                'listing' => $this->listing($metadata, $name),
                'totals' => $this->get(self::STATS . 'downloads.php', ['slug' => $slug, 'historical_summary' => 1]),
                'distribution' => $this->get(self::STATS, ['slug' => $slug]),
                'search' => $this->search($slug, $name),
                'daily' => $this->get(self::STATS . 'downloads.php', ['slug' => $slug, 'limit' => 365]),
            ];

            foreach ($sources as $kind => $data) {
                if ($data === null || isset($data['error'])) {
                    $failures[] = "$slug ($kind)";
                    continue;
                }

                if ($kind === 'daily') {
                    foreach ($data as $date => $value) {
                        $count = $this->count($value);
                        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) && $date <= $now->toDateString()
                            && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
                            && $count !== null) {
                            $this->record($slug, 'downloads', $date, ['count' => $count], $now);
                        }
                    }
                    continue;
                }

                if ($kind === 'distribution') {
                    $data = array_filter($data, static fn ($value, $version): bool =>
                        is_string($version) && preg_match('/^(?:\d+\.\d+(?:\.\d+)?|other)$/D', $version)
                        && is_numeric($value) && (float) $value >= 0 && (float) $value <= 100, ARRAY_FILTER_USE_BOTH);
                    $data = array_map('floatval', $data);
                }

                if ($kind === 'totals') {
                    $data = array_map($this->count(...), array_intersect_key($data, array_flip([
                        'today', 'yesterday', 'last_week', 'all_time',
                    ])));
                    if ($data === []) {
                        $failures[] = "$slug ($kind)";
                        continue;
                    }
                }

                $this->record($slug, $kind, $now->toDateString(), $data, $now);
            }
        }

        return $this->finish($source, $now, $verified, $failures);
    }

    /** Report the last recorded import and the last scheduler-origin refresh independently. */
    public function synchronizationStatus(): array
    {
        $runs = DB::table(self::TABLE)->where('plugin_slug', '_publisher');
        $status = static fn ($row): ?array => $row ? [
            'at' => Carbon::parse($row->collected_at, 'UTC')->toIso8601String(),
            ...json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR),
        ] : null;

        $now = now('UTC');
        $next = $now->copy()->setTime(3, 20);
        if ($next <= $now) {
            $next->addDay();
        }

        return [
            'latest' => $status((clone $runs)->orderByDesc('collected_at')->first()),
            'successful' => $status((clone $runs)->whereJsonLength('payload->failures', 0)->orderByDesc('collected_at')->first()),
            'scheduled' => $status($runs->whereIn('kind', ['sync-scheduled', 'sync-github-scheduled'])->orderByDesc('collected_at')->first()),
            'nextScheduledAt' => $next->toIso8601String(),
        ];
    }

    /** Keep provenance separate from plugin observations. */
    private function finish(string $source, Carbon $now, int $plugins, array $failures): array
    {
        $result = compact('source', 'plugins', 'failures');
        $this->record('_publisher', 'sync-' . $source, $now->toDateString(), $result, $now);
        if ($failures === []) {
            $this->record('_publisher', 'sync-ok-' . $source, $now->toDateString(), $result, $now);
        }

        return $failures;
    }

    /** Import public editions without overwriting curated fields, release visibility or pricing. */
    private function reconcileCatalog(string $slug, string $name, array $metadata): void
    {
        $artwork = array_filter([
            $metadata['banners']['high'] ?? $metadata['banners']['low'] ?? null,
            $metadata['icons']['2x'] ?? $metadata['icons']['1x'] ?? null,
        ], static fn ($url): bool => is_string($url) && str_starts_with($url, "https://ps.w.org/$slug/assets/"));
        $dependencies = array_values(array_filter(
            (array) ($metadata['requires_plugins'] ?? []),
            static fn ($dependency): bool => is_string($dependency) && preg_match('/^[a-z0-9][a-z0-9-]{0,99}$/D', $dependency),
        ));
        $edition = [
            'slug' => $slug,
            'distribution' => 'directory',
            'commercial' => false,
            'dependency_slugs' => $dependencies,
            'compatibility' => array_filter([
                'php' => $this->plain($metadata['requires_php'] ?? null),
                'wp' => $this->plain($metadata['requires'] ?? null),
            ]),
            'directory_url' => "https://wordpress.org/plugins/$slug/",
        ];
        $product = CommercialCatalogProduct::query()->where('slug', $slug)->first()
            ?? CommercialCatalogProduct::query()->select(['id', 'editions'])->cursor()
                ->first(static fn (CommercialCatalogProduct $product): bool => in_array($slug, array_column($product->editions, 'slug'), true))
            ?? CommercialCatalogProduct::query()->firstOrCreate(['slug' => $slug], [
            'name' => $name,
            'description' => $this->plain($metadata['short_description'] ?? null, 4000) ?: $name,
            'visibility' => 'published',
            'images' => array_values($artwork),
            'features' => [],
            'editions' => [$edition],
        ]);
        if ($product->wasRecentlyCreated) {
            return;
        }

        DB::transaction(static function () use ($product, $edition, $artwork): void {
            $current = CommercialCatalogProduct::query()->lockForUpdate()->findOrFail($product->id);
            $editions = $current->editions;
            $index = array_search($edition['slug'], array_column($editions, 'slug'), true);
            if ($index === false) {
                $editions[] = $edition;
            } elseif (($editions[$index]['distribution'] ?? null) === 'directory') {
                $editions[$index]['directory_url'] ??= $edition['directory_url'];
            }
            $current->editions = $editions;
            if ($current->images === [] && $artwork !== []) {
                $current->images = array_values($artwork);
            }
            if ($current->isDirty()) {
                $current->revision++;
                $current->save();
            }
        }, 3);
    }

    /** Return a portfolio with the latest successful observation for each available feed. */
    public function portfolio(): array
    {
        $latest = DB::table(self::TABLE)
            ->select('plugin_slug', 'kind')
            ->selectRaw('MAX(observed_on) AS observed_on')
            ->whereIn('kind', ['listing', 'totals'])
            ->groupBy('plugin_slug', 'kind');

        $rows = DB::table(self::TABLE . ' as observations')
            ->joinSub($latest, 'latest', function ($join): void {
                $join->on('latest.plugin_slug', '=', 'observations.plugin_slug')
                    ->on('latest.kind', '=', 'observations.kind')
                    ->on('latest.observed_on', '=', 'observations.observed_on');
            })->select('observations.*')->orderBy('observations.plugin_slug')->get()->groupBy('plugin_slug');

        return $rows->filter(fn ($feeds): bool => $feeds->contains('kind', 'listing'))->map(function ($feeds, $slug): array {
            $listing = $feeds->firstWhere('kind', 'listing');
            $totals = $feeds->firstWhere('kind', 'totals');
            $listingData = json_decode($listing->payload, true, flags: JSON_THROW_ON_ERROR);
            $totalData = $totals ? json_decode($totals->payload, true, flags: JSON_THROW_ON_ERROR) : [];

            return [
                'slug' => $slug,
                'name' => $listingData['name'],
                'activeInstalls' => $listingData['activeInstalls'],
                'downloads' => $totalData['all_time'] ?? null,
                'downloadsAsOf' => $totals?->observed_on,
                'version' => $listingData['version'],
                'listedAsOf' => $listing->observed_on,
            ];
        })->values()->all();
    }

    /** Read trends and historical snapshots for a directory listing already known to the portfolio. */
    public function detail(string $slug): array
    {
        $today = now('UTC')->startOfDay();
        $rows = DB::table(self::TABLE)->where('plugin_slug', $slug)
            ->where(function ($query) use ($today): void {
                $query->whereIn('kind', ['totals', 'distribution', 'search', 'listing'])
                    ->orWhere(fn ($daily) => $daily->where('kind', 'downloads')
                        ->where('observed_on', '>=', $today->copy()->subDays(90)->toDateString()));
            })->orderByDesc('observed_on')->get()->groupBy('kind');

        $latest = [];
        foreach (['listing', 'totals', 'distribution', 'search'] as $kind) {
            $row = $rows->get($kind)?->first();
            if ($row) {
                $latest[$kind] = [
                    'date' => $row->observed_on,
                    'data' => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR),
                ];
            }
        }

        $daily = $rows->get('downloads', collect())->mapWithKeys(fn ($row): array => [
            $row->observed_on => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)['count'],
        ])->sortKeys();
        $releaseHistory = [];
        foreach ($rows->get('listing', collect())->reverse() as $row) {
            $listing = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            foreach (array_reverse($listing['versions']) as $version) {
                $releaseHistory[$version] ??= ['version' => $version, 'firstSeen' => $row->observed_on];
            }
        }
        $keywordHistory = [];
        $cutoff = $today->copy()->subDays(90)->toDateString();
        foreach ($rows->get('search', collect())->reverse() as $row) {
            if ($row->observed_on < $cutoff) {
                continue;
            }
            foreach (json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR) as $observation) {
                $keywordHistory[mb_strtolower($observation['term'])][] = [
                    'date' => $row->observed_on, 'position' => $observation['position'], 'limit' => $observation['limit'],
                ];
            }
        }

        return [
            ...$latest,
            'daily' => $daily->map(fn (int $count, string $date): array => compact('date', 'count'))->values()->all(),
            'recent' => $this->completeWeek($daily->all(), $today->copy()->subDays(7)),
            'previous' => $this->completeWeek($daily->all(), $today->copy()->subDays(14)),
            'releases' => array_reverse(array_values($releaseHistory)),
            'keywordTerms' => $this->keywordTerms($slug, $latest['listing']['data']['name'] ?? $slug),
            'keywordHistory' => count($keywordHistory) ? $keywordHistory : (object) [],
        ];
    }

    /** Save the owner's explicit selection without deleting observations for removed terms. */
    public function replaceKeywords(string $slug, array $terms, int $actor): void
    {
        DB::table('iq_wordpress_keyword_sets')->upsert([[
            'plugin_slug' => $slug, 'terms' => json_encode($terms, JSON_THROW_ON_ERROR),
            'updated_by' => $actor, 'updated_at' => now('UTC'),
        ]], ['plugin_slug'], ['terms', 'updated_by', 'updated_at']);
    }

    /** Use previously researched phrases or the plugin name for a newly discovered listing. */
    private function keywordTerms(string $slug, string $name): array
    {
        $saved = DB::table('iq_wordpress_keyword_sets')->where('plugin_slug', $slug)->value('terms');
        if ($saved !== null) {
            return json_decode($saved, true, flags: JSON_THROW_ON_ERROR);
        }

        $defaults = json_decode(file_get_contents(database_path('data/foomake-directory-keywords.json')), true, flags: JSON_THROW_ON_ERROR);

        return $defaults[$slug] ?? [$name];
    }

    /** Query the publisher account rather than inferring directory listings from the local catalog. */
    private function discover(): ?array
    {
        $plugins = [];

        for ($page = 1, $pages = 1; $page <= $pages; $page++) {
            $data = $this->get(self::INFO, ['action' => 'query_plugins', 'request' => [
                'author' => 'foomake', 'page' => $page, 'per_page' => 50, 'locale' => 'en_US',
            ]]);
            $pages = $this->count($data['info']['pages'] ?? null);
            if (! is_array($data['plugins'] ?? null) || $pages === null || $pages > 100) {
                return null;
            }

            foreach ($data['plugins'] as $plugin) {
                $slug = $plugin['slug'] ?? null;
                if (is_string($slug) && preg_match('/^[a-z0-9][a-z0-9-]{0,99}$/D', $slug)) {
                    $plugins[$slug] = $this->plain($plugin['name'] ?? null) ?: $slug;
                }
            }
        }

        return $plugins;
    }

    /** Use stable numeric and plain-text fields from the public plugin API. */
    private function listing(array $source, string $name): array
    {
        $versions = array_filter(array_keys(is_array($source['versions'] ?? null) ? $source['versions'] : []),
            static fn ($version): bool => is_string($version) && preg_match('/^\d[\w.+-]{0,39}$/D', $version));
        usort($versions, static fn ($a, $b): int => version_compare($b, $a));

        return [
            'name' => $name,
            'version' => $this->plain($source['version'] ?? null),
            'updated' => $this->plain($source['last_updated'] ?? null),
            'activeInstalls' => $this->count($source['active_installs'] ?? null),
            'downloadsFromInfo' => $this->count($source['downloaded'] ?? null),
            'ratingPercent' => $this->count($source['rating'] ?? null),
            'ratingCount' => $this->count($source['num_ratings'] ?? null),
            'ratings' => array_map(fn (int $stars): array => [
                'stars' => $stars, 'count' => $this->count($source['ratings'][$stars] ?? null),
            ], range(5, 1)),
            'supportThreads' => $this->count($source['support_threads'] ?? null),
            'supportResolved' => $this->count($source['support_threads_resolved'] ?? null),
            'versions' => $versions,
        ];
    }

    /** Observe documented installer-search ordering in one fixed locale. */
    private function search(string $slug, string $name): ?array
    {
        $observations = [];

        foreach ($this->keywordTerms($slug, $name) as $term) {
            $position = null;
            $examined = 0;
            for ($page = 1; $page <= self::SEARCH_PAGES; $page++) {
                if (! app()->environment('testing') && ! $this->rateLimited) {
                    usleep(150000);
                }
                $data = $this->get(self::INFO, ['action' => 'query_plugins', 'request' => [
                    'search' => $term, 'per_page' => self::SEARCH_PAGE_SIZE, 'page' => $page, 'locale' => 'en_US',
                    'fields' => ['description' => 0, 'sections' => 0, 'icons' => 0, 'banners' => 0],
                ]]);
                $matches = $data['plugins'] ?? null;
                if (! is_array($matches) || ! array_is_list($matches)) {
                    return null;
                }
                $slugs = array_map(static fn ($item): ?string => is_string($item['slug'] ?? null) ? $item['slug'] : null, $matches);
                $index = array_search($slug, $slugs, true);
                if ($position === null && $index !== false) {
                    $position = $examined + $index + 1;
                }
                $examined += count($matches);
                if ($page >= ($this->count($data['info']['pages'] ?? null) ?? 1) || $matches === []) {
                    break;
                }
            }

            $observations[] = [
                'term' => $term,
                'position' => $position,
                'limit' => $examined,
                'locale' => 'en_US',
            ];
        }

        return $observations;
    }

    /** Repeated runs record the same source day without duplicating it. */
    private function record(string $slug, string $kind, string $date, array $payload, Carbon $now): void
    {
        DB::table(self::TABLE)->upsert([[
            'plugin_slug' => $slug,
            'kind' => $kind,
            'observed_on' => $date,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'collected_at' => $now,
        ]], ['plugin_slug', 'kind', 'observed_on'], ['payload', 'collected_at']);
    }

    /** A missing day cannot be counted as zero in growth comparisons. */
    private function completeWeek(array $days, Carbon $start): ?int
    {
        $total = 0;

        for ($offset = 0; $offset < 7; $offset++) {
            $date = $start->copy()->addDays($offset)->toDateString();
            if (! array_key_exists($date, $days)) {
                return null;
            }
            $total += $days[$date];
        }

        return $total;
    }

    /** Treat timeouts, malformed responses and provider errors as unavailable data. */
    private function get(string $url, array $query): ?array
    {
        if ($this->rateLimited) {
            return null;
        }

        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6)->get($url, $query);
            $this->rateLimited = $response->status() === 429;
            $data = $response->successful() ? $response->json() : null;

            return is_array($data) ? $data : null;
        } catch (ConnectionException) {
            return null;
        }
    }

    private function count(mixed $value): ?int
    {
        $value = (is_int($value) || is_string($value))
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;

        return $value === false ? null : $value;
    }

    private function plain(mixed $value, int $limit = 160): ?string
    {
        return is_string($value) ? mb_substr(trim(html_entity_decode(strip_tags($value), ENT_QUOTES, 'UTF-8')), 0, $limit) : null;
    }
}
