<script setup>
import axios from "axios";
import { onMounted, reactive, ref } from "vue";

const props = defineProps({
    releasesUrl: { type: String, required: true },
    preparedKeysets: { type: Array, required: true },
    candidateUrl: { type: String, required: true },
    approvalAvailable: { type: Boolean, required: true },
    stableApprovalDigest: { type: String, default: null },
    forceUpdatesUrl: { type: String, required: true },
    rollbackUrl: { type: String, required: true },
    forceUpdatesAvailable: { type: Boolean, required: true },
});

const minimums = { php: "PHP", wp: "WordPress", wc: "WooCommerce", free: "Referrals Free", iq: "IQ by Foomake" };
const channels = { stable: "Stable", beta: "Beta", development: "Development" };
const releases = ref([]);
const cursor = ref(null);
const selected = ref(null);
const busy = ref(false);
const error = ref("");
const notice = ref("");
const upload = reactive({ version: "", changelog: "", compatibility: {} });
const approval = reactive({ action: "", channel: "stable", reason: "", advisory: "", password: "" });
const pendingKeysets = ref([...props.preparedKeysets]);
const keysetPassword = ref("");
const keysetError = ref("");
const keysetNotice = ref("");
const importingKeysets = ref(false);
const keysetLabels = { entitlement: "Entitlement signing", release: "Release signing" };
const commandRelease = ref(null);
const command = reactive({ kind: "", sites: "", reason: "", password: "", schemaEvidence: "" });
const batch = ref(null);
const batchId = ref("");
const formInput = "mt-1 block w-full rounded-lg border-slate-300 text-sm";
const button = "rounded-lg bg-blue-700 px-3 py-2 text-sm font-semibold text-white disabled:opacity-50";
let uploadRetry = {};
let approvalRetry = {};
let commandRetry = {};

function requestHeaders(previous, fingerprint) {
    if (previous.fingerprint !== fingerprint) {
        previous.fingerprint = fingerprint;
        previous.key = crypto.randomUUID();
    }
    return { "Idempotency-Key": previous.key, Accept: "application/json" };
}

function message(exception) {
    if (exception.response?.status === 409) {
        return exception.response.data?.message || "Review the current release and targets before retrying.";
    }
    const errors = exception.response?.data?.errors;
    return errors ? Object.values(errors).flat().join(" ") : "The publisher could not process the request.";
}

async function load(next = null) {
    const { data } = await axios.get(props.releasesUrl, {
        headers: { Accept: "application/json" },
        params: { product_id: "foomake-referrals", ...(next ? { cursor: next } : {}) },
    });
    releases.value = next ? [...releases.value, ...data.items] : data.items;
    cursor.value = data.next_cursor ?? null;
}

async function run(action) {
    error.value = "";
    notice.value = "";
    busy.value = true;
    try {
        await action();
    } catch (exception) {
        error.value = message(exception);
    } finally {
        busy.value = false;
    }
}

async function approveKeysets() {
    if (importingKeysets.value) {
        return;
    }

    importingKeysets.value = true;
    keysetError.value = "";
    keysetNotice.value = "";
    try {
        for (const keyset of [...pendingKeysets.value]) {
            await axios.post(keyset.url, {
                signed_keyset: keyset.signed_keyset,
                password: keysetPassword.value,
            }, { headers: { Accept: "application/json" } });
            pendingKeysets.value = pendingKeysets.value.filter(({ purpose }) => purpose !== keyset.purpose);
        }
        keysetNotice.value = "Prepared signing keysets imported.";
    } catch (exception) {
        keysetError.value = message(exception);
    } finally {
        keysetPassword.value = "";
        importingKeysets.value = false;
    }
}

function submitCandidate(event) {
    const form = event.currentTarget;
    const archive = form.elements.archive.files[0];
    if (!archive || archive.size === 0 || archive.size > 16 * 1024 * 1024) {
        error.value = "Select a ZIP file up to 16 MiB.";
        return;
    }

    return run(async () => {
        const digest = await crypto.subtle.digest("SHA-256", await archive.arrayBuffer());
        const sha256 = Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, "0")).join("");
        const body = new FormData();
        body.append("archive", archive);
        body.append("sha256", sha256);
        body.append("size", String(archive.size));
        body.append("version", upload.version);
        body.append("changelog", upload.changelog);
        for (const field of Object.keys(minimums)) {
            if (upload.compatibility[field]) {
                body.append(`compatibility[${field}]`, upload.compatibility[field]);
            }
        }
        const fingerprint = JSON.stringify([sha256, upload.version, upload.changelog, upload.compatibility]);
        const { data } = await axios.post(props.candidateUrl, body, { headers: requestHeaders(uploadRetry, fingerprint) });
        form.reset();
        Object.assign(upload, { version: "", changelog: "", compatibility: {} });
        uploadRetry = {};
        notice.value = `Candidate ${data.version} uploaded for review.`;
        await load();
    });
}

function canReviewRelease(release) {
    return (props.approvalAvailable && release.status !== "withdrawn")
        || (props.stableApprovalDigest === release.sha256 && release.status === "candidate");
}

function selectRelease(release) {
    commandRelease.value = null;
    selected.value = release;
    Object.assign(approval, {
        action: release.status === "candidate" ? "publish" : "promote",
        channel: "stable",
        reason: props.stableApprovalDigest
            ? `Owner authorized Stable publication of Referrals Pro ${release.version} with SHA-256 ${release.sha256}.`
            : "",
        advisory: "",
        password: "",
    });
    approvalRetry = {};
}

function approve() {
    return run(async () => {
        const release = selected.value;
        const body = {
            action: approval.action, reason: approval.reason, expected_revision: release.revision,
            ...(approval.action !== "withdraw" ? { channel: approval.channel } : {}),
            ...(approval.action === "emergency_publish" ? { advisory_ref: approval.advisory } : {}),
        };
        try {
            await axios.post(release.action_url, { ...body, password: approval.password }, {
                headers: requestHeaders(approvalRetry, JSON.stringify([release.id, body])),
            });
            selected.value = null;
            notice.value = `Release action recorded for ${release.version}.`;
            await load();
        } finally {
            approval.password = "";
        }
    });
}

function chooseCommand(release, kind) {
    selected.value = null;
    commandRelease.value = release;
    Object.assign(command, { kind, sites: "", reason: "", password: "", schemaEvidence: "" });
    commandRetry = {};
}

function queueCommand() {
    const ids = command.sites.trim().toLowerCase().split(/\s+/).sort();
    if (ids.length > 100 || new Set(ids).size !== ids.length
        || ids.some((id) => !/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(id))) {
        error.value = "Enter one to 100 different website IDs, one per line.";
        return;
    }
    return run(async () => {
        const input = {
            ...(command.kind === "rollback" ? { schema_evidence_id: command.schemaEvidence.trim() } : { mode: "force" }),
            release_id: commandRelease.value.id,
            targets: ids.map((site_id) => ({ site_id, product_id: "foomake-referrals" })),
            reason: command.reason,
        };
        const url = command.kind === "rollback" ? props.rollbackUrl : props.forceUpdatesUrl;
        try {
            const { data } = await axios.post(url, { ...input, password: command.password }, {
                headers: requestHeaders(commandRetry, JSON.stringify(input)),
            });
            batch.value = data;
            batchId.value = data.id;
            commandRelease.value = null;
            notice.value = "Release command queued for eligible installations.";
        } finally {
            command.password = "";
        }
    });
}

function refreshBatch(id = batch.value?.id) {
    return run(async () => {
        const { data } = await axios.get(`${props.forceUpdatesUrl}/${encodeURIComponent(id)}`);
        batch.value = data;
        batchId.value = data.id;
    });
}

onMounted(() => run(() => load()));
</script>

<template>
    <section class="min-w-0 self-start space-y-4 rounded-xl border border-slate-200 bg-white p-5">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="font-semibold">Releases</h2>
                <p class="text-sm text-slate-600">Foomake Referrals Pro</p>
            </div>
            <button type="button" :disabled="busy" class="text-sm font-semibold text-blue-700 underline" @click="run(() => load())">Refresh releases</button>
        </div>
        <div v-if="pendingKeysets.length || keysetNotice" id="publisher-trust"
            class="scroll-mt-24 space-y-3 rounded-lg border border-slate-200 p-3">
            <h3 class="font-semibold">Prepared signing keysets</h3>
            <p v-if="keysetNotice" role="status" class="text-sm text-emerald-900">{{ keysetNotice }}</p>
            <form v-if="pendingKeysets.length" class="space-y-3" @submit.prevent="approveKeysets">
                <ul class="space-y-1 text-sm">
                    <li v-for="keyset in pendingKeysets" :key="keyset.purpose">
                        {{ keysetLabels[keyset.purpose] }} · Revision {{ keyset.revision }}
                    </li>
                </ul>
                <p v-if="keysetError" role="alert" class="text-sm text-red-800">{{ keysetError }}</p>
                <label class="block text-sm">Confirm your Foomake password
                    <input v-model="keysetPassword" name="password" type="password" autocomplete="current-password"
                        :class="formInput" :disabled="importingKeysets" required>
                </label>
                <button :class="button" :disabled="importingKeysets" type="submit">Approve keyset imports</button>
            </form>
        </div>
        <p v-if="error" role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-800">{{ error }}</p>
        <p v-if="notice" role="status" class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900">{{ notice }}</p>
        <p v-if="!busy && releases.length === 0 && !error" class="text-sm text-slate-600">No release candidates yet.</p>
        <p v-if="!approvalAvailable && !stableApprovalDigest" class="text-sm text-slate-600">Release approval is disabled in this environment.</p>

        <ul v-if="releases.length" class="space-y-2">
            <li v-for="release in releases" :key="release.id" class="space-y-2 rounded-lg border border-slate-200 p-3 text-sm">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="font-semibold">Version {{ release.version }}</h3>
                    <span class="rounded-full bg-slate-100 px-2 py-1 font-medium capitalize text-slate-700">{{ release.status }}</span>
                </div>
                <p v-if="release.channels.length" class="text-slate-700">{{ release.channels.map((channel) => channels[channel]).join(", ") }}</p>
                <p class="whitespace-pre-wrap break-words">{{ release.changelog }}</p>
                <dl class="space-y-1 text-slate-700">
                    <div v-for="[field, label] of Object.entries(minimums).filter(([field]) => release.compatibility[field])"
                        :key="field" class="flex justify-between gap-2">
                        <dt>{{ label }} minimum</dt><dd>{{ release.compatibility[field] }}</dd>
                    </div>
                    <div><dt>SHA-256</dt><dd class="break-all font-mono text-xs">{{ release.sha256 }}</dd></div>
                </dl>
                <p v-if="release.workflow_run">
                    <a :href="release.workflow_run" class="text-blue-700 underline">GitHub Actions run</a>
                    <span class="ml-2 break-all font-mono text-xs">{{ release.commit }}</span>
                </p>
                <p v-else class="text-slate-600">Manual upload</p>
                <button v-if="canReviewRelease(release)" type="button" :disabled="busy"
                    class="font-semibold text-blue-700 underline" @click="selectRelease(release)">Review release {{ release.version }}</button>
                <button v-if="forceUpdatesAvailable && release.status === 'published' && release.channels.length"
                    type="button" :disabled="busy" class="ml-3 font-semibold text-blue-700 underline"
                    @click="chooseCommand(release, 'update')">Force update to {{ release.version }}</button>
                <button v-if="forceUpdatesAvailable && release.status === 'published'" type="button" :disabled="busy"
                    class="ml-3 font-semibold text-blue-700 underline" @click="chooseCommand(release, 'rollback')">Roll back to {{ release.version }}</button>
            </li>
        </ul>
        <button v-if="cursor" type="button" :disabled="busy" class="text-sm font-semibold text-blue-700 underline"
            @click="run(() => load(cursor))">Load more releases</button>

        <form v-if="selected" class="space-y-3 rounded-lg border border-slate-200 p-3" @submit.prevent="approve">
            <h3 class="font-semibold">Release action for {{ selected.version }}</h3>
            <p v-if="stableApprovalDigest" class="text-sm">Publish this approved release to Stable.</p>
            <label v-else class="block text-sm">Action
                <select v-model="approval.action" :class="formInput">
                    <template v-if="selected.status === 'candidate'">
                        <option value="publish">Publish</option>
                        <option value="emergency_publish">Publish security release</option>
                    </template>
                    <template v-else>
                        <option value="promote">Promote to channel</option>
                        <option value="withdraw">Withdraw from all channels</option>
                    </template>
                </select>
            </label>
            <label v-if="!stableApprovalDigest && approval.action !== 'withdraw'" class="block text-sm">Channel
                <select v-model="approval.channel" :class="formInput">
                    <option v-for="[value, label] of Object.entries(channels)" :key="value" :value="value">{{ label }}</option>
                </select>
            </label>
            <label v-if="approval.action === 'emergency_publish'" class="block text-sm">Security advisory reference
                <input v-model="approval.advisory" required maxlength="255" :class="formInput">
            </label>
            <label class="block text-sm">Reason
                <textarea v-model="approval.reason" required maxlength="4000" :class="formInput" />
            </label>
            <label class="block text-sm">Confirm your password
                <input v-model="approval.password" type="password" autocomplete="current-password" required :class="formInput">
            </label>
            <div class="flex flex-wrap gap-3">
                <button type="submit" :disabled="busy" :class="button">Confirm release action</button>
                <button type="button" :disabled="busy" class="text-sm underline" @click="selected = null">Cancel</button>
            </div>
        </form>

        <form v-if="commandRelease" class="space-y-3 rounded-lg border border-slate-200 p-3" @submit.prevent="queueCommand">
            <h3 class="font-semibold">{{ command.kind === "rollback" ? "Roll back" : "Force update" }} to {{ commandRelease.version }}</h3>
            <p class="text-sm text-slate-600">Eligible websites may update outside their maintenance window.</p>
            <label class="block text-sm">Website IDs, one per line
                <textarea v-model="command.sites" required maxlength="3800" :class="formInput" />
            </label>
            <label v-if="command.kind === 'rollback'" class="block text-sm">Reviewed schema evidence ID
                <input v-model="command.schemaEvidence" required maxlength="128" :class="formInput">
            </label>
            <label class="block text-sm">Reason
                <textarea v-model="command.reason" required maxlength="4000" :class="formInput" />
            </label>
            <label class="block text-sm">Confirm your password
                <input v-model="command.password" type="password" autocomplete="current-password" required :class="formInput">
            </label>
            <div class="flex flex-wrap gap-3">
                <button type="submit" :disabled="busy" :class="button">{{ command.kind === "rollback" ? "Queue rollback" : "Queue forced update" }}</button>
                <button type="button" :disabled="busy" class="text-sm underline" @click="commandRelease = null">Cancel</button>
            </div>
        </form>
        <section v-if="batch" class="space-y-2 rounded-lg border border-slate-200 p-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="font-semibold">Update results</h3>
                <button type="button" :disabled="busy" class="text-sm text-blue-700 underline" @click="refreshBatch()">Refresh results</button>
            </div>
            <p class="break-all text-sm text-slate-600">Batch {{ batch.id }}</p>
            <ul class="divide-y divide-slate-100">
                <li v-for="result in batch.outcomes" :key="result.target.site_id" class="space-y-1 py-2 text-sm">
                    <p class="break-all">{{ result.target.site_id }}</p>
                    <p class="capitalize text-slate-700">{{ result.state }}<span v-if="result.installed_version"> · {{ result.installed_version }}</span></p>
                </li>
            </ul>
        </section>
        <form v-if="forceUpdatesAvailable" class="flex flex-wrap items-end gap-3" @submit.prevent="refreshBatch(batchId)">
            <label class="text-sm">Previous update batch ID
                <input v-model.trim="batchId" required maxlength="36" pattern="[0-9a-fA-F-]{36}" :class="formInput">
            </label>
            <button type="submit" :disabled="busy" class="py-2 text-sm font-semibold text-blue-700 underline">View results</button>
        </form>

        <form class="space-y-3 border-t border-slate-200 pt-4" @submit.prevent="submitCandidate">
            <h3 class="font-semibold">Upload ZIP candidate</h3>
            <p class="text-sm text-slate-600">The ZIP stays private until an administrator approves publication.</p>
            <label class="block text-sm">Plugin archive
                <input name="archive" type="file" accept=".zip,application/zip" required :class="formInput">
            </label>
            <label class="block text-sm">Plugin version
                <input v-model="upload.version" required maxlength="32" pattern="[0-9]+(\.[0-9]+){1,3}" :class="formInput">
            </label>
            <div class="grid gap-2 sm:grid-cols-2">
                <label v-for="[field, label] of Object.entries(minimums)" :key="field" class="block text-sm">
                    {{ label }} minimum<span v-if="field === 'iq'"> (root-enabled ZIPs)</span>
                    <input v-model="upload.compatibility[field]" :required="field !== 'iq'" maxlength="32"
                        pattern="[0-9]+(\.[0-9]+){1,3}" :class="formInput">
                </label>
            </div>
            <label class="block text-sm">Changelog
                <textarea v-model="upload.changelog" required maxlength="4000" :class="formInput" />
            </label>
            <button type="submit" :disabled="busy" :class="button">Upload private candidate</button>
        </form>
    </section>
</template>
