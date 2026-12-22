<script setup>
import { Head, Link, useForm } from "@inertiajs/vue3";
import AuthShell from "../../layouts/AuthShell.vue";

const props = defineProps({
    shell: { type: Object, required: true },
    overviewUrl: { type: String, required: true },
    inventoryUrl: { type: String, required: true },
    installations: { type: Object, default: null },
    filters: { type: Object, required: true },
    selected: { type: Object, default: null },
});
const filter = useForm({
    domain: props.filters.domain ?? "",
    environment: props.filters.environment ?? "",
});
const stamp = (seconds) => seconds == null ? "Unavailable" : new Intl.DateTimeFormat(undefined, {
    dateStyle: "medium", timeStyle: "short", timeZone: "UTC",
}).format(new Date(Number(seconds) * 1000)) + " UTC";
function search() {
    filter.transform((values) => Object.fromEntries(Object.entries(values).filter(([, value]) => value)))
        .get(props.inventoryUrl);
}
</script>

<template>
    <Head :title="selected?.domain || 'Connected installations'" />
    <AuthShell :shell="shell" title="Connected installations">
        <div class="h-full overflow-y-auto bg-slate-50">
            <div class="mx-auto max-w-7xl space-y-4 px-4 py-5 lg:px-8">
                <header class="rounded-xl border border-slate-200 bg-white p-4 sm:p-6">
                    <Link :href="selected ? inventoryUrl : overviewUrl" class="text-sm font-semibold text-blue-700 underline">
                        {{ selected ? "All installations" : "IQ Commercial overview" }}
                    </Link>
                    <h2 class="mt-2 break-all text-2xl font-bold">{{ selected?.domain || "Publisher installation inventory" }}</h2>
                    <p class="mt-1 text-sm text-slate-600">Publisher connection records. WordPress.org installation estimates and optional telemetry are separate.</p>
                </header>
                <template v-if="!selected">
                    <form class="flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-white p-4" @submit.prevent="search">
                        <label class="text-sm font-medium">Domain
                            <input v-model="filter.domain" maxlength="120" class="mt-1 block w-full rounded-lg border-slate-300" />
                        </label>
                        <label class="text-sm font-medium">Environment
                            <select v-model="filter.environment" class="mt-1 block rounded-lg border-slate-300">
                                <option value="">All environments</option>
                                <option v-for="env in ['production', 'staging', 'development', 'local']" :key="env" :value="env">{{ env }}</option>
                            </select>
                        </label>
                        <button class="rounded-lg bg-[#001f3f] px-3 py-2 text-sm font-semibold text-white">Filter</button>
                        <Link v-if="Object.keys(filters).length" :href="inventoryUrl" class="px-2 py-2 text-sm text-blue-700 underline">Clear filters</Link>
                    </form>
                    <section class="rounded-xl border border-slate-200 bg-white p-4 sm:p-6">
                        <h3 class="font-semibold">{{ installations.total }} {{ filters.scope === "paid" ? "sites with paid assignments" : "registered installations" }}</h3>
                        <p v-if="filters.enrolled_on" class="text-sm text-slate-600">First enrolled {{ filters.enrolled_on }} UTC</p>
                        <p v-if="!installations.data.length" class="mt-2 text-sm text-slate-600">No matching installation records.</p>
                        <ul v-else class="mt-2 divide-y divide-slate-200">
                            <li v-for="site in installations.data" :key="site.url" class="grid gap-2 py-3 text-sm sm:grid-cols-3">
                                <div>
                                    <Link :href="site.url" class="break-all font-semibold text-blue-700 underline">{{ site.domain }}</Link>
                                    <p class="text-slate-600">{{ site.tenantName }}</p>
                                </div>
                                <span>{{ site.connection }} · {{ site.environment }}</span>
                                <span class="text-slate-600">Last connection event {{ stamp(site.lastObserved) }}</span>
                            </li>
                        </ul>
                        <nav v-if="installations.prev_page_url || installations.next_page_url" aria-label="Installation pages" class="mt-3 flex gap-4 text-sm text-blue-700">
                            <Link v-if="installations.prev_page_url" :href="installations.prev_page_url" class="underline">Previous</Link>
                            <Link v-if="installations.next_page_url" :href="installations.next_page_url" class="underline">Next</Link>
                        </nav>
                    </section>
                </template>
                <template v-else>
                    <section class="rounded-xl border border-slate-200 bg-white p-4 sm:p-6">
                        <h3 class="font-semibold">Account and connection</h3>
                        <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                            <div><dt class="text-slate-600">Foomake workspace</dt><dd>{{ selected.tenantName }}</dd></div>
                            <div><dt class="text-slate-600">Connected account</dt><dd class="break-all">{{ selected.accountEmail || "Unavailable" }}</dd></div>
                            <div><dt class="text-slate-600">Environment</dt><dd class="capitalize">{{ selected.environment }}</dd></div>
                            <div><dt class="text-slate-600">Connection authorization</dt><dd>{{ selected.connection }}</dd></div>
                            <div><dt class="text-slate-600">First recorded connection event</dt><dd>{{ stamp(selected.firstObserved) }}</dd></div>
                            <div><dt class="text-slate-600">Last recorded connection event</dt><dd>{{ stamp(selected.lastObserved) }}</dd></div>
                        </dl>
                    </section>
                    <div class="grid gap-4 lg:grid-cols-2">
                        <section class="rounded-xl border border-slate-200 bg-white p-4 sm:p-6">
                            <h3 class="font-semibold">License assignments</h3>
                            <p v-if="!selected.assignments.length" class="mt-2 text-sm text-slate-600">No retained commercial assignment.</p>
                            <ul v-else class="mt-2 divide-y divide-slate-200 text-sm">
                                <li v-for="row in selected.assignments" :key="row.product" class="py-2">
                                    <p class="font-semibold">{{ row.product }} · {{ row.state }}</p>
                                    <p>Assigned {{ stamp(row.issuedAt) }}</p>
                                    <p v-if="row.deactivatedAt">Deactivated {{ stamp(row.deactivatedAt) }}</p>
                                    <p v-else-if="row.graceEndsAt">Grace ends {{ stamp(row.graceEndsAt) }}</p>
                                    <p v-else-if="row.paidThrough">Paid period ends {{ stamp(row.paidThrough) }}</p>
                                </li>
                            </ul>
                        </section>
                        <section class="rounded-xl border border-slate-200 bg-white p-4 sm:p-6">
                            <h3 class="font-semibold">Reported plugin versions</h3>
                            <p class="mt-2 text-sm text-slate-600">Versions come from successful managed update reports. Unreported plugins and local activation changes are unknown.</p>
                            <ul v-if="selected.versions.length" class="mt-2 divide-y divide-slate-200 text-sm">
                                <li v-for="plugin in selected.versions" :key="plugin.product_id" class="py-2">
                                    {{ plugin.product_id }} · {{ plugin.installed_version }} · {{ stamp(plugin.attempted_at) }}
                                </li>
                            </ul>
                        </section>
                    </div>
                    <section class="rounded-xl border border-slate-200 bg-white p-4 sm:p-6">
                        <h3 class="font-semibold">Connection history</h3>
                        <p v-if="!selected.events.length" class="mt-2 text-sm text-slate-600">No retained connection events.</p>
                        <ol v-else class="mt-2 divide-y divide-slate-200 text-sm">
                            <li v-for="(event, index) in selected.events" :key="index" class="flex flex-wrap justify-between gap-2 py-2">
                                <span class="capitalize">{{ event.action.replaceAll("_", " ") }}</span>
                                <time>{{ stamp(event.occurred_at) }}</time>
                            </li>
                        </ol>
                    </section>
                </template>
            </div>
        </div>
    </AuthShell>
</template>
