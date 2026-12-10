<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import { formatDate } from '@/composables/useFormatDate';
import { formatMoney } from '@/composables/useFormatMoney';
import { useInky } from '@/composables/useInky';
import { isMoney } from '@/lib/inky';
import type { TableColumn, TableFigure } from '@/lib/inky';
import type { Currency, InvoiceStatus } from '@/types';

const props = defineProps<{
    figure: TableFigure;
}>();

const { closeIfCovering } = useInky();

const STATUSES: InvoiceStatus[] = [
    'draft',
    'sent',
    'accepted',
    'partially_paid',
    'paid',
    'void',
];

type Cell = TableFigure['rows'][number]['cells'][string] | undefined;

/**
 * The panel is never wider than 420px, and a phone's is 375: four columns
 * leave the name five letters. So rows are laid out the way the dashboard's
 * Overdue Invoices list is, not as a grid: the name that identifies the row
 * on the left (the first text column), the figure that matters on the right
 * (the first money column, under its label), and whatever else the table has
 * on a quiet line beneath, each with its own label.
 *
 * The name is what the row is for, so it is never cut to fit: it takes the
 * width the figure leaves and wraps onto as many lines as it needs.
 */
const lead = computed<TableColumn | null>(
    () =>
        props.figure.columns.find((column) => column.kind === 'text') ??
        props.figure.columns[0] ??
        null,
);

const primary = computed<TableColumn | null>(
    () =>
        props.figure.columns.find(
            (column) => column.kind === 'money' && column !== lead.value,
        ) ?? null,
);

const meta = computed(() =>
    props.figure.columns.filter(
        (column) => column !== lead.value && column !== primary.value,
    ),
);

/** Only a path inside the app is a link; anything else would leave it. */
function isAppPath(href: string | null): href is string {
    return typeof href === 'string' && /^\/(?!\/)/.test(href);
}

function isEmpty(cell: Cell): boolean {
    return cell === null || cell === undefined || cell === '';
}

function display(column: TableColumn, cell: Cell): string {
    if (isEmpty(cell)) {
        return '–';
    }

    if (isMoney(cell)) {
        return formatMoney(cell.amount, cell.currency as Currency);
    }

    const text = String(cell);

    if (column.kind === 'date') {
        // "2026-03-15" alone is read as midnight UTC, which is the day before
        // in the Americas; with a time it is read as the local day it names.
        if (/^\d{4}-\d{2}-\d{2}$/.test(text)) {
            return formatDate(`${text}T00:00:00`);
        }

        return Number.isNaN(Date.parse(text)) ? text : formatDate(text);
    }

    return text;
}

function statusOf(column: TableColumn, cell: Cell): InvoiceStatus | null {
    return column.kind === 'status' &&
        typeof cell === 'string' &&
        STATUSES.includes(cell as InvoiceStatus)
        ? (cell as InvoiceStatus)
        : null;
}
</script>

<template>
    <ul v-if="lead" class="-mx-2 divide-y divide-border">
        <li
            v-for="(row, rowIndex) in figure.rows"
            :key="rowIndex"
            class="relative flex items-start justify-between gap-3 rounded px-2 py-2.5"
            :class="isAppPath(row.href) ? 'hover:bg-muted' : ''"
            data-figure-row
        >
            <div class="min-w-0 flex-1">
                <div
                    class="text-sm font-medium break-words text-foreground"
                    data-figure-name
                >
                    <span class="sr-only">{{ lead.label }}: </span>
                    <!--
                        One link per row, stretched over it, rather than a
                        link in every cell: a screen reader announces the row
                        once.
                    -->
                    <Link
                        v-if="isAppPath(row.href)"
                        :href="row.href"
                        class="after:absolute after:inset-0 after:content-[''] focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
                        @click="closeIfCovering"
                    >
                        {{ display(lead, row.cells[lead.key]) }}
                    </Link>
                    <template v-else>{{
                        display(lead, row.cells[lead.key])
                    }}</template>
                </div>

                <div
                    class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground"
                >
                    <template v-for="column in meta" :key="column.key">
                        <template v-if="!isEmpty(row.cells[column.key])">
                            <StatusBadge
                                v-if="statusOf(column, row.cells[column.key])"
                                :status="
                                    statusOf(column, row.cells[column.key])!
                                "
                            />
                            <span v-else class="min-w-0 break-words">
                                {{ column.label }}
                                <span class="text-foreground tabular-nums">{{
                                    display(column, row.cells[column.key])
                                }}</span>
                            </span>
                        </template>
                    </template>
                </div>
            </div>

            <div
                v-if="primary && !isEmpty(row.cells[primary.key])"
                class="shrink-0 text-right whitespace-nowrap"
            >
                <div class="text-sm font-medium text-foreground tabular-nums">
                    {{ display(primary, row.cells[primary.key]) }}
                </div>
                <div class="text-xs text-muted-foreground">
                    {{ primary.label }}
                </div>
            </div>
        </li>
        <li
            v-if="figure.rows.length === 0"
            class="px-2 py-4 text-center text-sm text-muted-foreground"
        >
            Nothing to show.
        </li>
    </ul>
</template>
