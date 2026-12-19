<script setup>
import { Head, Link } from "@inertiajs/vue3";

import AuthShell from "../../layouts/AuthShell.vue";
import PublisherReleases from "./PublisherReleases.vue";
import PublisherSupport from "./PublisherSupport.vue";

defineProps({
    shell: { type: Object, required: true },
    catalogUrl: { type: String, required: true },
    analyticsUrl: { type: String, required: true },
    catalogProducts: { type: Array, required: true },
    releasesUrl: { type: String, required: true },
    candidateUrl: { type: String, required: true },
    forceUpdatesUrl: { type: String, required: true },
    rollbackUrl: { type: String, required: true },
    forceUpdatesAvailable: { type: Boolean, required: true },
    releaseApprovalAvailable: { type: Boolean, required: true },
    supportAvailable: { type: Boolean, required: true },
});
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
                        <p class="mt-1 text-sm text-slate-600">Publisher workspace</p>
                    </div>
                    <Link :href="analyticsUrl" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 sm:ml-auto">View analytics</Link>
                </header>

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
                    <PublisherReleases :releases-url="releasesUrl" :candidate-url="candidateUrl"
                        :approval-available="releaseApprovalAvailable" :force-updates-url="forceUpdatesUrl"
                        :force-updates-available="forceUpdatesAvailable" :rollback-url="rollbackUrl" />
                    <PublisherSupport v-if="supportAvailable" class="md:col-span-2" />
                </div>
            </div>
        </div>
    </AuthShell>
</template>
