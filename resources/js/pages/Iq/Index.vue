<script setup>
import { Head, Link, usePage } from "@inertiajs/vue3";
import { computed, ref, watch } from "vue";

import AuthShell from "../../layouts/AuthShell.vue";

const props = defineProps({
    shell: { type: Object, required: true },
    section: { type: String, required: true },
    portalProducts: { type: Array, default: () => [] },
    portalSubscriptions: { type: Array, default: () => [] },
    inventoryNeedsSync: { type: Boolean, default: false },
    priceCurrency: { type: String, required: true },
    priceCatalogUrl: { type: String, required: true },
    accountInventory: { type: Array, default: () => [] },
    accountInventoryAuthorized: { type: Boolean, default: false },
    billingUrl: { type: String, default: null },
    agencyUrl: { type: String, default: null },
});

const page = usePage();
const tabs = computed(() => props.shell.navigation.groups.find((group) => group.key === "iq")?.items ?? []);
const discoverUrl = computed(() => tabs.value.find((item) => item.key === "discover")?.url);
const productsUrl = computed(() => tabs.value.find((item) => item.key === "products")?.url);
const titles = { products: "My Products", discover: "Discover", subscriptions: "Subscriptions" };
const descriptions = {
    products: "Manage the products connected to your Foomake account.",
    discover: "Find Foomake products for WordPress, WooCommerce and the web.",
    subscriptions: "Review renewal dates, active trials and billing for your products.",
};
const actions = {
    products: { label: "Discover products", url: discoverUrl },
    discover: { label: "My Products", url: productsUrl },
};
const currency = ref(props.priceCurrency);
const price = ref(null);
const priceLoading = ref(false);
const pro = computed(() => props.portalProducts.find((product) => product.slug === "foomake-referrals-pro"));
const intervals = { day: "Daily", week: "Weekly", month: "Monthly", year: "Annual" };
const money = (amount, currency) => new Intl.NumberFormat(undefined, {style: "currency", currency, currencyDisplay: "code"}).format(amount / 100);
const priceLabel = computed(() => price.value
    ? money(price.value.unit_amount, currency.value)
    : "");

watch([() => props.section, () => pro.value?.visibility, currency], async ([section, visibility, selected], _, onCleanup) => {
    price.value = null;
    priceLoading.value = false;
    if (section !== "discover" || visibility !== "published") return;
    const request = new AbortController();
    onCleanup(() => request.abort());
    priceLoading.value = true;
    try {
        const response = await fetch(`${props.priceCatalogUrl}?currency=${selected}`, {
            signal: request.signal, headers: {Accept: "application/json"}, cache: "no-store",
        });
        if (!response.ok) return;
        const data = await response.json();
        const tier = data.prices?.find((row) => row.currency === selected && row.interval === "month" && row.minimum_sites === 1);
        if (Number.isInteger(tier?.unit_amount)) price.value = tier;
    } catch {
        // The card has an explicit unavailable state when the publisher cannot verify pricing.
    } finally {
        if (!request.signal.aborted) priceLoading.value = false;
    }
}, {immediate: true});
</script>

<template>
    <Head title="IQ by Foomake" />

    <AuthShell :shell="shell" title="IQ by Foomake" :show-header="false">
        <div class="h-full overflow-y-auto bg-slate-50">
            <div class="mx-auto max-w-7xl px-4 py-5 lg:px-8">
                <p v-if="page.props.flash?.status" role="status" class="mb-4 rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900">
                    {{ page.props.flash.status }}
                </p>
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

                <template v-if="titles[section]">
                    <section class="mt-5 flex flex-wrap items-center justify-between gap-4 rounded-xl bg-gradient-to-br from-[#001f3f] to-[#234878] px-5 py-5 text-white sm:px-6">
                        <div>
                            <h2 class="text-2xl font-semibold tracking-tight">{{ titles[section] }}</h2>
                            <p class="mt-1 text-sm text-blue-100">{{ descriptions[section] }}</p>
                        </div>
                        <Link v-if="actions[section]?.url.value" :href="actions[section].url.value"
                            class="rounded-lg bg-blue-50 px-3 py-2 text-sm font-semibold text-blue-950 hover:bg-white">
                            {{ actions[section].label }}
                        </Link>
                    </section>

                    <p v-if="section !== 'discover' && !accountInventoryAuthorized" class="mt-5 rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600">
                        Ask your account administrator for access.
                    </p>

                    <template v-else-if="section === 'subscriptions'">
                        <p v-if="!portalSubscriptions.length" class="mt-5 rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600">
                            This account has no subscriptions or active trials.
                        </p>
                        <ul v-else class="mt-5 space-y-3" aria-label="Subscriptions and trials">
                            <li v-for="plan in portalSubscriptions" :key="plan.id"
                                class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                                <div>
                                    <div class="flex flex-wrap items-center gap-2">
                                        <h3 class="font-semibold text-slate-950">{{ plan.name }}</h3>
                                        <span v-for="platform in plan.platforms" :key="platform" class="rounded-full bg-blue-50 px-2 py-0.5 text-xs font-semibold text-blue-950">{{ platform }}</span>
                                        <span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-800">{{ plan.state }}</span>
                                    </div>
                                    <p v-if="plan.interval || plan.seats" class="mt-2 text-sm text-slate-600">
                                        {{ [intervals[plan.interval], plan.currency, plan.seats ? `${plan.seats} ${plan.seats === 1 ? "website" : "websites"}` : null].filter(Boolean).join(" · ") }}
                                    </p>
                                    <p v-if="plan.trialEnds" class="mt-1 text-sm text-slate-700">Trial ends {{ plan.trialEnds }} (UTC)</p>
                                    <p v-if="plan.periodEnds" class="mt-1 text-sm text-slate-700">{{ plan.periodLabel }} {{ plan.periodEnds }} (UTC)</p>
                                    <p v-if="plan.graceEnds" class="mt-1 text-sm font-semibold text-amber-900">Payment grace ends {{ plan.graceEnds }} (UTC)</p>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    <a v-for="action in [plan.open, plan.action].filter(Boolean)" :key="action.url" :href="action.url"
                                        class="rounded-lg bg-blue-50 px-3 py-2 text-sm font-semibold text-blue-950 hover:bg-blue-100">{{ action.label }}</a>
                                </div>
                            </li>
                        </ul>
                    </template>

                    <template v-else>
                        <p v-if="inventoryNeedsSync" class="mt-4 rounded-lg border border-blue-100 bg-blue-50 px-4 py-3 text-sm text-blue-950">
                            Sync installed Foomake plugins from the Sites workspace in WordPress IQ to see their versions here.
                        </p>
                        <p v-if="!portalProducts.length" class="mt-5 rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600">
                            {{ section === 'products' ? 'No products are connected to this account yet. Explore Discover or connect an existing site in WordPress IQ.' : 'No products are currently listed.' }}
                        </p>
                        <div v-else class="mt-5 grid gap-4 lg:grid-cols-2">
                            <article v-for="product in portalProducts" :id="product.slug" :key="product.slug"
                                class="flex min-w-0 flex-col gap-3 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span v-for="platform in product.platforms" :key="platform" class="rounded-full bg-blue-50 px-2 py-0.5 text-xs font-semibold text-blue-950">{{ platform }}</span>
                                    <span v-if="product.state || product.visibility === 'coming_soon'" class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-800">
                                        {{ product.state || 'Coming soon' }}
                                    </span>
                                    <span v-else-if="product.visibility === 'published' && product.directoryUrl" class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-800">Free</span>
                                </div>
                                <div>
                                    <h3 class="text-lg font-semibold tracking-tight text-slate-950">{{ product.name }}</h3>
                                    <p class="mt-1 text-sm text-slate-600">{{ product.description }}</p>
                                </div>
                                <ul v-if="product.installations?.length" class="space-y-2 text-sm text-slate-700" aria-label="Installations">
                                    <li v-for="installation in product.installations" :key="installation.website" class="break-words">
                                        <span class="font-medium">{{ installation.website }}</span>
                                        <span v-if="installation.version"> · {{ installation.version }}{{ installation.active ? '' : ' (inactive)' }}</span>
                                        <span v-if="installation.observedAt" class="block text-xs text-slate-500">Last confirmed {{ installation.observedAt }} (UTC)</span>
                                    </li>
                                </ul>
                                <p v-if="product.subscription?.trialEnds" class="text-sm text-slate-700">
                                    Trial ends {{ product.subscription.trialEnds }} (UTC)
                                </p>
                                <p v-if="product.subscription?.seats" class="text-sm text-slate-700">
                                    {{ product.subscription.seats }} {{ product.subscription.seats === 1 ? 'website' : 'websites' }} · {{ intervals[product.subscription.interval] }}
                                </p>
                                <p v-if="section === 'discover' && product.slug === 'foomake-mrp' && product.action?.label === 'Start 7-day trial'" class="text-sm font-medium text-slate-700">
                                    Your trial starts when you confirm it.
                                </p>
                                <p v-if="product.price" class="text-sm font-semibold text-slate-950">
                                    {{ money(product.price.amount, product.price.currency) }} / {{ product.price.interval }}
                                </p>
                                <div v-if="section === 'discover' && product.slug === 'foomake-referrals-pro' && product.visibility === 'published'" class="flex flex-wrap items-center gap-2 text-sm">
                                    <label for="referrals-price-currency" class="sr-only">Pricing currency</label>
                                    <select id="referrals-price-currency" v-model="currency" class="rounded-lg border-slate-300 py-1.5 text-sm">
                                        <option value="USD">USD</option>
                                        <option value="CAD">CAD</option>
                                    </select>
                                    <p v-if="priceLabel" class="font-semibold text-slate-950">{{ priceLabel }} / month for one website</p>
                                    <p v-else class="text-slate-600" role="status">{{ priceLoading ? 'Checking pricing…' : 'Pricing is currently unavailable.' }}</p>
                                </div>
                                <div class="mt-auto flex flex-wrap gap-2">
                                    <a v-for="action in [product.subscription?.open, product.action, product.upgrade ? {label: 'Explore Pro', url: product.upgrade} : null].filter(Boolean)"
                                        :key="action.url" :href="action.url" class="rounded-lg bg-blue-50 px-3 py-2 text-sm font-semibold text-blue-950 hover:bg-blue-100">{{ action.label }}</a>
                                </div>
                            </article>
                        </div>
                    </template>
                </template>

                <section v-else class="mt-5 rounded-xl border border-slate-200 bg-white p-5">
                    <div v-if="['websites', 'licenses'].includes(section)">
                        <Link v-if="section === 'websites' && agencyUrl" :href="agencyUrl" class="mb-3 inline-block text-sm font-semibold text-blue-700 hover:underline">
                            Manage agency
                        </Link>
                        <h2 class="font-semibold capitalize">{{ section }}</h2>
                        <p v-if="!accountInventoryAuthorized" class="mt-3 text-sm text-slate-600">Ask your account administrator for access.</p>
                        <p v-else-if="!accountInventory.length" class="mt-3 text-sm text-slate-600">No {{ section }} are recorded for this account yet.</p>
                        <ul v-else class="mt-3 divide-y divide-slate-100">
                            <li v-for="item in accountInventory" :key="[item.id, item.product].join(':')" class="space-y-1 py-3 text-sm">
                                <h3 class="break-words font-semibold">{{ item.product || item.website }}</h3>
                                <p v-if="item.product && item.website" class="break-words text-slate-600">{{ item.website }}</p>
                                <p v-if="item.environment" class="text-slate-600 capitalize">{{ item.environment }}</p>
                                <p v-if="item.seats" class="text-slate-600">{{ item.seats }} {{ item.seats === 1 ? "website" : "websites" }} · {{ item.currency }} · {{ item.interval === "year" ? "Annual" : "Monthly" }}</p>
                                <p v-if="item.state">{{ item.state }}</p>
                                <p v-if="item.paidThrough" class="text-slate-600">Paid through {{ item.paidThrough }} (UTC)</p>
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
