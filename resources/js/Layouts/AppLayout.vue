<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import NavigationMenu from './NavigationMenu.vue';
import FlashMessages from '@/Components/FlashMessages.vue';
import InkyPanel from '@/Components/Inky/InkyPanel.vue';
import NetworkErrorNotice from '@/Components/NetworkErrorNotice.vue';
import { useInky } from '@/composables/useInky';

defineProps<{
    title?: string;
    /** For pages with their own bar along the bottom (the invoice form). */
    hideTabBar?: boolean;
}>();

const page = usePage();

/** Inky is on for this organization and has a key to answer with. */
const inkyAvailable = computed(
    () =>
        (page.props.auth as { currentTeam?: { ai?: boolean } | null })
            ?.currentTeam?.ai === true,
);

const { state: inky } = useInky();
</script>

<template>
    <div
        class="min-h-screen bg-canvas transition-[padding] duration-200 ease-out motion-reduce:transition-none"
        :class="{ 'xl:pr-105': inkyAvailable && inky.open }"
    >
        <Head :title="title" />
        <a
            href="#main-content"
            class="sr-only focus:not-sr-only focus:absolute focus:z-50 focus:m-2 focus:rounded-md focus:bg-primary focus:px-4 focus:py-2 focus:text-primary-foreground"
        >
            Skip to content
        </a>
        <NavigationMenu :hide-tab-bar="hideTabBar" />

        <!-- Page Heading -->
        <header v-if="$slots.header" class="bg-card shadow">
            <div
                class="mx-auto flex min-h-17 w-full max-w-7xl items-center px-4 py-4 sm:px-6 lg:px-8"
            >
                <div class="w-full">
                    <slot name="header" />
                </div>
            </div>
        </header>

        <!-- Page Content -->
        <!-- Below md, room at the foot for the fixed tab bar, so the last row
             and the pagination can scroll clear of it. -->
        <main
            id="main-content"
            :class="{ 'pb-(--tab-bar-height) md:pb-0': !hideTabBar }"
        >
            <div class="mx-auto max-w-7xl py-6 sm:px-6 lg:px-8">
                <FlashMessages />
                <slot />
            </div>
        </main>

        <NetworkErrorNotice />

        <!--
            Where there is room (xl and up) the open panel takes its 420px from
            the page, via the padding on the root, rather than lying over it,
            so what the person is asking about stays in view. Narrower, it
            overlays without dimming.
        -->
        <InkyPanel v-if="inkyAvailable" />
    </div>
</template>
