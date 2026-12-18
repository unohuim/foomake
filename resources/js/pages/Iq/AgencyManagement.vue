<script setup>
import { Head, Link } from "@inertiajs/vue3";
import AuthShell from "../../layouts/AuthShell.vue";

defineProps({
    shell: { type: Object, required: true },
    csrf: { type: String, required: true },
    returnUrl: { type: String, required: true },
    requestUrl: { type: String, default: null },
    notice: { type: String, default: null },
    websites: { type: Array, default: () => [] },
    clients: { type: Object, default: null },
    review: { type: Object, default: null },
    errors: { type: Object, default: () => ({}) },
});

const reviewHeadings = {
    trust_site: "Confirm management website",
    create_client: "Confirm client registration",
    rename_client: "Confirm client name change",
};
</script>

<template>
    <Head title="Agency management" />
    <AuthShell :shell="shell" title="Agency management" :show-header="false">
        <div class="h-full overflow-y-auto bg-slate-50">
            <main class="mx-auto max-w-5xl space-y-5 px-4 py-6 sm:px-6 lg:px-8">
                <header>
                    <Link :href="review ? returnUrl : '/iq/websites'" class="text-sm font-semibold text-blue-700 hover:underline">
                        {{ review ? "Back to agency management" : "Back to websites" }}
                    </Link>
                    <h1 class="mt-3 text-2xl font-bold text-slate-950">{{ review ? reviewHeadings[review.action] : "Agency management" }}</h1>
                </header>

                <p v-if="notice" role="status" class="rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-950">{{ notice }}</p>
                <div v-if="Object.keys(errors).length" role="alert" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-950">
                    <p v-for="(error, field) in errors" :key="field">{{ error }}</p>
                </div>

                <section v-if="review" class="space-y-4 rounded-xl border border-slate-200 bg-white p-5">
                    <p class="break-words font-semibold text-slate-900">{{ review.subject }}</p>
                    <p v-if="review.action === 'trust_site'" class="text-sm text-slate-600">
                        Authorized agency administrators can view and manage the portfolio from this site after email verification.
                    </p>
                    <form method="post" :action="review.url">
                        <input type="hidden" name="_token" :value="csrf" />
                        <button type="submit" class="min-h-11 rounded-lg bg-blue-700 px-4 text-sm font-semibold text-white hover:bg-blue-800">
                            Confirm change
                        </button>
                    </form>
                </section>

                <template v-else>
                    <section class="space-y-4 rounded-xl border border-slate-200 bg-white p-5">
                        <div>
                            <h2 class="text-lg font-semibold text-slate-950">Management websites</h2>
                            <p class="mt-1 text-sm text-slate-600">Choose a connected website your agency controls for managing its portfolio in IQ.</p>
                        </div>
                        <p v-if="!websites.length" class="text-sm text-slate-600">Connect your agency’s own website in IQ to add it here.</p>
                        <ul v-else class="divide-y divide-slate-200">
                            <li v-for="website in websites" :key="website.id" class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between">
                                <span class="min-w-0 break-words text-sm font-medium text-slate-900">{{ website.site_url }}</span>
                                <span v-if="website.connection_revision === website.agency_management_revision" class="text-sm font-semibold text-green-700">Authorized</span>
                                <form v-else method="post" :action="requestUrl">
                                    <input type="hidden" name="_token" :value="csrf" />
                                    <input type="hidden" name="action" value="trust_site" />
                                    <input type="hidden" name="site_id" :value="website.id" />
                                    <button type="submit" class="min-h-11 rounded-lg border border-slate-300 px-3 text-sm font-semibold text-blue-700">
                                        Authorize website
                                    </button>
                                </form>
                            </li>
                        </ul>
                    </section>

                    <section class="space-y-4 rounded-xl border border-slate-200 bg-white p-5">
                        <h2 class="text-lg font-semibold text-slate-950">Clients</h2>
                        <form method="post" :action="requestUrl" class="flex flex-col gap-2 sm:flex-row sm:items-end">
                            <input type="hidden" name="_token" :value="csrf" />
                            <input type="hidden" name="action" value="create_client" />
                            <label class="flex min-w-0 flex-1 flex-col gap-1 text-sm font-medium text-slate-800">
                                Client name
                                <input required name="name" maxlength="4000" class="min-h-11 rounded-lg border-slate-300" />
                            </label>
                            <button type="submit" class="min-h-11 rounded-lg bg-blue-700 px-4 text-sm font-semibold text-white hover:bg-blue-800">
                                Register client
                            </button>
                        </form>
                        <ul v-if="clients?.data.length" class="divide-y divide-slate-200">
                            <li v-for="client in clients.data" :key="client.id" class="py-3">
                                <details>
                                    <summary class="cursor-pointer break-words text-sm font-semibold text-slate-900">{{ client.name }}</summary>
                                    <form method="post" :action="requestUrl" class="mt-3 flex flex-col gap-2 sm:flex-row sm:items-end">
                                        <input type="hidden" name="_token" :value="csrf" />
                                        <input type="hidden" name="action" value="rename_client" />
                                        <input type="hidden" name="client_id" :value="client.id" />
                                        <label class="flex min-w-0 flex-1 flex-col gap-1 text-sm font-medium text-slate-800">
                                            Edit client name
                                            <input required name="name" maxlength="4000" :value="client.name" class="min-h-11 rounded-lg border-slate-300" />
                                        </label>
                                        <button type="submit" class="min-h-11 rounded-lg border border-slate-300 px-3 text-sm font-semibold text-blue-700">
                                            Request name change
                                        </button>
                                    </form>
                                </details>
                            </li>
                        </ul>
                        <nav v-if="clients?.prev_page_url || clients?.next_page_url" class="flex gap-4 text-sm font-semibold text-blue-700" aria-label="Client pages">
                            <Link v-if="clients.prev_page_url" :href="clients.prev_page_url">Previous clients</Link>
                            <Link v-if="clients.next_page_url" :href="clients.next_page_url">Next clients</Link>
                        </nav>
                    </section>
                </template>
            </main>
        </div>
    </AuthShell>
</template>
