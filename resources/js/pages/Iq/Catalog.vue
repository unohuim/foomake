<script setup>
import { Head, useForm } from "@inertiajs/vue3";
import { ref } from "vue";

import AuthShell from "../../layouts/AuthShell.vue";

const props = defineProps({
    shell: { type: Object, required: true },
    products: { type: Array, required: true },
    storeUrl: { type: String, required: true },
    directoryListings: { type: Array, required: true },
    synchronization: { type: Object, required: true },
    syncUrl: { type: String, required: true },
    selectedProductSlug: { type: String, required: true },
    sandboxPriceMode: { type: Boolean, required: true },
    referralsProSource: { type: Object, required: true },
    referralsProReleases: { type: Array, required: true },
    launchPricing: { type: Object, required: true },
    foundingEnrollmentUrl: { type: String, required: true },
    platformChoices: { type: Object, required: true },
});

const directorySync = useForm({});
const launchCurrency = ref("CAD");
const enrollment = useForm({ password: "" });

function saveEnrollment() {
    enrollment.transform(({ password }) => ({ password, open: !props.launchPricing.foundingEnrollment }))
        .post(props.foundingEnrollmentUrl, { preserveScroll: true, onFinish: () => enrollment.reset() });
}

const listingFor = (record) => props.directoryListings.find((listing) => listing.slug === record.slug
    || record.editions.some((edition) => edition.distribution === "directory" && edition.slug === listing.slug));
const formattedRun = (run) => new Intl.DateTimeFormat(undefined, {
    dateStyle: "medium", timeStyle: "short", timeZone: "UTC",
}).format(new Date(run.at));
const releaseLabel = (record) => {
    if (record.visibility !== "draft") return record.visibility.replace("_", " ");
    if (record.slug === "foomake-iq") return "Development";
    return record.slug === "foomake-referrals-pro" ? "Unpublished" : "Draft";
};
const syncLabels = {
    bootstrap: "Deployment snapshot", cli: "Command line", manual: "Manual sync", scheduled: "Scheduled sync",
    "github-scheduled": "GitHub scheduled sync", "github-manual": "GitHub manual sync",
};

const emptyEdition = () => ({
    slug: "",
    distribution: "directory",
    commercial: false,
    dependencies: "",
    compatibility: { php: "", wp: "", wc: "", free: "" },
    directory_url: "",
});

const product = ref(null);
const form = useForm({
    slug: "",
    name: "",
    description: "",
    visibility: "draft",
    platforms: [],
    imageLines: "",
    featureLines: "",
    editions: [emptyEdition()],
    password: "",
});
const newTier = () => ({
    currency: "CAD", interval: "month", minimum_sites: 1, maximum_sites: null, unit_amount: null,
});
const pricing = useForm({
    annualDiscount: 27,
    tiers: [newTier()],
    password: "",
});
const priceSelections = [
    { currency: "CAD", interval: "month", label: "CAD monthly" },
    { currency: "CAD", interval: "year", label: "CAD annual" },
    { currency: "USD", interval: "month", label: "USD monthly" },
    { currency: "USD", interval: "year", label: "USD annual" },
];

const hasDraftRange = (selection) => product.value?.priceDraft?.tiers.some((tier) =>
    tier.currency === selection.currency && tier.interval === selection.interval);

function savePricing() {
    pricing.transform(({ annualDiscount, tiers, password }) => ({
        annual_suggested_discount_bps: Math.round(Number(annualDiscount) * 100),
        tiers,
        expected_revision: product.value.revision,
        password,
    })).post(product.value.priceDraftUrl, {
        preserveScroll: true,
        onSuccess: (page) => edit(page.props.products.find((record) => record.id === product.value?.id) ?? null),
        onFinish: () => pricing.reset("password"),
    });
}

const total = (amount, currency) => new Intl.NumberFormat(undefined, {
    style: "currency",
    currency,
    currencyDisplay: "code",
}).format(amount / 100);

const lines = (value) => value.split("\n").map((entry) => entry.trim()).filter(Boolean);

function edit(record = null) {
    product.value = record;
    form.clearErrors();
    form.reset();
    pricing.reset();
    pricing.clearErrors();
    if (record?.priceDraft) {
        pricing.annualDiscount = record.priceDraft.annual_suggested_discount_bps / 100;
        pricing.tiers = record.priceDraft.tiers.map((tier) => ({ ...tier }));
    }
    if (record) {
        form.slug = record.slug;
        form.name = record.name;
        form.description = record.description;
        form.visibility = record.visibility;
        form.platforms = [...record.platforms];
        form.imageLines = record.images.join("\n");
        form.featureLines = record.features.join("\n");
        form.editions = record.editions.map((edition) => ({
            ...emptyEdition(),
            slug: edition.slug,
            distribution: edition.distribution,
            commercial: edition.commercial,
            dependencies: edition.dependency_slugs.join("\n"),
            compatibility: { ...emptyEdition().compatibility, ...edition.compatibility },
            directory_url: edition.directory_url ?? "",
        }));
    }
}

function save() {
    form.transform(({ imageLines, featureLines, editions, ...fields }) => ({
        ...fields,
        images: lines(imageLines),
        features: lines(featureLines),
        editions: editions.map(({ dependencies, directory_url, compatibility, ...edition }) => ({
            ...edition,
            commercial: edition.distribution === "private" && edition.commercial,
            dependency_slugs: lines(dependencies),
            compatibility: Object.fromEntries(Object.entries(compatibility).filter(([, version]) => version)),
            ...(edition.distribution === "directory" && directory_url ? { directory_url } : {}),
        })),
        ...(product.value ? { expected_revision: product.value.revision } : {}),
    })).submit(product.value ? "put" : "post", product.value?.editUrl ?? props.storeUrl, {
        preserveScroll: true,
        onSuccess: (page) => edit(page.props.products.find((record) => record.slug === form.slug) ?? null),
        onFinish: () => form.reset("password"),
    });
}

const initialProduct = props.products.find((record) => record.slug === props.selectedProductSlug);
if (initialProduct) edit(initialProduct);
</script>

<template>
    <Head title="IQ Commercial catalog" />
    <AuthShell :shell="shell" title="IQ Commercial catalog">
        <div class="h-full overflow-y-auto bg-slate-50 px-4 py-5 lg:px-8">
            <div class="mx-auto grid max-w-7xl gap-4 md:grid-cols-[minmax(15rem,1fr)_minmax(0,2fr)]">
                <section class="rounded-xl border border-slate-200 bg-white p-4 md:col-span-2" aria-labelledby="directory-sync">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 id="directory-sync" class="font-semibold">WordPress.org synchronization</h2>
                            <p v-if="synchronization.latest" class="mt-1 text-sm text-slate-600">
                                {{ syncLabels[synchronization.latest.source] }} · {{ formattedRun(synchronization.latest) }} UTC
                            </p>
                            <p v-else class="mt-1 text-sm text-slate-600">Waiting for the first collection.</p>
                            <p class="mt-1 text-xs text-slate-600">
                                Last successful sync
                                {{ synchronization.successful ? formattedRun(synchronization.successful) + " UTC" : "unavailable" }}
                                · Next scheduled {{ formattedRun({ at: synchronization.nextScheduledAt }) }} UTC
                            </p>
                            <p class="mt-1 text-xs text-slate-600">
                                <template v-if="synchronization.scheduled">
                                    Latest scheduled run {{ formattedRun(synchronization.scheduled) }} UTC
                                    · {{ synchronization.scheduled.failures.length ? "some feeds unavailable" : "successful" }}
                                </template>
                                <template v-else>No scheduled run has reported yet.</template>
                            </p>
                        </div>
                        <form @submit.prevent="directorySync.post(syncUrl, { preserveScroll: true })">
                            <button type="submit" :disabled="directorySync.processing"
                                class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-blue-700 hover:bg-slate-50 disabled:opacity-50">
                                {{ directorySync.processing ? "Synchronizing…" : "Sync WordPress.org" }}
                            </button>
                        </form>
                    </div>
                    <ul v-if="synchronization.latest?.failures.length" aria-label="Collection failures" class="mt-2 list-inside list-disc text-sm text-amber-800">
                        <li v-for="failure in synchronization.latest.failures" :key="failure">{{ failure }}</li>
                    </ul>
                    <p v-if="directorySync.errors.directory_sync" role="status" class="mt-2 text-sm text-amber-800">{{ directorySync.errors.directory_sync }}</p>
                </section>
                <section class="self-start rounded-xl border border-slate-200 bg-white p-4">
                    <div class="flex items-center justify-between gap-3">
                        <h2 class="font-semibold">Products</h2>
                        <button type="button" class="text-sm font-semibold text-blue-700 underline" @click="edit()">New product</button>
                    </div>
                    <p v-if="products.length === 0" class="mt-3 text-sm text-slate-600">No catalog records yet.</p>
                    <ul v-else class="mt-3 divide-y divide-slate-100">
                        <li v-for="record in products" :key="record.id">
                            <button type="button" :aria-pressed="product?.id === record.id" class="flex w-full items-start gap-3 rounded px-2 py-3 text-left text-sm hover:bg-blue-50" @click="edit(record)">
                                <img v-if="record.images.length" :src="record.images[0]" alt="" referrerpolicy="no-referrer" class="h-10 w-14 shrink-0 rounded object-cover">
                                <span class="min-w-0">
                                    <span class="block font-semibold">{{ record.name }}</span>
                                    <span class="mt-1 block capitalize text-slate-600">{{ releaseLabel(record) }}</span>
                                    <span v-if="listingFor(record)?.version" class="block text-xs text-slate-600">WordPress.org version {{ listingFor(record).version }}</span>
                                </span>
                            </button>
                        </li>
                    </ul>
                </section>

                <div class="space-y-4">
                <section v-if="product?.slug === 'foomake-referrals-pro'" aria-labelledby="approved-launch-pricing"
                    class="space-y-4 rounded-xl border border-slate-200 bg-white p-4">
                    <div class="flex flex-wrap items-end justify-between gap-2">
                        <div>
                            <h2 id="approved-launch-pricing" class="font-semibold">Approved launch pricing</h2>
                            <p class="text-sm text-slate-600">Per website before tax. The selected tier applies to every site.</p>
                        </div>
                        <label class="text-sm font-semibold">Currency
                            <select v-model="launchCurrency" class="ml-1 rounded-lg border-slate-300 text-sm">
                                <option>CAD</option><option>USD</option>
                            </select>
                        </label>
                    </div>
                    <ul class="grid gap-2 sm:grid-cols-2">
                        <li v-for="tier in launchPricing.tiers" :key="tier.minimum" class="rounded-lg border border-slate-200 p-3 text-sm">
                            <h3 class="mb-2 font-semibold">
                                {{ tier.minimum === tier.maximum ? "1 website" : `${tier.minimum}–${tier.maximum} websites` }}
                            </h3>
                            <dl class="space-y-2">
                                <div v-for="schedule in ['regular', 'founding']" :key="schedule">
                                    <dt class="font-medium capitalize">{{ schedule }}</dt>
                                    <dd class="text-slate-700">
                                        {{ total(tier[launchCurrency][schedule].month, launchCurrency) }} / month ·
                                        {{ total(tier[launchCurrency][schedule].year, launchCurrency) }} / year
                                    </dd>
                                    <dd class="text-xs text-slate-600">
                                        {{ total(tier[launchCurrency][schedule].month * 12 - tier[launchCurrency][schedule].year, launchCurrency) }}
                                        less per site per year with annual billing
                                    </dd>
                                </div>
                            </dl>
                        </li>
                    </ul>
                    <p class="rounded-lg bg-amber-50 p-2 text-sm text-amber-900">
                        25 or more websites require contacting sales. Some approved tier changes lower the total cost as site quantity increases.
                    </p>
                    <dl class="space-y-1 text-sm text-slate-700">
                        <div><dt class="inline font-semibold">Pricing revision </dt><dd class="inline">{{ launchPricing.revision }}</dd></div>
                        <div>
                            <dt class="inline font-semibold">Production Stripe catalog </dt>
                            <dd v-if="launchPricing.preparedAt" class="inline">
                                {{ Object.keys(launchPricing.stripePrices).length }} inactive price schedules prepared
                            </dd>
                            <dd v-else class="inline">Preparation pending</dd>
                        </div>
                        <div v-if="launchPricing.sellerId">
                            <dt class="inline font-semibold">Verified seller </dt>
                            <dd class="inline">{{ launchPricing.seller || "Stripe account" }} · {{ launchPricing.sellerId.slice(-6) }}</dd>
                        </div>
                        <div><dt class="inline font-semibold">Commercial sales </dt><dd class="inline">Disabled</dd></div>
                    </dl>
                    <form class="space-y-2 border-t border-slate-200 pt-3" @submit.prevent="saveEnrollment">
                        <h3 class="text-sm font-semibold">New founding enrollment {{ launchPricing.foundingEnrollment ? "open at launch" : "closed" }}</h3>
                        <p class="text-sm text-slate-600">Changes apply to new enrollment. Existing eligible customers retain founding prices while they remain subscribed.</p>
                        <label class="block text-sm">Confirm your password
                            <input v-model="enrollment.password" type="password" autocomplete="current-password" required
                                class="mt-1 block w-full rounded-lg border-slate-300 sm:max-w-xs">
                        </label>
                        <p v-if="enrollment.errors.password" role="alert" class="text-sm text-red-800">{{ enrollment.errors.password }}</p>
                        <button type="submit" :disabled="enrollment.processing"
                            class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold disabled:opacity-50">
                            {{ launchPricing.foundingEnrollment ? "Close new founding enrollment" : "Open new founding enrollment" }}
                        </button>
                    </form>
                </section>
                <section v-if="product?.slug === 'foomake-referrals-pro'" class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
                    <h2 class="font-semibold">Referrals editions and releases</h2>
                    <dl class="grid gap-3 text-sm sm:grid-cols-2">
                        <div><dt class="font-semibold">Free · WordPress.org</dt>
                            <dd>Referral links and customer store credit for WooCommerce.</dd></div>
                        <div><dt class="font-semibold">Pro · Private distribution</dt>
                            <dd>Multiple programs, custom incentives and merchant reporting.</dd></div>
                    </dl>
                    <p class="text-sm text-slate-600">Latest source version {{ referralsProSource.version }} · {{ referralsProSource.status }}.
                        Requires Referrals Free {{ referralsProSource.compatibility.free }} or newer and IQ {{ referralsProSource.iqMinimum }} or newer.
                        Rotating publisher keys require IQ {{ referralsProSource.rotatingKeysIqMinimum }} or newer.</p>
                    <ul v-if="referralsProReleases.length" class="divide-y divide-slate-200 text-sm">
                        <li v-for="release in referralsProReleases" :key="release.version" class="py-2">
                            {{ release.version }} · {{ release.status }}<span v-if="release.released_at"> · {{ release.released_at }}</span>
                        </li>
                    </ul>
                    <p v-else class="text-sm text-slate-600">No private release is registered with this publisher.</p>
                </section>
                <form class="space-y-4 rounded-xl border border-slate-200 bg-white p-4" @submit.prevent="save">
                    <h2 class="font-semibold">{{ product ? "Edit product" : "New product" }}</h2>
                    <ul v-if="form.hasErrors" role="alert" class="space-y-1 rounded-lg bg-red-50 p-3 text-sm text-red-800">
                        <li v-for="(message, field) in form.errors" :key="field">{{ message }}</li>
                    </ul>
                    <label class="block text-sm font-semibold">Name
                        <input v-model="form.name" required maxlength="255" class="mt-1 block w-full rounded-lg border-slate-300">
                    </label>
                    <label class="block text-sm font-semibold">Slug
                        <input v-model="form.slug" required maxlength="128" :readonly="Boolean(product)" class="mt-1 block w-full rounded-lg border-slate-300">
                    </label>
                    <label class="block text-sm font-semibold">Description
                        <textarea v-model="form.description" required maxlength="4000" class="mt-1 block w-full rounded-lg border-slate-300" />
                    </label>
                    <label class="block text-sm font-semibold">Visibility
                        <select v-model="form.visibility" class="mt-1 block w-full rounded-lg border-slate-300">
                            <option value="draft">Draft</option>
                            <option value="coming_soon">Coming Soon</option>
                            <option value="published">Published</option>
                            <option value="retired">Retired</option>
                        </select>
                    </label>
                    <fieldset class="space-y-2">
                        <legend class="text-sm font-semibold">Platforms</legend>
                        <label v-for="(label, key) in platformChoices" :key="key" class="flex items-center gap-2 text-sm">
                            <input v-model="form.platforms" type="checkbox" :value="key">
                            {{ label }}
                        </label>
                    </fieldset>
                    <label class="block text-sm font-semibold">Features, one per line
                        <textarea v-model="form.featureLines" class="mt-1 block w-full rounded-lg border-slate-300" />
                    </label>
                    <label class="block text-sm font-semibold">HTTPS image URLs, one per line
                        <textarea v-model="form.imageLines" class="mt-1 block w-full rounded-lg border-slate-300" />
                    </label>

                    <fieldset v-for="(edition, index) in form.editions" :key="index" class="space-y-3 rounded-lg border border-slate-200 p-3">
                        <legend class="px-1 text-sm font-semibold">Edition {{ index + 1 }}</legend>
                        <button v-if="form.editions.length > 1" type="button" class="text-sm text-red-700 underline" @click="form.editions.splice(index, 1)">Remove edition</button>
                        <label class="block text-sm">Plugin slug
                            <input v-model="edition.slug" required class="mt-1 block w-full rounded-lg border-slate-300">
                        </label>
                        <label class="block text-sm">Distribution
                            <select v-model="edition.distribution" class="mt-1 block w-full rounded-lg border-slate-300">
                                <option value="directory">WordPress.org</option>
                                <option value="private">Private</option>
                            </select>
                        </label>
                        <label v-if="edition.distribution === 'private'" class="flex items-center gap-2 text-sm">
                            <input v-model="edition.commercial" type="checkbox"> Premium edition
                        </label>
                        <label v-else class="block text-sm">WordPress.org listing URL
                            <input v-model="edition.directory_url" type="url" class="mt-1 block w-full rounded-lg border-slate-300">
                        </label>
                        <label class="block text-sm">Dependency slugs, one per line
                            <textarea v-model="edition.dependencies" class="mt-1 block w-full rounded-lg border-slate-300" />
                        </label>
                        <div class="grid gap-2 sm:grid-cols-2">
                            <label v-for="[field, label] in [['php', 'PHP'], ['wp', 'WordPress'], ['wc', 'WooCommerce'], ['free', 'Free edition']]" :key="field" class="block text-sm">
                                {{ label }} minimum
                                <input v-model="edition.compatibility[field]" :required="field === 'php' || field === 'wp'" maxlength="32" class="mt-1 block w-full rounded-lg border-slate-300">
                            </label>
                        </div>
                    </fieldset>

                    <button v-if="form.editions.length < 10" type="button" class="text-sm font-semibold text-blue-700 underline" @click="form.editions.push(emptyEdition())">Add edition</button>

                    <label class="block text-sm font-semibold">Confirm your password
                        <input v-model="form.password" type="password" autocomplete="current-password" required class="mt-1 block w-full rounded-lg border-slate-300">
                    </label>
                    <button type="submit" :disabled="form.processing" class="rounded-lg bg-blue-700 px-3 py-2 text-sm font-semibold text-white disabled:opacity-50">Save product</button>
                </form>

                <form v-if="product" class="space-y-4 rounded-xl border border-slate-200 bg-white p-4" @submit.prevent="savePricing">
                    <h2 class="font-semibold">Price draft</h2>
                    <p class="text-sm text-slate-600">These rates are private drafts. IQ and Stripe Checkout do not use them.</p>
                    <section v-if="product.slug === 'foomake-referrals-pro'" aria-labelledby="referrals-purchase-status"
                        class="space-y-2 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm">
                        <h3 id="referrals-purchase-status" class="font-semibold">Referrals Pro purchasing</h3>
                        <p v-if="sandboxPriceMode">Sandbox pricing uses configured Stripe test prices.</p>
                        <p v-else>Live purchasing is unavailable. Stripe pricing, Checkout and payment reconciliation currently run in sandbox mode only.</p>
                        <dl class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-3 gap-y-1">
                            <template v-for="selection in priceSelections" :key="selection.label">
                                <dt>{{ selection.label }}</dt>
                                <dd>{{ hasDraftRange(selection) ? "Draft ranges saved" : "No saved draft" }}</dd>
                            </template>
                        </dl>
                    </section>
                    <ul v-if="pricing.hasErrors" role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-800">
                        <li v-for="(message, field) in pricing.errors" :key="field">{{ message }}</li>
                    </ul>
                    <ul v-if="product.priceDraft?.warnings.length" class="space-y-1 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                        <li v-for="warning in product.priceDraft.warnings" :key="`${warning.currency}-${warning.interval}-${warning.next_sites}`">
                            {{ warning.currency }} per {{ warning.interval }} drops from {{ total(warning.previous_total, warning.currency) }}
                            at {{ warning.previous_sites }} sites to {{ total(warning.next_total, warning.currency) }} at {{ warning.next_sites }} sites.
                        </li>
                    </ul>
                    <label class="block text-sm">Suggested annual discount (%)
                        <input v-model.number="pricing.annualDiscount" type="number" min="0" max="100" step="0.01" required class="mt-1 block rounded-lg border-slate-300">
                    </label>
                    <fieldset v-for="(tier, index) in pricing.tiers" :key="index" class="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-2">
                        <legend class="px-1 text-sm font-semibold">Price range {{ index + 1 }}</legend>
                        <label class="block text-sm">Currency
                            <select v-model="tier.currency" class="mt-1 block w-full rounded-lg border-slate-300"><option>CAD</option><option>USD</option></select>
                        </label>
                        <label class="block text-sm">Interval
                            <select v-model="tier.interval" class="mt-1 block w-full rounded-lg border-slate-300">
                                <option value="month">Monthly</option><option value="year">Annual</option>
                            </select>
                        </label>
                        <label class="block text-sm">Minimum websites
                            <input v-model.number="tier.minimum_sites" type="number" min="1" max="1000000" required class="mt-1 block w-full rounded-lg border-slate-300">
                        </label>
                        <label class="block text-sm">Maximum websites (optional)
                            <input :value="tier.maximum_sites" type="number" min="1" max="1000000" class="mt-1 block w-full rounded-lg border-slate-300" @input="tier.maximum_sites = $event.target.value === '' ? null : Number($event.target.value)">
                        </label>
                        <label class="block text-sm">Price per website for the full interval (cents)
                            <input v-model.number="tier.unit_amount" type="number" min="1" max="2000000000" required class="mt-1 block w-full rounded-lg border-slate-300">
                        </label>
                        <button v-if="pricing.tiers.length > 1" type="button" class="self-end justify-self-start text-sm text-red-700 underline" @click="pricing.tiers.splice(index, 1)">Remove price range</button>
                    </fieldset>
                    <button v-if="pricing.tiers.length < 100" type="button" class="text-sm font-semibold text-blue-700 underline" @click="pricing.tiers.push(newTier())">Add price range</button>
                    <label class="block text-sm">Confirm your password
                        <input v-model="pricing.password" type="password" autocomplete="current-password" required class="mt-1 block w-full rounded-lg border-slate-300">
                    </label>
                    <button type="submit" :disabled="pricing.processing" class="rounded-lg bg-blue-700 px-3 py-2 text-sm font-semibold text-white disabled:opacity-50">Save unpublished draft</button>
                </form>
                </div>
            </div>
        </div>
    </AuthShell>
</template>
