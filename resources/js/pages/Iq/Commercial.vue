<script setup>
import { Head, Link } from "@inertiajs/vue3";
import { computed } from "vue";

import AuthShell from "../../layouts/AuthShell.vue";
import PublisherReleases from "./PublisherReleases.vue";
import PublisherSupport from "./PublisherSupport.vue";

const props = defineProps({
    shell: { type: Object, required: true },
    catalogUrl: { type: String, required: true },
    analyticsUrl: { type: String, required: true },
    installationsUrl: { type: String, required: true },
    summary: { type: Object, required: true },
    directoryPlugins: { type: Array, required: true },
    catalogProducts: { type: Array, required: true },
    releasesUrl: { type: String, required: true },
    preparedKeysets: { type: Array, required: true },
    candidateUrl: { type: String, required: true },
    forceUpdatesUrl: { type: String, required: true },
    rollbackUrl: { type: String, required: true },
    forceUpdatesAvailable: { type: Boolean, required: true },
    releaseApprovalAvailable: { type: Boolean, required: true },
    stableApprovalDigest: { type: String, default: null },
    supportAvailable: { type: Boolean, required: true },
});

const integers = new Intl.NumberFormat();
const count = (value) => integers.format(value);
const date = (value) => new Intl.DateTimeFormat(undefined, {
    dateStyle: "medium", timeStyle: "short", timeZone: "UTC",
}).format(new Date(value));
const enrollmentTotal = computed(() => props.summary.enrollmentTrend.reduce((total, day) => total + day.count, 0));
const enrollmentScale = computed(() => Math.max(1, ...props.summary.enrollmentTrend.map((day) => day.count)));
const assignmentState = (site) => {
    if (site.revoked_at) return "Connection revoked";
    if (site.deactivated_at) return "Deactivated";
    if (Number(site.paid_through) > Date.parse(props.summary.asOf) / 1000) return "Paid through";
    return "Outside paid period";
};
</script>

<template>
    <Head title="IQ Commercial" />

    <AuthShell :shell="shell" title="IQ Commercial" :show-header="false">
        <div class="h-full overflow-y-auto bg-slate-50">
            <div class="mx-auto max-w-7xl px-4 py-5 lg:px-8">
                <header class="flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-white p-4">
                    <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-[#001f3f] text-xl font-bold text-white" aria-hidden="true">IQ</span>
                    <div>
                        <h1 class="text-xl font-bold">IQ Commercial</h1>
                        <p class="mt-1 text-sm text-slate-600">Commercial overview</p>
                    </div>
                    <Link :href="analyticsUrl" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 sm:ml-auto">View analytics</Link>
                </header>

                <dl class="mt-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div v-for="card in [
                        { label: 'Published products', value: summary.products },
                        { label: 'Paid-through subscriptions', value: summary.subscriptions },
                        { label: 'Customers with paid access', value: summary.customers },
                        { label: 'Connected sites with paid assignments', value: summary.sites, url: installationsUrl + '?scope=paid' },
                    ]" :key="card.label" class="rounded-xl border border-slate-200 bg-white p-4">
                        <dt class="text-sm text-slate-600">{{ card.label }}</dt>
                        <dd class="mt-1 text-2xl font-bold text-slate-950">
                            <Link v-if="card.url" :href="card.url" class="text-blue-700 underline" :aria-label="card.label + ': ' + count(card.value)">{{ count(card.value) }}</Link>
                            <span v-else>{{ count(card.value) }}</span>
                        </dd>
                    </div>
                </dl>
                <p class="mt-2 text-xs text-slate-600">Publisher records as of {{ date(summary.asOf) }} UTC.</p>

                <nav aria-label="Commercial management" class="mt-4 flex flex-wrap gap-2">
                    <Link :href="catalogUrl" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-blue-700">Catalog and pricing</Link>
                    <a href="#subscriptions" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-blue-700">Subscriptions</a>
                    <Link :href="installationsUrl" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-blue-700">Connected installations</Link>
                    <a href="#releases" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-blue-700">Releases</a>
                    <a href="#support" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-blue-700">Support</a>
                </nav>

                <div class="mt-4 grid gap-4 lg:grid-cols-2">
                    <section id="subscriptions" class="rounded-xl border border-slate-200 bg-white p-5">
                        <h2 class="font-semibold">Subscriptions and revenue</h2>
                        <p v-if="!summary.subscriptionGroups.length" class="mt-2 text-sm text-slate-600">No paid-through commercial subscriptions.</p>
                        <ul v-else class="mt-2 divide-y divide-slate-200 text-sm">
                            <li v-for="group in summary.subscriptionGroups" :key="[group.product_id, group.currency, group.interval].join(':')" class="flex justify-between gap-3 py-2">
                                <span>{{ group.product_id }} · {{ group.currency }} · {{ group.interval }}</span>
                                <strong>{{ count(group.subscriptions) }}</strong>
                            </li>
                        </ul>
                        <p class="mt-3 text-sm text-slate-600">Recurring revenue, customer acquisition and retention history are unavailable until settled billing history is reconciled.</p>
                    </section>
                    <section id="licensed-websites" class="rounded-xl border border-slate-200 bg-white p-5">
                        <h2 class="font-semibold">Licensed websites</h2>
                        <p v-if="!summary.siteGroups.length" class="mt-2 text-sm text-slate-600">No connected sites with paid-through assignments.</p>
                        <ul v-else class="mt-2 divide-y divide-slate-200 text-sm">
                            <li v-for="group in summary.siteGroups" :key="[group.product_id, group.environment].join(':')" class="flex justify-between gap-3 py-2">
                                <span>{{ group.product_id }} · {{ group.environment }}</span>
                                <strong>{{ count(group.sites) }}</strong>
                            </li>
                        </ul>
                        <p class="mt-3 text-sm text-slate-600">Consent-based activation and upgrade counts are unavailable.</p>
                    </section>
                </div>

                <div class="mt-4 grid gap-4 lg:grid-cols-2">
                    <section class="rounded-xl border border-slate-200 bg-white p-5" aria-labelledby="iq-enrollments">
                        <h2 id="iq-enrollments" class="font-semibold">IQ installation enrollment</h2>
                        <p class="mt-1 text-2xl font-bold">{{ count(enrollmentTotal) }}</p>
                        <p class="text-sm text-slate-600">First enrollments from retained platform records over 28 UTC days. Reconnects and WordPress.org estimates are separate.</p>
                        <div v-if="enrollmentTotal" class="mt-3 flex h-20 items-end gap-1 border-b border-slate-300" aria-hidden="true">
                            <span v-for="day in summary.enrollmentTrend" :key="day.date" class="flex-1 rounded-t bg-[#075ea6]"
                                :style="{ height: day.count / enrollmentScale * 100 + '%' }" :title="day.date + ' · ' + count(day.count)" />
                        </div>
                        <details v-if="enrollmentTotal" class="mt-2 text-sm">
                            <summary class="cursor-pointer font-semibold text-blue-700">Daily enrollment counts</summary>
                            <dl class="mt-2 grid grid-cols-2 gap-1">
                                <template v-for="day in summary.enrollmentTrend" :key="day.date">
                                    <dt>{{ day.date }}</dt>
                                    <dd>
                                        <Link v-if="day.count" :href="installationsUrl + '?enrolled_on=' + day.date" class="text-blue-700 underline">{{ count(day.count) }}</Link>
                                        <span v-else>0</span>
                                    </dd>
                                </template>
                            </dl>
                        </details>
                    </section>
                    <section class="rounded-xl border border-slate-200 bg-white p-5" aria-labelledby="iq-recent-site-assignments">
                        <h2 id="iq-recent-site-assignments" class="font-semibold">Recent website assignments</h2>
                        <p v-if="!summary.siteInventory.length" class="mt-2 text-sm text-slate-600">No website assignments recorded.</p>
                        <ul v-else class="mt-2 divide-y divide-slate-200 text-sm">
                            <li v-for="(site, index) in summary.siteInventory" :key="index" class="flex flex-wrap justify-between gap-2 py-2">
                                <div class="min-w-0 break-all">
                                    <p class="font-medium">{{ site.site_url }}</p>
                                    <p class="text-slate-600">{{ site.product_id }} · {{ site.environment }}</p>
                                </div>
                                <span class="text-slate-700">{{ assignmentState(site) }}</span>
                            </li>
                        </ul>
                    </section>
                </div>

                <div class="mt-4 grid gap-4 md:grid-cols-2">
                    <section class="rounded-xl border border-slate-200 bg-white p-5">
                        <h2 class="font-semibold">Product Catalog</h2>
                        <p v-if="catalogProducts.length === 0" class="mt-3 text-sm text-slate-600">No catalog records yet.</p>
                        <ul v-else class="mt-3 space-y-2 text-sm">
                            <li v-for="product in catalogProducts" :key="product.slug" class="flex justify-between gap-3">
                                <span>{{ product.name }}</span>
                                <span class="text-slate-600">{{ product.visibility.replace('_', ' ') }}</span>
                            </li>
                        </ul>
                        <Link :href="catalogUrl" class="mt-4 inline-block text-sm font-semibold text-blue-700 underline">Manage catalog</Link>
                    </section>
                    <section id="releases" class="space-y-3" aria-label="Release management">
                        <ul v-if="summary.releases.length" class="rounded-xl border border-slate-200 bg-white p-4 text-sm">
                            <li v-for="release in summary.releases" :key="[release.product_id, release.channel].join(':')">
                                {{ release.product_id }} · {{ release.channel }} · {{ release.version }}
                            </li>
                        </ul>
                        <PublisherReleases :releases-url="releasesUrl" :candidate-url="candidateUrl"
                            :prepared-keysets="preparedKeysets"
                            :approval-available="releaseApprovalAvailable" :stable-approval-digest="stableApprovalDigest"
                            :force-updates-url="forceUpdatesUrl"
                            :force-updates-available="forceUpdatesAvailable" :rollback-url="rollbackUrl" />
                    </section>
                    <section v-if="directoryPlugins.length" class="rounded-xl border border-slate-200 bg-white p-5">
                        <h2 class="font-semibold">WordPress.org plugin portfolio</h2>
                        <ul class="mt-2 space-y-2 text-sm">
                            <li v-for="plugin in directoryPlugins" :key="plugin.slug">
                                <Link :href="analyticsUrl + '?plugin=' + encodeURIComponent(plugin.slug)" class="text-blue-700 underline">{{ plugin.name }}</Link>
                                <span v-if="plugin.downloads != null" class="block text-slate-600">{{ count(plugin.downloads) }} cumulative directory downloads</span>
                            </li>
                        </ul>
                    </section>
                    <section id="support" class="md:col-span-2" aria-label="Customer support">
                        <PublisherSupport v-if="supportAvailable" />
                        <div v-else class="rounded-xl border border-slate-200 bg-white p-5">
                            <h2 class="font-semibold">Customer support</h2>
                            <p class="mt-2 text-sm text-slate-600">Support case review is unavailable on this publisher.</p>
                        </div>
                    </section>
                </div>
            </div>
        </div>
    </AuthShell>
</template>
