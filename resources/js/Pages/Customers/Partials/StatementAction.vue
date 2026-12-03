<script setup lang="ts">
import { Download, FileText } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { Button } from '@/Components/ui/button';
import {
    Dialog,
    DialogBody,
    DialogFooter,
    DialogHeader,
} from '@/Components/ui/dialog';
import { Field } from '@/Components/ui/field';
import { Input } from '@/Components/ui/input';
import { Select } from '@/Components/ui/select';
import { statement as statementRoute } from '@/routes/customers';
import type { Currency, CustomerStatementOptions, DateRange } from '@/types';

/**
 * The customer page's "Statement" button and the dialog it opens: a period
 * and, for a customer billed in several, a currency, then a PDF download.
 *
 * The periods come from the server, which knows the organization's financial
 * year and what today is there; the dialog only picks between them.
 */
const props = defineProps<{
    customerId: number;
    options: CustomerStatementOptions;
}>();

const open = ref(false);
const from = ref(props.options.periods.this_year.from);
const to = ref(props.options.periods.this_year.to);
const currency = ref<Currency>(props.options.currencies[0]);

const presets: {
    key: keyof CustomerStatementOptions['periods'];
    label: string;
}[] = [
    { key: 'this_year', label: 'This financial year' },
    { key: 'last_year', label: 'Last financial year' },
];

function choose(period: DateRange) {
    from.value = period.from;
    to.value = period.to;
}

function isChosen(period: DateRange): boolean {
    return from.value === period.from && to.value === period.to;
}

function openDialog() {
    choose(props.options.periods.this_year);
    currency.value = props.options.currencies[0];
    open.value = true;
}

/** `YYYY-MM-DD` strings compare correctly as text. */
const rangeError = computed(() => {
    if (!from.value || !to.value) {
        return 'Choose both dates.';
    }

    return to.value < from.value
        ? 'The end date must be on or after the start date.'
        : null;
});

const downloadUrl = computed(() =>
    statementRoute.url(props.customerId, {
        query: { from: from.value, to: to.value, currency: currency.value },
    }),
);
</script>

<template>
    <div>
        <button
            type="button"
            class="inline-flex cursor-pointer items-center gap-1.5 rounded-md bg-card px-4 py-2 text-sm font-medium text-soft-foreground shadow-sm ring-1 ring-input hover:bg-muted"
            @click="openDialog"
        >
            <FileText class="-ml-0.5 size-4" aria-hidden="true" />
            Statement
        </button>

        <Dialog
            :open="open"
            size="md"
            aria-labelledby="customer-statement-title"
            @close="open = false"
        >
            <DialogHeader
                title-id="customer-statement-title"
                title="Statement of account"
                description="Invoices and payments for a period, with the balance after each, as a PDF."
                @close="open = false"
            >
                <template #icon>
                    <FileText />
                </template>
            </DialogHeader>

            <DialogBody>
                <div
                    class="flex flex-wrap gap-2"
                    role="group"
                    aria-label="Period"
                >
                    <button
                        v-for="preset in presets"
                        :key="preset.key"
                        type="button"
                        class="cursor-pointer rounded-full border px-3 py-1 text-xs font-medium"
                        :class="
                            isChosen(options.periods[preset.key])
                                ? 'border-primary bg-primary-soft/50 text-primary'
                                : 'border-input bg-card text-soft-foreground hover:bg-muted'
                        "
                        :aria-pressed="isChosen(options.periods[preset.key])"
                        @click="choose(options.periods[preset.key])"
                    >
                        {{ preset.label }}
                    </button>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <Field label="From" v-slot="{ id }">
                        <Input
                            :id="id"
                            v-model="from"
                            type="date"
                            name="from"
                            required
                        />
                    </Field>
                    <Field
                        label="To"
                        :error="rangeError ?? undefined"
                        v-slot="{ id, describedBy, invalid }"
                    >
                        <Input
                            :id="id"
                            v-model="to"
                            type="date"
                            name="to"
                            required
                            :aria-describedby="describedBy"
                            :aria-invalid="invalid || undefined"
                        />
                    </Field>
                </div>

                <!-- One statement is one currency; asked only when there is
                     a choice to make. -->
                <Field
                    v-if="options.currencies.length > 1"
                    label="Currency"
                    hint="Amounts in different currencies are never added together, so each has its own statement."
                    v-slot="{ id, describedBy }"
                >
                    <Select
                        :id="id"
                        v-model="currency"
                        name="currency"
                        :aria-describedby="describedBy"
                    >
                        <option
                            v-for="code in options.currencies"
                            :key="code"
                            :value="code"
                        >
                            {{ code }}
                        </option>
                    </Select>
                </Field>
            </DialogBody>

            <DialogFooter>
                <template #meta>
                    Opening balance, every invoice and payment, closing balance.
                </template>
                <Button variant="outline" @click="open = false">Cancel</Button>
                <!-- A plain link, not an Inertia visit: the answer is a file. -->
                <Button
                    v-if="!rangeError"
                    as="a"
                    :href="downloadUrl"
                    download
                    @click="open = false"
                >
                    <Download />
                    Download PDF
                </Button>
                <Button v-else disabled>
                    <Download />
                    Download PDF
                </Button>
            </DialogFooter>
        </Dialog>
    </div>
</template>
