<?php

declare(strict_types=1);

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

it('limits the portfolio and plugin detail to verified super admins', function (): void {
    $path = '/admin/iq-commercial/analytics';
    $this->get($path)->assertRedirect('/?auth=login');
    $this->actingAs(User::factory()->create())->get($path)->assertForbidden();

    $owner = User::factory()->unverified()->create();
    $owner->roles()->attach(Role::query()->create(['name' => 'super-admin']));
    $this->actingAs($owner)->get($path)->assertRedirect(route('verification.notice'));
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

    $this->travelTo(now('UTC')->setTime(3, 20));
    expect($job->filtersPass(app()))->toBeTrue();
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
    $this->assertDatabaseCount('iq_wordpress_directory_observations', 6);

    $owner = User::factory()->create();
    $owner->roles()->attach(Role::query()->create(['name' => 'super-admin']));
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

    $this->travel(1)->day();
    $rejectTotals = true;
    $this->artisan('iq:collect-wordpress-stats')->assertExitCode(1);
    expect(app(WordPressDirectoryAnalytics::class)->portfolio()[0]['downloadsAsOf'])->toBe('2026-12-18');
    expect(DB::table('iq_wordpress_directory_observations')->where('kind', 'downloads')->count())->toBe(2);

    $rejectFeed = true;
    $this->artisan('iq:collect-wordpress-stats')->assertExitCode(1);
    expect(app(WordPressDirectoryAnalytics::class)->portfolio()[0]['downloads'])->toBe(141);
});
