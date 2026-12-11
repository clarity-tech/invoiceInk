<script setup lang="ts">
import { computed } from 'vue';
import InkyMark from './InkyMark.vue';
import { useInky } from '@/composables/useInky';

/**
 * The way in. `nav` is the button in the top bar, `floating` the round one
 * phones get above the tab bar. Both toggle the one panel, which lives in
 * AppLayout, so neither needs to know where it is.
 */
defineProps<{
    variant: 'nav' | 'floating';
}>();

const { state, toggle } = useInky();

// "⌘J" on a Mac, "Ctrl J" elsewhere: say the one that works.
const shortcut = computed(() =>
    typeof navigator !== 'undefined' &&
    /Mac|iPhone|iPad/.test(navigator.platform)
        ? '⌘J'
        : 'Ctrl J',
);
</script>

<template>
    <button
        v-if="variant === 'nav'"
        type="button"
        data-inky-launcher
        class="group hidden h-9 shrink-0 items-center gap-2 rounded-full border border-primary/25 bg-primary-soft/40 px-2.5 text-sm font-medium text-primary-soft-foreground transition-colors hover:bg-primary-soft focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none aria-expanded:bg-primary-soft md:inline-flex lg:px-3"
        aria-label="Ask Inky"
        aria-controls="inky-panel"
        aria-haspopup="dialog"
        aria-keyshortcuts="Control+J Meta+J"
        :aria-expanded="state.open"
        :title="`Ask Inky (${shortcut})`"
        @click="toggle"
    >
        <InkyMark
            class="size-5 text-primary transition-transform duration-300 motion-safe:group-hover:scale-110 motion-safe:group-hover:-rotate-6"
        />
        <span class="hidden lg:inline">Ask Inky</span>
        <kbd
            class="hidden rounded border border-primary/20 bg-card/70 px-1 font-sans text-[10px] leading-4 font-medium text-primary-soft-foreground/80 xl:inline"
            aria-hidden="true"
        >
            {{ shortcut }}
        </kbd>
    </button>

    <button
        v-else-if="!state.open"
        type="button"
        data-inky-launcher
        class="flex size-12 items-center justify-center rounded-full bg-primary text-primary-foreground shadow-lg ring-1 ring-black/5 transition hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none motion-safe:active:scale-95"
        aria-label="Ask Inky"
        aria-controls="inky-panel"
        aria-haspopup="dialog"
        :aria-expanded="state.open"
        @click="toggle"
    >
        <InkyMark
            class="size-6 text-primary-foreground [--inky-spark:var(--primary)]"
        />
    </button>
</template>
