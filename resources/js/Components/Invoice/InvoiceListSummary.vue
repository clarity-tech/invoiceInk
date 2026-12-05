<script setup lang="ts">
import { ChevronRight } from 'lucide-vue-next';
import { computed } from 'vue';
import { formatMoney } from '@/composables/useFormatMoney';
import { cn } from '@/lib/utils';
import type { Currency } from '@/types';

/** One currency's share of a figure: amount in minor units, and how many invoices. */
export interface SummaryAmount {
    currency: Currency;
    amount: number;
    count: number;
}

export interface InvoiceListSummaryData {
    outstanding: SummaryAmount[];
    overdue: SummaryAmount[];
    paid_this_month: SummaryAmount[];
}

export type SummaryFigure = 'outstanding' | 'overdue' | 'paid';

const props = defineProps<{
    summary: InvoiceListSummaryData;
    /** The figure the list is showing now, if any, to mark it. */
    current: SummaryFigure | null;
}>();

defineEmits<{ show: [figure: SummaryFigure] }>();

const figures = computed(() => [
    {
        key: 'outstanding' as const,
        label: 'Outstanding',
        empty: 'Nothing outstanding',
        rows: props.summary.outstanding,
        amountClass: 'text-foreground',
    },
    {
        key: 'overdue' as const,
        label: 'Overdue',
        empty: 'Nothing overdue',
        rows: props.summary.overdue,
        amountClass: 'text-destructive',
    },
    {
        key: 'paid' as const,
        label: 'Paid this month',
        empty: 'Nothing yet this month',
        rows: props.summary.paid_this_month,
        amountClass: 'text-success',
    },
]);

/** Counts can be added across currencies; amounts never are. */
function invoiceCount(rows: SummaryAmount[]): string {
    const count = rows.reduce((total, row) => total + row.count, 0);

    return `${count} ${count === 1 ? 'invoice' : 'invoices'}`;
}

// A row on a phone (figure left, amounts right) and a card from sm up, so
// the strip costs a phone as little height as it can above the list.
const cardClasses =
    'flex h-full w-full items-start justify-between gap-3 rounded-xl border border-border bg-card px-3 py-2 text-left shadow-sm sm:flex-col sm:justify-start sm:gap-1 sm:px-4 sm:py-3';
</script>

<template>
    <!--
        The whole organization, whatever the filters below say: it is the
        overview they drill into. Each figure opens the list on exactly the
        invoices it adds up.
    -->
    <section aria-labelledby="invoice-summary-heading">
        <h3 id="invoice-summary-heading" class="sr-only">
            Money owed and received
        </h3>
        <ul class="grid grid-cols-1 gap-2 sm:grid-cols-3 sm:gap-3">
            <li v-for="figure in figures" :key="figure.key">
                <button
                    v-if="figure.rows.length > 0"
                    type="button"
                    :data-figure="figure.key"
                    :aria-current="current === figure.key ? 'true' : undefined"
                    :class="
                        cn(
                            cardClasses,
                            'group cursor-pointer transition-colors hover:bg-muted/50 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                            current === figure.key
                                ? 'border-primary ring-1 ring-primary'
                                : '',
                        )
                    "
                    @click="$emit('show', figure.key)"
                >
                    <span class="flex flex-col gap-0.5">
                        <span
                            class="flex items-center gap-1 text-xs font-medium text-muted-foreground"
                        >
                            {{ figure.label }}
                            <ChevronRight
                                class="size-3.5 opacity-0 transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100"
                                aria-hidden="true"
                            />
                        </span>
                        <span class="text-xs text-faint-foreground">
                            {{ invoiceCount(figure.rows) }}
                        </span>
                    </span>
                    <!-- One line per currency, never one sum across them. -->
                    <span
                        class="flex flex-col items-end text-sm font-semibold tabular-nums sm:items-start sm:text-lg"
                        :class="figure.amountClass"
                    >
                        <span
                            v-for="row in figure.rows"
                            :key="row.currency"
                            class="whitespace-nowrap"
                        >
                            {{ formatMoney(row.amount, row.currency) }}
                        </span>
                    </span>
                    <span class="sr-only">, show these invoices</span>
                </button>
                <div v-else :data-figure="figure.key" :class="cardClasses">
                    <span class="text-xs font-medium text-muted-foreground">
                        {{ figure.label }}
                    </span>
                    <span class="text-sm text-faint-foreground">
                        {{ figure.empty }}
                    </span>
                </div>
            </li>
        </ul>
    </section>
</template>
