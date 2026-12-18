<script setup lang="ts">
import { formatMoney } from '@/composables/useFormatMoney';
import { isMoney } from '@/lib/inky';
import type { StatFigure, StatTone } from '@/lib/inky';
import type { Currency } from '@/types';

defineProps<{
    figure: StatFigure;
}>();

// The same colours the dashboard's tiles use: the number carries the meaning.
const TONES: Record<StatTone, string> = {
    default: 'text-foreground',
    good: 'text-success',
    bad: 'text-destructive',
    warn: 'text-warning',
};

function show(value: StatFigure['stats'][number]['value']): string {
    return isMoney(value)
        ? formatMoney(value.amount, value.currency as Currency)
        : String(value);
}
</script>

<template>
    <dl
        class="grid gap-x-4 gap-y-3"
        :class="figure.stats.length === 1 ? 'grid-cols-1' : 'grid-cols-2'"
    >
        <div v-for="stat in figure.stats" :key="stat.label" class="min-w-0">
            <dt class="truncate text-xs font-medium text-muted-foreground">
                {{ stat.label }}
            </dt>
            <dd
                class="mt-0.5 text-lg leading-tight font-semibold tabular-nums"
                :class="TONES[stat.tone] ?? TONES.default"
            >
                {{ show(stat.value) }}
            </dd>
            <dd v-if="stat.hint" class="mt-0.5 text-xs text-muted-foreground">
                {{ stat.hint }}
            </dd>
        </div>
    </dl>
</template>
