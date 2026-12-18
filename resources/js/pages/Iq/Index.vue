<script setup>
import { Head, Link } from "@inertiajs/vue3";
import { computed } from "vue";

import AuthShell from "../../layouts/AuthShell.vue";

const props = defineProps({
    shell: { type: Object, required: true },
    section: { type: String, required: true },
    products: { type: Array, required: true },
    billingUrl: { type: String, default: null },
    agencyUrl: { type: String, default: null },
});

const tabs = computed(() => props.shell.navigation.groups.find((group) => group.key === "iq")?.items ?? []);
const discoverUrl = computed(() => tabs.value.find((item) => item.key === "discover")?.url);
</script>

<template>
    <Head title="IQ by Foomake" />

    <AuthShell :shell="shell" title="IQ by Foomake" :show-header="false">
        <div class="h-full overflow-y-auto bg-slate-50">
            <div class="mx-auto max-w-7xl px-4 py-5 lg:px-8">
                <header class="flex items-center gap-3">
                    <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-blue-700 text-xl font-bold text-white shadow-sm" aria-hidden="true">IQ</span>
                    <div>
                        <h1 class="text-xl font-bold leading-tight text-slate-950">IQ by Foomake</h1>
                        <p class="mt-1 text-sm text-slate-600">Smarter business starts here.</p>
                    </div>
                </header>

                <nav class="mt-5 flex gap-2 overflow-x-auto border-b border-slate-200 pb-2 md:hidden" aria-label="IQ sections">
                    <Link
                        v-for="tab in tabs"
                        :key="tab.key"
                        :href="tab.url"
                        :aria-current="tab.active ? 'page' : undefined"
                        class="shrink-0 rounded-lg px-3 py-2 text-sm font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700"
                        :class="tab.active ? 'bg-blue-700 text-white' : 'text-slate-700 hover:bg-blue-50'"
                    >
                        {{ tab.label }}
                    </Link>
                </nav>

                <section v-if="section === 'products'" class="mt-5 rounded-xl bg-[#001f3f] px-5 py-5 text-white shadow-sm sm:px-6">
                    <h2 class="text-xl font-semibold">Your IQ workspace</h2>
                    <p class="mt-1 text-sm text-blue-100">Manage FooMake products, websites and licenses in one place.</p>
                </section>

                <div v-if="section === 'products'" class="mt-4 grid gap-4 lg:grid-cols-3">
                    <section class="rounded-xl border border-slate-200 bg-white p-5 lg:col-span-2">
                        <h2 class="font-semibold">My Products</h2>
                        <p class="mt-3 text-sm text-slate-600">Commercial product access is not available in this workspace yet.</p>
                        <Link v-if="discoverUrl" :href="discoverUrl" class="mt-4 inline-block rounded-lg bg-blue-700 px-3 py-2 text-sm font-semibold text-white hover:bg-blue-800">
                            Discover products
                        </Link>
                    </section>
                    <section class="rounded-xl border border-slate-200 bg-white p-5">
                        <h2 class="font-semibold">Platforms</h2>
                        <ul class="mt-3 space-y-2 text-sm text-slate-600">
                            <li>WordPress</li>
                            <li>WooCommerce</li>
                        </ul>
                    </section>
                </div>

                <section v-else class="mt-5 rounded-xl border border-slate-200 bg-white p-5">
                    <div v-if="section === 'websites'">
                        <Link v-if="agencyUrl" :href="agencyUrl" class="mb-3 inline-block text-sm font-semibold text-blue-700 hover:underline">
                            Manage agency
                        </Link>
                        <h2 class="font-semibold">Websites</h2>
                        <p class="mt-3 text-sm text-slate-600">Commercial website registration is not available yet.</p>
                    </div>
                    <div v-else-if="section === 'licenses'">
                        <h2 class="font-semibold">Licenses</h2>
                        <p class="mt-3 text-sm text-slate-600">Plugin license management is not available yet.</p>
                    </div>
                    <div v-else-if="section === 'discover'">
                        <h2 class="font-semibold">Discover</h2>
                        <p v-if="products.length === 0" class="mt-3 text-sm text-slate-600">No products are currently listed.</p>
                        <ul v-else class="mt-3 divide-y divide-slate-100">
                            <li v-for="product in products" :key="product.id" class="py-3">
                                <h3 class="text-sm font-semibold">{{ product.name }}</h3>
                                <p class="mt-1 text-sm text-slate-600">{{ product.description }}</p>
                                <p v-if="product.visibility === 'coming_soon'" class="mt-1 text-sm font-medium text-slate-700">Coming Soon</p>
                                <template v-else>
                                    <a v-for="edition in product.editions.filter((item) => item.directory_url)" :key="edition.slug" :href="edition.directory_url" class="mt-2 mr-4 inline-block text-sm font-semibold text-blue-700 underline">
                                        View {{ edition.slug }} on WordPress.org
                                    </a>
                                </template>
                            </li>
                        </ul>
                    </div>
                    <div v-else>
                        <h2 class="font-semibold">Support</h2>
                        <p class="mt-3 text-sm text-slate-600">Plugin support submissions are not available yet.</p>
                        <Link v-if="billingUrl" :href="billingUrl" class="mt-3 inline-block text-sm font-semibold text-blue-700 hover:underline">
                            Manage MRP billing in Admin
                        </Link>
                    </div>
                </section>
            </div>
        </div>
    </AuthShell>
</template>
