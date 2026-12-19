<script setup>
import { computed } from "vue";
import { Head, Link } from "@inertiajs/vue3";
import AuthShell from "../../layouts/AuthShell.vue";

const props = defineProps({
    shell: { type: Object, required: true },
    overviewUrl: { type: String, required: true },
    analyticsUrl: { type: String, required: true },
    plugins: { type: Array, required: true },
    selected: { type: Object, default: null },
    metrics: { type: Object, default: null },
});

const numbers = new Intl.NumberFormat();
const showCount = (value) => value == null ? "Unavailable" : numbers.format(value);
const showInstalls = (value) => {
    if (value == null) return "Unavailable";
    return value === 0 ? "Fewer than 10" : numbers.format(value) + "+";
};
const portfolioDownloads = computed(() => {
    if (!props.plugins.length || props.plugins.some((plugin) => plugin.downloads == null)) return null;
    return props.plugins.reduce((count, plugin) => count + plugin.downloads, 0);
});
const listing = computed(() => props.metrics?.listing?.data ?? {});
const daily = computed(() => props.metrics?.daily ?? []);
const downloadScale = computed(() => Math.max(1, ...daily.value.map((day) => day.count)));
const growth = computed(() => {
    const recent = props.metrics?.recent;
    const previous = props.metrics?.previous;
    if (recent == null || previous == null || previous === 0) return null;
    return new Intl.NumberFormat(undefined, { style: "percent", maximumFractionDigits: 1, signDisplay: "exceptZero" })
        .format((recent - previous) / previous);
});
const detailUrl = (slug) => props.analyticsUrl + "?plugin=" + encodeURIComponent(slug);
const directoryUrl = (slug) => "https://wordpress.org/plugins/" + encodeURIComponent(slug) + "/advanced/";
const supportUrl = (slug) => "https://wordpress.org/support/plugin/" + encodeURIComponent(slug) + "/";
</script>

<template>
    <Head :title="selected ? selected.name + ' analytics' : 'Plugin analytics'" />

    <AuthShell :shell="shell" title="Plugin analytics">
        <div class="h-full overflow-y-auto bg-slate-50">
            <div class="mx-auto max-w-7xl space-y-4 px-4 py-5 lg:px-8">
                <header class="rounded-xl border border-slate-200 bg-white p-4 sm:p-6">
                    <Link :href="selected ? analyticsUrl : overviewUrl" class="text-sm font-semibold text-blue-700 underline">
                        {{ selected ? "All plugins" : "IQ Commercial overview" }}
                    </Link>
                    <h1 class="mt-2 text-2xl font-bold text-slate-950">{{ selected ? selected.name : "WordPress.org analytics" }}</h1>
                    <p class="mt-1 text-sm text-slate-600">
                        {{ selected ? "Directory metrics for this plugin." : "Directory performance across the Foomake publisher portfolio." }}
                    </p>
                </header>

                <template v-if="!selected">
                    <dl class="grid gap-4 sm:grid-cols-3">
                        <div class="rounded-xl border border-slate-200 bg-white p-4">
                            <dt class="text-sm text-slate-600">Directory listings observed</dt>
                            <dd class="mt-1 text-2xl font-bold text-slate-950">{{ showCount(plugins.length) }}</dd>
                        </div>
                        <div class="rounded-xl border border-slate-200 bg-white p-4">
                            <dt class="text-sm text-slate-600">Cumulative directory downloads</dt>
                            <dd class="mt-1 text-2xl font-bold text-slate-950">{{ showCount(portfolioDownloads) }}</dd>
                        </div>
                        <div class="rounded-xl border border-slate-200 bg-white p-4">
                            <dt class="text-sm text-slate-600">Consent-based activations</dt>
                            <dd class="mt-1 font-semibold text-slate-800">Unavailable</dd>
                        </div>
                    </dl>
                    <section class="rounded-xl border border-slate-200 bg-white p-4 sm:p-6" aria-labelledby="portfolio-plugins">
                        <h2 id="portfolio-plugins" class="text-lg font-bold">Plugins</h2>
                        <p v-if="!plugins.length" class="mt-2 text-sm text-slate-600">No directory observations have been collected yet.</p>
                        <ul v-else class="mt-3 divide-y divide-slate-200">
                            <li v-for="plugin in plugins" :key="plugin.slug" class="grid gap-2 py-3 sm:grid-cols-3 sm:items-center">
                                <div>
                                    <Link :href="detailUrl(plugin.slug)" class="font-semibold text-blue-700 underline">{{ plugin.name }}</Link>
                                    <p class="mt-1 text-xs text-slate-600">Listing observed {{ plugin.listedAsOf }} UTC</p>
                                </div>
                                <p class="text-sm text-slate-700">{{ showInstalls(plugin.activeInstalls) }} estimated active installations</p>
                                <p class="text-sm text-slate-700">
                                    {{ showCount(plugin.downloads) }} cumulative downloads
                                    <span v-if="plugin.downloadsAsOf" class="block text-xs text-slate-600">Observed {{ plugin.downloadsAsOf }} UTC</span>
                                </p>
                            </li>
                        </ul>
                    </section>
                </template>

                <template v-else>
                    <dl class="grid gap-4 min-[450px]:grid-cols-2 lg:grid-cols-4">
                        <div class="rounded-xl border border-slate-200 bg-white p-4">
                            <dt class="text-sm text-slate-600">Estimated active installations</dt>
                            <dd class="mt-1 text-2xl font-bold text-slate-950">{{ showInstalls(listing.activeInstalls) }}</dd>
                            <dd class="mt-1 text-xs text-slate-600">Directory listing {{ metrics.listing?.date }} UTC</dd>
                        </div>
                        <div class="rounded-xl border border-slate-200 bg-white p-4">
                            <dt class="text-sm text-slate-600">Cumulative downloads</dt>
                            <dd class="mt-1 text-2xl font-bold text-slate-950">{{ showCount(metrics.totals?.data?.all_time) }}</dd>
                            <dd v-if="metrics.totals" class="mt-1 text-xs text-slate-600">Directory download summary {{ metrics.totals.date }} UTC</dd>
                            <dd v-if="listing.downloadsFromInfo != null && listing.downloadsFromInfo !== metrics.totals?.data?.all_time"
                                class="mt-1 text-xs text-slate-600">Plugin info feed {{ showCount(listing.downloadsFromInfo) }}</dd>
                        </div>
                        <div class="rounded-xl border border-slate-200 bg-white p-4">
                            <dt class="text-sm text-slate-600">Downloads in the last seven complete days</dt>
                            <dd class="mt-1 text-2xl font-bold text-slate-950">{{ showCount(metrics.recent) }}</dd>
                            <dd class="mt-1 text-xs text-slate-600">
                                {{ growth === null ? "Prior-period comparison unavailable" : growth + " vs the previous seven days" }}
                            </dd>
                        </div>
                        <div class="rounded-xl border border-slate-200 bg-white p-4">
                            <dt class="text-sm text-slate-600">Consent-based activations</dt>
                            <dd class="mt-1 font-semibold text-slate-800">Unavailable</dd>
                            <dd class="mt-1 text-xs text-slate-600">Directory estimates cannot identify individual activations.</dd>
                        </div>
                    </dl>

                    <section class="rounded-xl border border-slate-200 bg-white p-4 sm:p-6" aria-labelledby="downloads-trend">
                        <div class="flex flex-wrap justify-between gap-2">
                            <h2 id="downloads-trend" class="text-lg font-bold">Daily download trend</h2>
                            <a :href="directoryUrl(selected.slug)" class="text-sm font-semibold text-blue-700 underline">WordPress.org download history</a>
                        </div>
                        <p v-if="!daily.length" class="mt-2 text-sm text-slate-600">WordPress.org has provided no daily totals for this period.</p>
                        <template v-else>
                            <p class="mt-1 text-sm text-slate-600">Days reported by WordPress.org in the past 90 days.</p>
                            <div aria-hidden="true" class="mt-4 flex h-28 items-end gap-px border-b border-slate-300 sm:gap-1">
                                <div v-for="day in daily" :key="day.date" class="flex min-w-0 flex-1 items-end h-full">
                                    <span class="w-full rounded-t bg-[#075ea6]" :style="{height: day.count / downloadScale * 100 + '%'}"
                                        :title="day.date + ' · ' + showCount(day.count)" />
                                </div>
                            </div>
                            <div class="mt-1 flex justify-between text-xs text-slate-600"><span>{{ daily[0].date }}</span><span>{{ daily.at(-1).date }}</span></div>
                            <details class="mt-3 text-sm">
                                <summary class="cursor-pointer font-semibold text-blue-700">Daily values</summary>
                                <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-1">
                                    <template v-for="day in daily" :key="day.date"><dt>{{ day.date }}</dt><dd>{{ showCount(day.count) }}</dd></template>
                                </dl>
                            </details>
                        </template>
                    </section>

                    <div class="grid gap-4 lg:grid-cols-2">
                        <section class="rounded-xl border border-slate-200 bg-white p-4 sm:p-6" aria-labelledby="ratings">
                            <h2 id="ratings" class="text-lg font-bold">Ratings and support</h2>
                            <p class="mt-2 text-sm">{{ showCount(listing.ratingCount) }} ratings
                                <span v-if="listing.ratingCount && listing.ratingPercent != null"> · {{ numbers.format(listing.ratingPercent / 20) }} out of 5</span>
                            </p>
                            <dl class="mt-2 grid grid-cols-2 gap-1 text-sm">
                                <template v-for="rating in listing.ratings" :key="rating.stars">
                                    <dt>{{ rating.stars }} {{ rating.stars === 1 ? "star" : "stars" }}</dt><dd>{{ showCount(rating.count) }}</dd>
                                </template>
                            </dl>
                            <p class="mt-3 text-sm">Directory support threads {{ showCount(listing.supportThreads) }} · Resolved {{ showCount(listing.supportResolved) }}</p>
                            <div class="mt-3 flex flex-wrap gap-x-4 gap-y-2 text-sm font-semibold text-blue-700">
                                <a :href="supportUrl(selected.slug) + 'reviews/'" class="underline">Read public reviews</a>
                                <a :href="supportUrl(selected.slug)" class="underline">View support forum</a>
                            </div>
                        </section>
                        <section class="rounded-xl border border-slate-200 bg-white p-4 sm:p-6" aria-labelledby="versions">
                            <h2 id="versions" class="text-lg font-bold">Installed version distribution</h2>
                            <dl v-if="Object.keys(metrics.distribution?.data ?? {}).length" class="mt-3 grid grid-cols-2 gap-2 text-sm">
                                <template v-for="(percent, version) in metrics.distribution.data" :key="version">
                                    <dt>{{ version }}</dt><dd>{{ numbers.format(percent) }}%</dd>
                                </template>
                            </dl>
                            <p v-else class="mt-2 text-sm text-slate-600">WordPress.org has not supplied a version breakdown.</p>
                            <h3 class="mt-4 font-semibold">Directory release history</h3>
                            <p class="mt-1 text-sm">Current version {{ listing.version ?? "Unavailable" }}<span v-if="listing.updated"> · Updated {{ listing.updated }}</span></p>
                            <ul v-if="metrics.releases.length" class="mt-2 space-y-1 text-sm text-slate-700">
                                <li v-for="release in metrics.releases" :key="release.version">{{ release.version }} · First observed {{ release.firstSeen }} UTC</li>
                            </ul>
                        </section>
                        <section class="rounded-xl border border-slate-200 bg-white p-4 sm:p-6 lg:col-span-2" aria-labelledby="search">
                            <h2 id="search" class="text-lg font-bold">Keyword search observations</h2>
                            <p v-if="!metrics.search" class="mt-2 text-sm text-slate-600">No installer-search observations are available.</p>
                            <template v-else>
                                <p class="mt-1 text-sm text-slate-600">WordPress plugin installer results in English (US), observed {{ metrics.search.date }} UTC.</p>
                                <dl class="mt-3 grid gap-2 text-sm sm:grid-cols-2">
                                    <template v-for="term in metrics.search.data" :key="term.term">
                                        <dt class="font-semibold">{{ term.term }}</dt>
                                        <dd>{{ term.position === null ? "Outside first " + term.limit + " results" : "Position " + term.position }}</dd>
                                    </template>
                                </dl>
                            </template>
                        </section>
                    </div>
                </template>
            </div>
        </div>
    </AuthShell>
</template>
