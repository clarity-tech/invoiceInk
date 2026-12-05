<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import MoneyDisplay from '@/Components/MoneyDisplay.vue';
import { formatDate } from '@/composables/useFormatDate';
import { paymentMethodLabel } from '@/composables/usePaymentMethod';
import { show as showInvoice } from '@/routes/invoices';
import type { CustomerPayment } from '@/types';

defineProps<{
    payments: CustomerPayment[];
}>();
</script>

<template>
    <section
        aria-labelledby="customer-payments-heading"
        class="bg-card shadow-sm sm:rounded-lg"
    >
        <div class="border-b border-border px-6 py-4">
            <h3
                id="customer-payments-heading"
                class="text-sm font-medium text-foreground"
            >
                Recent payments
            </h3>
        </div>

        <ul v-if="payments.length" class="divide-y divide-border">
            <li
                v-for="payment in payments"
                :key="payment.id"
                class="flex items-start justify-between gap-4 px-6 py-3 text-sm"
                :data-testid="`payment-${payment.id}`"
            >
                <div class="min-w-0">
                    <div class="text-foreground">
                        {{ formatDate(payment.payment_date) }}
                        <span
                            class="mx-1 text-muted-foreground"
                            aria-hidden="true"
                            >&middot;</span
                        >
                        <Link
                            :href="showInvoice.url(payment.invoice.id)"
                            class="font-medium hover:text-primary-soft-foreground hover:underline"
                        >
                            {{ payment.invoice.invoice_number }}
                        </Link>
                    </div>
                    <div class="truncate text-xs text-muted-foreground">
                        {{ paymentMethodLabel(payment.payment_method) }}
                        <template v-if="payment.reference">
                            &middot; {{ payment.reference }}
                        </template>
                    </div>
                </div>
                <div class="shrink-0 text-right">
                    <MoneyDisplay
                        class="font-medium text-foreground tabular-nums"
                        :amount="payment.amount"
                        :currency="payment.currency"
                    />
                    <!-- Withheld by the customer and paid to the tax office
                         for us, so it settles the invoice as the cash does. -->
                    <div
                        v-if="payment.tds_amount > 0"
                        class="text-xs text-muted-foreground tabular-nums"
                    >
                        + TDS
                        <MoneyDisplay
                            :amount="payment.tds_amount"
                            :currency="payment.currency"
                        />
                    </div>
                </div>
            </li>
        </ul>
        <p v-else class="px-6 py-6 text-sm text-muted-foreground">
            No payments recorded for this customer yet.
        </p>
    </section>
</template>
