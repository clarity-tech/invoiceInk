<script setup lang="ts">
import { computed } from 'vue';
import { currencySymbol, formatMoney } from '@/composables/useFormatMoney';
import type { BarsFigure } from '@/lib/inky';
import type { Currency } from '@/types';

const props = defineProps<{
    figure: BarsFigure;
}>();

// The dashboard's trend chart, kept in step with it: first series
// bg-chart-1, second bg-chart-2, dashed gridlines, one shared axis.
const COLORS = ['bg-chart-1', 'bg-chart-2'];

const currency = computed(() => props.figure.currency as Currency);
const series = computed(() => props.figure.series.slice(0, 2));

function valueOf(point: BarsFigure['points'][number], key: string): number {
    return point.values[key] ?? 0;
}

/**
 * Scaled to the largest value in any series, as the dashboard does: the bars
 * share an axis, so sizing one series against its own maximum would make the
 * two incomparable.
 */
const peak = computed(() =>
    Math.max(
        0,
        ...props.figure.points.flatMap((point) =>
            series.value.map((s) => valueOf(point, s.key)),
        ),
    ),
);

const isEmpty = computed(() => peak.value === 0);
const ticks = computed(() => [peak.value, peak.value / 2, 0]);

function barHeight(value: number): string {
    if (peak.value === 0) {
        return '0%';
    }

    // A non-zero amount always gets a sliver, so "small" never looks like "none".
    const pct = (value / peak.value) * 100;

    return `${value > 0 ? Math.max(pct, 1.5) : 0}%`;
}

/** Amounts are in minor units, except where a currency has none. */
function major(amount: number): number {
    return currency.value === 'JPY' ? amount : amount / 100;
}

/**
 * Axis labels and the figures under the bars, where a full amount would not
 * fit. Close to the dashboard's, but a trailing ".0" and the decimals past a
 * hundred are dropped: the groups here are narrower, and "310.0k" is wider
 * than "310k" for nothing.
 */
function compact(amount: number): string {
    const value = major(amount);
    const abs = Math.abs(value);
    const symbol = currencySymbol(currency.value);

    function trim(n: number): string {
        return (n >= 99.95 ? n.toFixed(0) : n.toFixed(1)).replace(/\.0$/, '');
    }

    if (abs >= 1_000_000) {
        return `${symbol}${trim(value / 1_000_000)}M`;
    }

    if (abs >= 1_000) {
        return `${symbol}${trim(value / 1_000)}k`;
    }

    return `${symbol}${Math.round(value)}`;
}

/**
 * Under each group, its label and what each series reached, so no amount
 * waits on a hover. A long run of groups has no room for every number: it
 * keeps the first series and every second group, so none collide.
 */
const crowded = computed(() => props.figure.points.length > 8);

function showAmounts(index: number): boolean {
    return !crowded.value || index % 2 === 0;
}

function amountSeries() {
    return crowded.value ? series.value.slice(0, 1) : series.value;
}

function describe(point: BarsFigure['points'][number], key: string): string {
    const label = series.value.find((s) => s.key === key)?.label ?? key;

    return `${point.label} ${label}: ${formatMoney(valueOf(point, key), currency.value)}`;
}
</script>

<template>
    <div>
        <p
            v-if="isEmpty"
            class="py-6 text-center text-sm text-muted-foreground"
        >
            Nothing to plot for this period.
        </p>

        <div v-else class="flex gap-2" aria-hidden="true">
            <!-- Y axis -->
            <div
                class="flex h-32 flex-col justify-between py-0.5 text-right text-[11px] text-faint-foreground tabular-nums"
            >
                <span v-for="tick in ticks" :key="tick">{{
                    compact(tick)
                }}</span>
            </div>

            <div class="relative min-w-0 flex-1">
                <!-- Gridlines, aligned with the axis labels. -->
                <div
                    class="pointer-events-none absolute inset-x-0 top-0 flex h-32 flex-col justify-between"
                >
                    <div
                        v-for="tick in ticks"
                        :key="tick"
                        class="border-t border-dashed border-border"
                    />
                </div>

                <div class="relative flex h-32 items-end gap-1.5">
                    <div
                        v-for="point in figure.points"
                        :key="point.label"
                        class="flex h-full min-w-0 flex-1 items-end justify-center gap-0.5"
                    >
                        <div
                            v-for="(s, index) in series"
                            :key="s.key"
                            class="w-1/2 max-w-6 rounded-t transition-[height] duration-500 ease-out motion-reduce:transition-none"
                            :class="COLORS[index]"
                            :style="{
                                height: barHeight(valueOf(point, s.key)),
                            }"
                            :title="describe(point, s.key)"
                        />
                    </div>
                </div>

                <div class="mt-1 flex gap-1.5">
                    <div
                        v-for="(point, index) in figure.points"
                        :key="point.label"
                        class="min-w-0 flex-1 text-center"
                    >
                        <div class="truncate text-xs text-muted-foreground">
                            {{ point.short }}
                        </div>
                        <template v-if="showAmounts(index)">
                            <div
                                v-for="s in amountSeries()"
                                :key="s.key"
                                class="flex items-center justify-center gap-0.5 text-[10px] text-faint-foreground tabular-nums"
                            >
                                <span
                                    v-if="series.length > 1"
                                    class="size-1 shrink-0 rounded-full"
                                    :class="COLORS[series.indexOf(s)]"
                                />
                                <span class="truncate">{{
                                    compact(valueOf(point, s.key))
                                }}</span>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </div>

        <div
            v-if="!isEmpty"
            class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground"
            aria-hidden="true"
        >
            <span
                v-for="(s, index) in series"
                :key="s.key"
                class="flex min-w-0 items-center gap-1"
            >
                <span
                    class="inline-block size-3 shrink-0 rounded"
                    :class="COLORS[index]"
                />
                <span class="truncate">{{ s.label }}</span>
            </span>
        </div>

        <!-- The chart is a picture; this is what a screen reader gets. -->
        <ul class="sr-only">
            <template v-for="point in figure.points" :key="point.label">
                <li v-for="s in series" :key="s.key">
                    {{ describe(point, s.key) }}
                </li>
            </template>
        </ul>
    </div>
</template>
