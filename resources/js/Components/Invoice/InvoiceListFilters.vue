<script setup lang="ts">
import { computed } from 'vue';
import { Combobox, type ComboboxOption } from '@/Components/ui/combobox';
import { controlClasses } from '@/Components/ui/input';
import { Select } from '@/Components/ui/select';
import { cn } from '@/lib/utils';

/** What the bar holds. Empty strings are "any", as a native select has them. */
export interface InvoiceListFilterState {
    customer: number | null;
    period: string;
    from: string;
    to: string;
    currency: string;
    overdue: boolean;
    outstanding: boolean;
    /** "this_month", or "" for no payment filter. */
    paid: string;
}

export interface InvoiceListFilterOptions {
    customers: { id: number; name: string; archived: boolean }[];
    periods: { value: string; label: string }[];
    currencies: string[];
}

const props = defineProps<{
    modelValue: InvoiceListFilterState;
    options: InvoiceListFilterOptions;
}>();

const emit = defineEmits<{
    'update:modelValue': [value: InvoiceListFilterState];
}>();

const customerOptions = computed<ComboboxOption[]>(() =>
    props.options.customers.map((customer) => ({
        value: customer.id,
        label: customer.name,
        hint: customer.archived ? 'Archived' : undefined,
    })),
);

function update(changes: Partial<InvoiceListFilterState>) {
    emit('update:modelValue', { ...props.modelValue, ...changes });
}

function setPeriod(period: string | number | null | undefined) {
    // Dates belong to the custom range only; leaving it drops them.
    update({ period: String(period ?? ''), from: '', to: '' });
}

/**
 * Chrome fires a change for every digit of the year as it is typed (0002,
 * 0020, 0202, 2026), and each would be a request for a nonsense range. Only
 * a four-digit year, or a cleared field, is passed on.
 */
function setDate(field: 'from' | 'to', event: Event) {
    const value = (event.target as HTMLInputElement).value;

    if (value === '' || /^[1-9]\d{3}-\d{2}-\d{2}$/.test(value)) {
        update({ [field]: value });
    }
}

const toggleClasses =
    'inline-flex cursor-pointer items-center rounded-md border px-3 py-2 text-sm font-medium shadow-xs transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none pointer-coarse:text-base';
</script>

<template>
    <div
        role="group"
        aria-label="Filter the list"
        class="flex flex-wrap items-center gap-2"
    >
        <div class="w-full sm:w-64">
            <label for="customer-filter" class="sr-only">
                Filter by customer
            </label>
            <Combobox
                id="customer-filter"
                :model-value="modelValue.customer"
                :options="customerOptions"
                placeholder="All customers"
                empty-text="No customer by that name"
                clear-label="Show all customers"
                @update:model-value="
                    update({
                        customer: $event === null ? null : Number($event),
                    })
                "
            />
        </div>

        <!-- Half a row each on a phone, beside the currency, so the bar
             does not push the first document below the fold. -->
        <div class="min-w-0 flex-1 sm:flex-none">
            <label for="period-filter" class="sr-only">
                Filter by issue date
            </label>
            <Select
                id="period-filter"
                :model-value="modelValue.period"
                @update:model-value="setPeriod"
            >
                <option value="">Any date</option>
                <option
                    v-for="period in options.periods"
                    :key="period.value"
                    :value="period.value"
                >
                    {{ period.label }}
                </option>
            </Select>
        </div>

        <div
            v-if="modelValue.period === 'custom'"
            class="flex w-full items-center gap-2 sm:w-auto"
        >
            <label
                for="period-from"
                class="shrink-0 text-sm text-muted-foreground"
            >
                From
            </label>
            <input
                id="period-from"
                type="date"
                :value="modelValue.from"
                :max="modelValue.to || undefined"
                :class="cn(controlClasses, 'min-w-0 sm:w-40')"
                @change="setDate('from', $event)"
            />
            <label
                for="period-to"
                class="shrink-0 text-sm text-muted-foreground"
            >
                to
            </label>
            <input
                id="period-to"
                type="date"
                :value="modelValue.to"
                :min="modelValue.from || undefined"
                :class="cn(controlClasses, 'min-w-0 sm:w-40')"
                @change="setDate('to', $event)"
            />
        </div>

        <!-- One currency has nothing to choose between. -->
        <div
            v-if="options.currencies.length > 1"
            class="min-w-0 flex-1 sm:flex-none"
        >
            <label for="currency-filter" class="sr-only">
                Filter by currency
            </label>
            <Select
                id="currency-filter"
                :model-value="modelValue.currency"
                @update:model-value="update({ currency: String($event ?? '') })"
            >
                <option value="">All currencies</option>
                <option
                    v-for="currency in options.currencies"
                    :key="currency"
                    :value="currency"
                >
                    {{ currency }}
                </option>
            </Select>
        </div>

        <!--
            A toggle rather than a status: overdue is worked out from the due
            date, so it cuts across Sent, Partially Paid and Draft alike.
        -->
        <!-- A row of their own on a phone, so the selects keep their width. -->
        <div class="flex w-full flex-wrap items-center gap-2 sm:w-auto">
            <!--
                Invoices still owed, whatever their status says: the summary's
                Outstanding figure opens the list with this on.
            -->
            <button
                id="outstanding-filter"
                type="button"
                :aria-pressed="modelValue.outstanding"
                :class="
                    cn(
                        toggleClasses,
                        modelValue.outstanding
                            ? 'border-warning/50 bg-warning/10 text-warning'
                            : 'border-input bg-background text-soft-foreground hover:bg-muted hover:text-foreground',
                    )
                "
                @click="update({ outstanding: !modelValue.outstanding })"
            >
                Outstanding
            </button>
            <button
                id="overdue-filter"
                type="button"
                :aria-pressed="modelValue.overdue"
                :class="
                    cn(
                        toggleClasses,
                        modelValue.overdue
                            ? 'border-destructive/50 bg-destructive/10 text-destructive'
                            : 'border-input bg-background text-soft-foreground hover:bg-muted hover:text-foreground',
                    )
                "
                @click="update({ overdue: !modelValue.overdue })"
            >
                Overdue
            </button>
            <!-- Invoices that took a payment this month, by payment date. -->
            <button
                id="paid-filter"
                type="button"
                :aria-pressed="modelValue.paid === 'this_month'"
                :class="
                    cn(
                        toggleClasses,
                        modelValue.paid === 'this_month'
                            ? 'border-success/50 bg-success/10 text-success'
                            : 'border-input bg-background text-soft-foreground hover:bg-muted hover:text-foreground',
                    )
                "
                @click="
                    update({
                        paid:
                            modelValue.paid === 'this_month'
                                ? ''
                                : 'this_month',
                    })
                "
            >
                Paid this month
            </button>

            <slot />
        </div>
    </div>
</template>
