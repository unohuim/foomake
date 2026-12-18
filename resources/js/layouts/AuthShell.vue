<script setup>
import { computed } from "vue";

import DesktopSidebar from "../components/DesktopSidebar.vue";
import MobileBottomNav from "../components/MobileBottomNav.vue";
import shellLogoSrc from "../../img/foomake_logo_square_white.png";

const props = defineProps({
    title: {
        type: String,
        required: true,
    },
    showHeader: {
        type: Boolean,
        default: true,
    },
    shell: {
        type: Object,
        required: true,
    },
});

const shellPayload = computed(() => ({
    ...props.shell,
    logo: {
        ...props.shell.logo,
        src: props.shell.logo.src ?? shellLogoSrc,
    },
}));
</script>

<template>
    <div class="flex h-screen overflow-hidden bg-gray-100 font-sans text-slate-950 antialiased md:flex">
        <DesktopSidebar :shell="shellPayload" />
        <MobileBottomNav :shell="shellPayload" />

        <div class="flex min-h-0 min-w-0 flex-1 flex-col">
            <header v-if="showHeader" class="bg-[#001f3f]">
                <div class="mx-auto max-w-7xl px-4 pb-3 pt-7 sm:px-6 lg:px-8">
                    <h1 class="text-2xl font-semibold leading-tight text-blue-100">
                        {{ title }}
                    </h1>
                </div>
            </header>

            <div v-if="shell.verificationNotice" class="flex flex-wrap items-center gap-2 border-b border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-950">
                <span>{{ shell.verificationNotice.message }}</span>
                <a :href="shell.verificationNotice.url" class="font-semibold underline">Verify email</a>
                <form :action="shell.verificationNotice.dismissUrl" method="POST" class="ml-auto">
                    <input type="hidden" name="_method" value="DELETE">
                    <input type="hidden" name="_token" :value="shell.verificationNotice.csrfToken">
                    <button type="submit" class="font-semibold underline">Dismiss</button>
                </form>
            </div>

            <main class="min-h-0 flex-1 overflow-hidden pb-20 md:pb-0">
                <slot />
            </main>
        </div>
    </div>
</template>
