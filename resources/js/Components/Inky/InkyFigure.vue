<script setup lang="ts">
import InkyBarsFigure from './InkyBarsFigure.vue';
import InkyStatFigure from './InkyStatFigure.vue';
import InkyTableFigure from './InkyTableFigure.vue';
import type { Figure } from '@/lib/inky';

defineProps<{
    figure: Figure;
}>();
</script>

<template>
    <figure
        class="min-w-0 overflow-hidden rounded-xl border border-border bg-card p-3.5 shadow-sm"
        :data-figure="figure.kind"
    >
        <!-- A card like the dashboard's: bg-card on the panel's canvas, the
             title in the same small semibold, a note underneath for what the
             numbers leave out. -->
        <figcaption
            v-if="figure.title"
            class="mb-3 text-sm font-semibold text-foreground"
        >
            {{ figure.title }}
        </figcaption>

        <InkyStatFigure v-if="figure.kind === 'stat'" :figure="figure" />
        <InkyBarsFigure v-else-if="figure.kind === 'bars'" :figure="figure" />
        <InkyTableFigure v-else-if="figure.kind === 'table'" :figure="figure" />

        <p v-if="figure.note" class="mt-3 text-xs text-muted-foreground">
            {{ figure.note }}
        </p>
    </figure>
</template>
