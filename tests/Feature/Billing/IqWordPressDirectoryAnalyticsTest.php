<?php

declare(strict_types=1);

use App\Models\CommercialCatalogProduct;
use App\Models\Role;
use App\Models\User;
use App\Support\Inertia\WordPressDirectoryAnalytics;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->withoutVite();
    $this->travelTo(now('UTC')->setDate(2026, 12, 18)->startOfDay());
    Http::preventStrayRequests();
});

it('limits the automated production refresh to its dedicated runner credential', function (): void {
    $token = str_repeat('z', 64);
    config(['services.iq.directory_sync_digest' => hash('sha256', $token)]);
    $path = '/internal/wordpress-directory-sync';
    $this->postJson($path)->assertForbidden();
    $this->withToken(str_repeat('x', 64))->postJson($path)->assertForbidden();
    Http::assertNothingSent();

    Http::fake(['api.wordpress.org/*' => Http::response([], 503)]);
    $this->withToken($token)->withHeader('X-Foomake-Sync-Trigger', 'schedule')->postJson($path)
        ->assertStatus(503)->assertJsonPath('status.scheduled.source', 'github-scheduled')
        ->assertJsonPath('status.scheduled.failures.0', 'WordPress.org publisher discovery');
});

it('recovers only missing archived dates without recording a scheduled synchronization', function (): void {
    $rows = DB::table('iq_wordpress_directory_observations');
    $retained = ['plugin_slug' => 'foomake-referrals', 'kind' => 'search', 'observed_on' => '2026-12-19'];
    $rows->insert($retained + ['payload' => '[]', 'collected_at' => '2026-12-19 01:41:31']);
    $token = str_repeat('r', 64);
    config(['services.iq.directory_sync_digest' => hash('sha256', $token)]);
    $path = '/internal/wordpress-directory-sync';
    $this->withToken($token)->postJson($path, [], [
        'X-Foomake-Sync-Trigger' => 'schedule', 'X-Foomake-Directory-Operation' => 'recover-history',
    ])->assertUnprocessable();
    $this->postJson($path, [], [
        'X-Foomake-Sync-Trigger' => 'workflow_dispatch', 'X-Foomake-Directory-Operation' => 'recovery-preview',
    ])->assertOk()->assertJsonPath('missing', 10)->assertJsonPath('existing', 1);
    expect($rows->count())->toBe(1);
    $this->postJson($path, [], [
        'X-Foomake-Sync-Trigger' => 'workflow_dispatch', 'X-Foomake-Directory-Operation' => 'recover-history',
    ])->assertOk()->assertJsonPath('inserted', 10)->assertJsonPath('existing', 1);
    $this->travel(1)->minutes();
    $this->postJson($path, [], [
        'X-Foomake-Sync-Trigger' => 'workflow_dispatch', 'X-Foomake-Directory-Operation' => 'recover-history',
    ])->assertOk()->assertJsonPath('inserted', 0)->assertJsonPath('existing', 11);
    expect((clone $rows)->where($retained)->value('payload'))->toBe('[]');
    $rankings = (clone $rows)->where('kind', 'search')->where('observed_on', '2026-12-21')->value('payload');
    expect(collect(json_decode($rankings, true, flags: JSON_THROW_ON_ERROR))
        ->firstWhere('term', 'WooCommerce referral program')['position'])->toBe(95);
    expect(app(WordPressDirectoryAnalytics::class)->synchronizationStatus()['scheduled'])->toBeNull();
    Http::assertNothingSent();
});

it('limits the portfolio and plugin detail to verified super admins', function (): void {
    $path = '/admin/iq-commercial/analytics';
    $this->get($path)->assertRedirect('/?auth=login');
    $this->actingAs(User::factory()->create())->get($path)->assertForbidden();
    $this->post('/admin/iq-commercial/catalog/sync')->assertForbidden();

    $owner = User::factory()->unverified()->create();
    $owner->roles()->attach(Role::query()->create(['name' => 'super-admin']));
    $this->actingAs($owner)->get($path)->assertRedirect(route('verification.notice'));
    $this->post('/admin/iq-commercial/catalog/sync')->assertRedirect(route('verification.notice'));
    $owner->markEmailAsVerified();
    $this->actingAs($owner->refresh())->get($path)->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Iq/Analytics')->where('plugins', [])->where('metrics', null));
    $this->get($path . '?plugin=unknown')->assertNotFound();
    Http::assertNothingSent();
});

it('allows the first scheduled collection before the daily run and rate limits bootstrap retries', function (): void {
    $job = collect(app(Schedule::class)->events())->first(fn ($task) => str_contains($task->command, 'iq:collect-wordpress-stats'));

    expect($job->filtersPass(app()))->toBeTrue()
        ->and($job->filtersPass(app()))->toBeFalse();

    $this->travelTo(now('UTC')->setTime(4, 20));
    expect($job->filtersPass(app()))->toBeTrue();
    DB::table('iq_wordpress_directory_observations')->insert([
        'plugin_slug' => '_publisher', 'kind' => 'sync-github-scheduled', 'observed_on' => now('UTC')->toDateString(),
        'payload' => json_encode(['source' => 'github-scheduled', 'plugins' => 1, 'failures' => []], JSON_THROW_ON_ERROR),
        'collected_at' => now('UTC'),
    ]);
    expect($job->filtersPass(app()))->toBeFalse();
});

it('retains daily and cumulative downloads independently and leaves missing metrics unavailable', function (): void {
    $slug = 'foomake-referrals';
    $rejectTotals = false;
    $rejectFeed = false;

    Http::fake(function (Request $request) use ($slug, &$rejectTotals, &$rejectFeed) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
        if ($rejectFeed && isset($query['request']['author'])) {
            return Http::response([], 503);
        }

        if (isset($query['request']['author'])) {
            return Http::response(['info' => ['pages' => 1], 'plugins' => [['slug' => $slug, 'name' => 'Foomake Referrals']]]);
        }
        if (isset($query['request']['search'])) {
            return Http::response(['plugins' => [['slug' => 'example-plugin'], ['slug' => $slug]]]);
        }
        if (($query['action'] ?? '') === 'plugin_information') {
            return Http::response([
                'slug' => $slug, 'active_installs' => 0, 'downloaded' => 91, 'rating' => 0, 'num_ratings' => 0,
                'author_profile' => 'https://profiles.wordpress.org/foomake/',
                'short_description' => 'A published WooCommerce referral plugin.',
                'requires' => '7.1', 'requires_php' => '7.4', 'requires_plugins' => ['woocommerce'],
                'banners' => ['high' => "https://ps.w.org/$slug/assets/banner.png"],
                'versions' => ['0.23.2' => '', '0.30.4' => '', 'trunk' => ''], 'version' => '0.30.4',
                'support_threads' => 4, 'support_threads_resolved' => 3,
            ]);
        }
        if (isset($query['historical_summary'])) {
            return $rejectTotals ? Http::response([], 503) : Http::response(['all_time' => '141', 'today' => null]);
        }
        if (isset($query['limit'])) {
            return Http::response(['2026-12-17' => '99', '2026-12-18' => '42', '2026-12-30' => '20']);
        }

        return Http::response([]);
    });

    $this->artisan('iq:collect-wordpress-stats')->assertExitCode(0);
    $this->artisan('iq:collect-wordpress-stats')->assertExitCode(0);
    $this->assertDatabaseCount('iq_wordpress_directory_observations', 8);
    $this->assertDatabaseCount('commercial_catalog_products', 1);
    $product = CommercialCatalogProduct::query()->where('slug', $slug)->firstOrFail();
    expect($product->visibility)->toBe('published')
        ->and($product->images)->toBe(["https://ps.w.org/$slug/assets/banner.png"])
        ->and($product->editions[0]['dependency_slugs'])->toBe(['woocommerce']);
    $product->update(['name' => 'Edited publisher name', 'visibility' => 'draft']);

    $owner = User::factory()->create();
    $owner->roles()->attach(Role::query()->create(['name' => 'super-admin']));
    $this->travel(1)->second();
    $this->actingAs($owner)->post('/admin/iq-commercial/catalog/sync')->assertRedirect('/admin/iq-commercial/catalog');
    expect($product->refresh()->name)->toBe('Edited publisher name')
        ->and($product->visibility)->toBe('draft');
    $this->get('/admin/iq-commercial/catalog')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('synchronization.latest.source', 'manual')
        ->where('directoryListings.0.version', '0.30.4'));
    $this->actingAs($owner)->get('/admin/iq-commercial/analytics?plugin=' . $slug)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Iq/Analytics')
            ->where('plugins.0.downloads', 141)
            ->where('metrics.listing.data.downloadsFromInfo', 91)
            ->where('metrics.listing.data.activeInstalls', 0)
            ->where('metrics.distribution.data', [])
            ->where('metrics.daily.0.count', 99)
            ->where('metrics.daily.1.count', 42)
            ->where('metrics.recent', null)
            ->where('metrics.search.data.0.position', 2)
            ->has('metrics.releases', 2));

    $this->put('/admin/iq-commercial/analytics/' . $slug . '/keywords', [
        'keywords' => "WooCommerce referral plugin\nwoocommerce REFERRAL plugin\nFoomake Referrals",
    ])->assertRedirect();
    $this->get('/admin/iq-commercial/analytics?plugin=' . $slug)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('metrics.keywordTerms', [
            'WooCommerce referral plugin', 'Foomake Referrals',
        ]));
    $rejectFeed = true;
    $this->travel(1)->second();
    $collector = app(WordPressDirectoryAnalytics::class);
    expect($collector->collect('manual'))->toBe(['WordPress.org publisher discovery']);
    expect($collector->synchronizationStatus()['successful']['source'])->toBe('manual')
        ->and($collector->synchronizationStatus()['latest']['failures'])->toBe(['WordPress.org publisher discovery']);
    $rejectFeed = false;

    $this->travel(1)->day();
    $rejectTotals = true;
    $this->artisan('iq:collect-wordpress-stats')->assertExitCode(1);
    expect(app(WordPressDirectoryAnalytics::class)->portfolio()[0]['downloadsAsOf'])->toBe('2026-12-18');
    expect(DB::table('iq_wordpress_directory_observations')->where('kind', 'downloads')->count())->toBe(2);

    $rejectFeed = true;
    $this->artisan('iq:collect-wordpress-stats')->assertExitCode(1);
    expect(app(WordPressDirectoryAnalytics::class)->portfolio()[0]['downloads'])->toBe(141);
});

it('records a match beyond the first 100 directory search results', function (): void {
    $slug = 'foomake-referrals';
    Http::fake(function (Request $request) use ($slug) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $args);
        $input = $args['request'] ?? [];
        if (isset($input['search'])) {
            expect((int) $input['per_page'])->toBe(100);
            $matches = array_map(static fn ($i) => ['slug' => 'sample-' . $i], range(1, 100));
            if ((int) $input['page'] === 2) {
                $matches[16]['slug'] = $slug;
            }

            return Http::response(['info' => ['pages' => 3], 'plugins' => $matches]);
        }
        if (isset($input['author'])) {
            return Http::response(['info' => ['pages' => 1], 'plugins' => [['slug' => $slug, 'name' => 'Foomake Referrals']]]);
        }
        if (isset($input['slug'])) {
            return Http::response(['slug' => $slug, 'author_profile' => 'https://profiles.wordpress.org/foomake/']);
        }

        return Http::response(isset($args['historical_summary']) ? ['all_time' => '191'] : []);
    });
    $collector = app(WordPressDirectoryAnalytics::class);
    $collector->replaceKeywords($slug, ['WooCommerce referral plugin'], User::factory()->create()->id);
    expect($collector->collect())->toBe([])
        ->and($collector->detail($slug)['search']['data'][0]['position'])->toBe(117)
        ->and($collector->detail($slug)['search']['data'][0]['limit'])->toBe(200);
});
