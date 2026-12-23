<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Download } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { Button } from '@/Components/ui/button';
import { Field } from '@/Components/ui/field';
import { Input } from '@/Components/ui/input';
import { Select } from '@/Components/ui/select';
import { formatDate } from '@/composables/useFormatDate';
import { formatMoney } from '@/composables/useFormatMoney';
import AppLayout from '@/Layouts/AppLayout.vue';
import { tax as taxReport } from '@/routes/reports';
import { download } from '@/routes/reports/tax';
import type { Currency } from '@/types';

interface CurrencyTotals {
    currency: Currency;
    invoiceCount: number;
    taxable: number;
    tax: number;
    components: { label: string; amount: number }[];
    tcs: number;
    tdsOnInvoices: number;
    tdsWithheld: number;
}

type FileKey = 'sales' | 'items' | 'payments';

const props = defineProps<{
    period: string;
    periods: { value: string; label: string }[];
    from: string;
    to: string;
    totals: CurrencyTotals[];
    counts: Record<FileKey, number>;
}>();

const page = usePage();
const errors = computed(
    () => (page.props.errors ?? {}) as Partial<Record<string, string>>,
);

const chosen = ref(props.period);
const from = ref(props.from);
const to = ref(props.to);

watch(
    () => [props.period, props.from, props.to],
    () => {
        chosen.value = props.period;
        from.value = props.from;
        to.value = props.to;
    },
);

const CUSTOM = 'custom';

function show(query: Record<string, string>): void {
    router.get(
        taxReport.url({ query }),
        {},
        { preserveState: true, preserveScroll: true },
    );
}

// A custom range is asked for by its button, once both dates are set.
function onPeriodChange(value: string | number | null | undefined): void {
    chosen.value = String(value);

    if (chosen.value !== CUSTOM) {
        show({ period: chosen.value });
    }
}

/** What the downloads ask for: the period on screen, not one being picked. */
const shown = computed((): Record<string, string> =>
    props.period === CUSTOM
        ? { period: CUSTOM, from: props.from, to: props.to }
        : { period: props.period },
);

const files: { key: FileKey; name: string; holds: string }[] = [
    {
        key: 'sales',
        name: 'Sales register',
        holds: 'One row per invoice, with its tax split, TCS and TDS',
    },
    {
        key: 'items',
        name: 'Invoice lines',
        holds: 'One row per line, with HSN/SAC and tax rate',
    },
    {
        key: 'payments',
        name: 'Payments',
        holds: 'One row per payment, with the TDS withheld',
    },
];

// The order a return lists them in, whatever order the rates come in.
const GST_ORDER = ['CGST', 'SGST', 'UTGST', 'IGST'];

function rank(label: string): number {
    return GST_ORDER.indexOf(label.split(' ')[0]);
}

function lines(total: CurrencyTotals) {
    const parts = [...total.components].sort(
        (a, b) => rank(a.label) - rank(b.label),
    );

    return [
        { label: 'Taxable value', amount: total.taxable },
        { label: 'Tax charged', amount: total.tax },
        ...parts.map((part) => ({ ...part, indent: true })),
        { label: 'TCS added', amount: total.tcs, hideZero: true },
        {
            label: 'TDS expected on these invoices',
            amount: total.tdsOnInvoices,
            hideZero: true,
        },
        {
            label: 'TDS withheld on payments',
            amount: total.tdsWithheld,
            hideZero: true,
        },
    ].filter((line) => !('hideZero' in line) || line.amount !== 0);
}
</script>

<template>
    <AppLayout title="Tax report">
        <template #header>
            <h2 class="text-xl leading-tight font-semibold text-foreground">
                Tax report
            </h2>
        </template>

        <div class="max-w-4xl space-y-6 px-4 py-4 sm:px-0">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <p class="text-base font-semibold text-foreground">
                    {{ formatDate(props.from) }} to {{ formatDate(props.to) }}
                </p>

                <div class="flex flex-wrap items-end gap-3">
                    <Field label="Period" v-slot="{ id }">
                        <Select
                            :id="id"
                            name="period"
                            :model-value="chosen"
                            @update:model-value="onPeriodChange"
                        >
                            <option
                                v-for="option in periods"
                                :key="option.value"
                                :value="option.value"
                            >
                                {{ option.label }}
                            </option>
                        </Select>
                    </Field>

                    <form
                        v-if="chosen === 'custom'"
                        class="flex flex-wrap items-end gap-3"
                        @submit.prevent="show({ period: 'custom', from, to })"
                    >
                        <Field
                            label="From"
                            :error="errors.from"
                            v-slot="{ id }"
                        >
                            <Input
                                :id="id"
                                v-model="from"
                                type="date"
                                name="from"
                                required
                            />
                        </Field>
                        <Field label="To" :error="errors.to" v-slot="{ id }">
                            <Input
                                :id="id"
                                v-model="to"
                                type="date"
                                name="to"
                                :min="from"
                                required
                            />
                        </Field>
                        <Button type="submit" variant="outline">Show</Button>
                    </form>
                </div>
            </div>

            <p
                v-if="totals.length === 0"
                class="rounded-lg border border-dashed border-input bg-card p-6 text-sm text-muted-foreground"
            >
                Nothing was billed or withheld in this period.
            </p>

            <div v-else class="grid gap-4 md:grid-cols-2">
                <section
                    v-for="total in totals"
                    :key="total.currency"
                    class="rounded-lg border border-border bg-card p-5 shadow-sm"
                    :aria-label="`${total.currency} totals`"
                >
                    <div class="flex items-baseline justify-between gap-3">
                        <h3 class="text-base font-semibold text-foreground">
                            {{ total.currency }}
                        </h3>
                        <span class="text-xs text-muted-foreground">
                            {{ total.invoiceCount }}
                            {{
                                total.invoiceCount === 1
                                    ? 'invoice'
                                    : 'invoices'
                            }}
                        </span>
                    </div>
                    <dl class="mt-3 divide-y divide-border text-sm">
                        <div
                            v-for="line in lines(total)"
                            :key="line.label"
                            class="flex justify-between gap-4 py-1.5"
                        >
                            <dt
                                :class="
                                    'indent' in line
                                        ? 'pl-4 text-muted-foreground'
                                        : 'text-soft-foreground'
                                "
                            >
                                {{ line.label }}
                            </dt>
                            <dd class="text-foreground tabular-nums">
                                {{ formatMoney(line.amount, total.currency) }}
                            </dd>
                        </div>
                    </dl>
                </section>
            </div>

            <section
                class="rounded-lg border border-border bg-card shadow-sm"
                aria-labelledby="tax-report-downloads"
            >
                <h3
                    id="tax-report-downloads"
                    class="border-b border-border px-5 py-3 text-base font-semibold text-foreground"
                >
                    Download for your accountant
                </h3>
                <ul class="divide-y divide-border">
                    <li
                        v-for="file in files"
                        :key="file.key"
                        class="flex items-center justify-between gap-3 px-5 py-3"
                        :data-file="file.key"
                    >
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-foreground">
                                {{ file.name }}
                            </p>
                            <p class="text-xs text-muted-foreground">
                                {{ file.holds }} · {{ counts[file.key] }}
                                {{ counts[file.key] === 1 ? 'row' : 'rows' }}
                            </p>
                        </div>
                        <!-- A plain link, not an Inertia visit: the answer is a file. -->
                        <Button
                            v-if="counts[file.key] > 0"
                            as="a"
                            variant="outline"
                            size="sm"
                            :href="download.url(file.key, { query: shown })"
                            download
                        >
                            <Download />
                            CSV
                        </Button>
                        <Button v-else variant="outline" size="sm" disabled>
                            <Download />
                            CSV
                        </Button>
                    </li>
                </ul>
            </section>

            <p class="text-xs text-muted-foreground">
                Drafts, voided invoices, estimates and anything in Trash are
                left out. Tax follows the invoice date and TDS withheld follows
                the payment date. This is a summary of what is recorded here,
                not a filed return.
            </p>
        </div>
    </AppLayout>
</template>
