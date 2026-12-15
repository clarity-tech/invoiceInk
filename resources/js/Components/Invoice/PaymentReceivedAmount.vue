<script setup lang="ts">
import { computed, watch } from 'vue';
import {
    currencySymbol,
    formatAmount,
    formatMoney,
} from '@/composables/useFormatMoney';
import {
    formatRate,
    hasComparableRate,
    isForeignInvoice,
    organizationCurrency,
    paymentDifference,
    realisedRateMicro,
    valueAtIssueRate,
} from '@/composables/usePaymentExchange';
import type { Invoice } from '@/types';

/**
 * "Received in INR": what the bank credited for a payment on an invoice in
 * another currency. Optional, in the organization's own currency, bound with
 * v-model in minor units and null while blank. Offered only on a foreign
 * invoice with cash to credit; a payment of TDS alone has none, and the field
 * clears itself when it goes, so the server is never sent a value nobody can
 * see.
 */
const props = defineProps<{
    invoice: Invoice;
    /** The cash being recorded, in the invoice's currency and minor units. */
    amount: number;
    error?: string;
}>();

const received = defineModel<number | null>({ default: null });

const home = computed(() => organizationCurrency(props.invoice));

const offered = computed(
    () => isForeignInvoice(props.invoice) && props.amount > 0,
);

watch(offered, (isOffered) => {
    if (!isOffered && received.value !== null) {
        received.value = null;
    }
});

/** The cash at the invoice's rate, which is what leaving the field blank means. */
const atIssueRate = computed(() =>
    valueAtIssueRate(props.invoice, props.amount),
);

const realised = computed(() => {
    if (received.value === null) {
        return null;
    }

    const micro = realisedRateMicro(props.amount, received.value);

    return micro === null ? null : formatRate(micro);
});

const difference = computed(() =>
    paymentDifference(props.invoice, {
        amount: props.amount,
        received_amount: received.value,
    }),
);

const canCompare = computed(() => hasComparableRate(props.invoice));

/**
 * What goes before the rate: "₹" sits against it, but a code such as "AED"
 * needs a space, as formatMoney gives it ("AED 3.67", not "AED3.67").
 */
const rateSymbol = computed(() => {
    if (!home.value) {
        return '';
    }

    const symbol = currencySymbol(home.value);

    return /^[A-Za-z]+$/.test(symbol) ? `${symbol} ` : symbol;
});

function onInput(event: Event) {
    const text = (event.target as HTMLInputElement).value;

    received.value = text === '' ? null : Math.round(Number(text) * 100);
}
</script>

<template>
    <div v-if="offered && home" class="mb-4">
        <label
            for="payment-received-amount"
            class="mb-1 block text-sm font-medium text-soft-foreground"
            >Received in {{ home }}
            <span class="font-normal text-muted-foreground"
                >(optional)</span
            ></label
        >
        <div class="relative">
            <span
                class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-sm text-faint-foreground"
                >{{ home }}</span
            >
            <input
                id="payment-received-amount"
                :value="received === null ? '' : received / 100"
                type="number"
                inputmode="decimal"
                min="0"
                step="0.01"
                :placeholder="
                    canCompare ? formatAmount(atIssueRate, home) : undefined
                "
                class="w-full rounded-md border border-input py-2 pr-3 pl-14 text-sm focus:ring-2 focus:ring-ring focus:outline-none pointer-coarse:text-base"
                @input="onInput"
            />
        </div>
        <p v-if="error" class="mt-1 text-xs text-destructive">
            {{ error }}
        </p>
        <div
            v-if="realised !== null"
            class="mt-1 space-y-0.5 text-xs"
            data-testid="received-amount-rate"
        >
            <p class="text-muted-foreground">
                1 {{ invoice.currency }} = {{ rateSymbol }}{{ realised }}
            </p>
            <p
                v-if="difference !== null && difference !== 0"
                :class="difference > 0 ? 'text-success' : 'text-destructive'"
                data-testid="received-amount-difference"
            >
                <span class="font-medium">{{
                    difference > 0 ? 'Exchange gain:' : 'Exchange loss:'
                }}</span>
                {{ formatMoney(Math.abs(difference), home) }}
                {{ difference > 0 ? 'more' : 'less' }} than at issue
            </p>
            <p
                v-else-if="canCompare && difference === 0"
                class="text-muted-foreground"
            >
                The same as at issue.
            </p>
        </div>
        <p v-else-if="!error" class="mt-1 text-xs text-muted-foreground">
            What your bank actually credited.
            <template v-if="canCompare"
                >Leave it blank to value this at the invoice's rate,
                {{ formatMoney(atIssueRate, home) }}.</template
            >
        </p>
    </div>
</template>
