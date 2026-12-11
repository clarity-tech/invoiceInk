<script setup lang="ts">
import { computed } from 'vue';
import { formatMoney } from '@/composables/useFormatMoney';
import {
    formatRate,
    isForeignInvoice,
    organizationCurrency,
    paymentDifference,
    realisedRateMicro,
} from '@/composables/usePaymentExchange';
import type { Invoice, Payment } from '@/types';

/**
 * What the bank credited for one payment, under the amount paid in the
 * invoice's currency: "→ ₹6,64,400.00 @ 83.05", and what that gained or lost
 * against the issue-date rate. Nothing for a payment with no amount credited
 * recorded, or on an invoice in the organization's own currency.
 */
const props = defineProps<{
    invoice: Invoice;
    payment: Payment;
}>();

const home = computed(() => organizationCurrency(props.invoice));

const micro = computed(() =>
    isForeignInvoice(props.invoice)
        ? realisedRateMicro(props.payment.amount, props.payment.received_amount)
        : null,
);

const difference = computed(() =>
    paymentDifference(props.invoice, props.payment),
);
</script>

<template>
    <div
        v-if="home && micro !== null && payment.received_amount != null"
        class="text-xs font-normal text-muted-foreground"
        data-testid="payment-received-note"
    >
        <span class="sr-only">Credited as</span>
        <span aria-hidden="true">→</span>
        {{ formatMoney(payment.received_amount, home) }} @
        {{ formatRate(micro) }}
        <span
            v-if="difference !== null && difference !== 0"
            :class="difference > 0 ? 'text-success' : 'text-destructive'"
            :title="difference > 0 ? 'Exchange gain' : 'Exchange loss'"
        >
            ({{ difference > 0 ? '+' : '−'
            }}{{ formatMoney(Math.abs(difference), home) }})
        </span>
    </div>
</template>
