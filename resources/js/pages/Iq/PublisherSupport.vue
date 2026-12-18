<script setup>
import axios from "axios";
import { ref } from "vue";

const api = "/api/commercial/v1/admin/support";
const publisher = "/admin/iq-commercial/support";
const cases = ref(null);
const selected = ref(null);
const cursor = ref(null);
const busy = ref(false);
const message = ref("");
const error = ref("");
const reason = ref("");
const deleteCandidate = ref(null);
const action = "rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-800 disabled:opacity-50";

async function run(operation) {
    busy.value = true;
    error.value = "";
    message.value = "";
    try {
        await operation();
    } catch (exception) {
        error.value = exception.response?.status === 404
            ? "This case or attachment is no longer available."
            : "Support could not process this request. Refresh the case and try again.";
    } finally {
        busy.value = false;
    }
}

function readCases(append = false) {
    return run(async () => {
        const params = append ? { cursor: cursor.value } : {};
        const { data } = await axios.get(api + "/submissions", { params });
        cases.value = append ? [...cases.value, ...data.items] : data.items;
        cursor.value = data.next_cursor ?? null;
    });
}

async function getCase(id) {
    const { data } = await axios.get(api + "/submissions/" + id);
    const existing = cases.value.findIndex((row) => row.id === id);
    if (existing >= 0) cases.value[existing] = data.receipt;
    selected.value = data;
    deleteCandidate.value = null;
    reason.value = "";
}

function download(id) {
    return run(async () => {
        const { data } = await axios.get(api + "/attachments/" + id);
        const target = new URL(data.url, window.location.origin);
        if (target.origin !== window.location.origin) throw new Error("Invalid attachment origin");
        window.location.assign(target);
    });
}

function closeCase() {
    const id = selected.value.receipt.id;
    return run(async () => {
        await axios.post(publisher + "/submissions/" + id + "/close");
        await getCase(id);
        message.value = "Case closed. The deletion schedule is now active.";
    });
}

function retainAttachment(id) {
    return run(async () => {
        await axios.post(publisher + "/attachments/" + id + "/retain", { reason: reason.value });
        reason.value = "";
        message.value = "Attachment retained for the next 30 days.";
    });
}

function deleteAttachment() {
    return run(async () => {
        await axios.delete(publisher + "/attachments/" + deleteCandidate.value);
        await getCase(selected.value.receipt.id);
        message.value = "Attachment deleted.";
    });
}
</script>

<template>
    <section class="min-w-0 rounded-xl border border-slate-200 bg-white p-5" aria-labelledby="publisher-support-heading">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="publisher-support-heading" class="font-semibold">Support cases</h2>
            <button type="button" :class="action" :disabled="busy" @click="readCases()">
                {{ cases === null ? "Review support cases" : "Refresh cases" }}
            </button>
        </div>
        <p v-if="error" class="mt-3 text-sm text-red-800" role="alert">{{ error }}</p>
        <p v-if="message" class="mt-3 text-sm text-green-800" role="status">{{ message }}</p>
        <p v-if="cases?.length === 0" class="mt-4 text-sm text-slate-600">No retained support cases.</p>
        <div v-if="cases?.length" class="mt-4 grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
            <div class="min-w-0">
                <ul class="divide-y divide-slate-200 rounded-lg border border-slate-200" aria-label="Support case list">
                    <li v-for="row in cases" :key="row.id">
                        <button type="button" class="w-full break-all px-3 py-3 text-left text-sm"
                            :class="{ 'bg-blue-50 text-blue-900': selected?.receipt.id === row.id }"
                            :aria-pressed="selected?.receipt.id === row.id" :disabled="busy" @click="run(() => getCase(row.id))">
                            <span class="block font-semibold">{{ row.status === "reviewed" ? "Closed" : "Open" }}</span>
                            <span>{{ row.id }}</span>
                        </button>
                    </li>
                </ul>
                <button v-if="cursor" type="button" :class="action" class="mt-3" :disabled="busy" @click="readCases(true)">More cases</button>
            </div>
            <article v-if="selected" class="min-w-0 space-y-4 rounded-lg border border-slate-200 p-4">
                <div>
                    <h3 class="break-words font-semibold">{{ selected.subject }}</h3>
                    <p class="mt-1 break-words text-sm text-slate-600">{{ selected.product_id }}</p>
                </div>
                <p class="whitespace-pre-wrap break-words text-sm">{{ selected.description }}</p>
                <div v-for="id in selected.attachment_ids" :key="id" class="space-y-3 rounded-lg border border-slate-200 p-3">
                    <div class="flex flex-wrap gap-2">
                        <button type="button" :class="action" :disabled="busy" @click="download(id)">Download screenshot</button>
                        <button type="button" :class="action" :disabled="busy" @click="deleteCandidate = id">Delete screenshot</button>
                    </div>
                    <div v-if="deleteCandidate === id" class="space-y-2">
                        <p class="text-sm text-slate-700">This permanently deletes the screenshot from the case.</p>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" :class="action" :disabled="busy" @click="deleteAttachment">Confirm deletion</button>
                            <button type="button" :class="action" :disabled="busy" @click="deleteCandidate = null">Keep screenshot</button>
                        </div>
                    </div>
                    <form v-if="selected.receipt.status !== 'reviewed'" class="space-y-2" @submit.prevent="retainAttachment(id)">
                        <label class="block text-sm font-semibold">Reason to retain screenshot
                            <input v-model="reason" class="mt-1 block w-full rounded-lg border-slate-300 text-sm" maxlength="500" required />
                        </label>
                        <button type="submit" :class="action" :disabled="busy || !reason.trim()">Retain for 30 days</button>
                    </form>
                </div>
                <button v-if="selected.receipt.status !== 'reviewed'" type="button" :class="action" :disabled="busy" @click="closeCase">Close case</button>
                <p v-else class="text-sm text-slate-600">Closed. The retention schedule is active.</p>
            </article>
        </div>
    </section>
</template>
