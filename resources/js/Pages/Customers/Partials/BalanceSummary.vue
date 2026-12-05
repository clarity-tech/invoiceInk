<script setup lang="ts">
import MoneyDisplay from '@/Components/MoneyDisplay.vue';
import { formatDate } from '@/composables/useFormatDate';
import type { CustomerBalance } from '@/types';

/**
 * Where the account stands, one row per currency. Figures in two currencies
 * are never added up, so a customer billed in rupees and dollars reads as two
 * rows rather than one meaningless total.
 */
defineProps<{
    balances: CustomerBalance[];
}>();
</script>

<template>
    <section
        aria-labelledby="customer-balance-heading"
        class="bg-card shadow-sm sm:rounded-lg"
    >
        <div
            class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 border-b border-border px-6 py-4"
        >
            <h3
                id="customer-balance-heading"
                class="text-sm font-medium text-foreground"
            >
                Balance
            </h3>
            <p class="text-xs text-muted-foreground">
                Invoices only. Estimates and void invoices are not counted.
            </p>
        </div>

        <div v-if="balances.length" class="divide-y divide-border">
            <div
                v-for="balance in balances"
                :key="balance.currency"
                class="px-6 py-4"
                :data-testid="`balance-${balance.currency}`"
            >
                <!-- Named only when there is more than one: a single row's
                     amounts already carry the symbol. -->
                <div
                    v-if="balances.length > 1"
                    class="mb-3 text-xs font-medium tracking-wide text-muted-foreground uppercase"
                >
                    {{ balance.currency }}
                </div>
                <dl class="grid grid-cols-2 gap-x-6 gap-y-4 lg:grid-cols-4">
                    <div>
                        <dt class="text-xs text-muted-foreground">
                            Outstanding
                        </dt>
                        <dd
                            class="mt-1 text-xl font-semibold text-foreground tabular-nums"
                        >
                            <MoneyDisplay
                                :amount="balance.outstanding"
                                :currency="balance.currency"
                            />
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted-foreground">Overdue</dt>
                        <dd
                            class="mt-1 text-xl font-semibold tabular-nums"
                            :class="
                                balance.overdue > 0
                                    ? 'text-destructive'
                                    : 'text-foreground'
                            "
                        >
                            <MoneyDisplay
                                :amount="balance.overdue"
                                :currency="balance.currency"
                            />
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted-foreground">
                            Paid in the last 12 months
                        </dt>
                        <dd
                            class="mt-1 text-xl font-semibold text-foreground tabular-nums"
                        >
                            <MoneyDisplay
                                :amount="balance.paid_last_12_months"
                                :currency="balance.currency"
                            />
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted-foreground">
                            Last invoice
                        </dt>
                        <dd
                            class="mt-1 text-xl font-semibold text-foreground tabular-nums"
                        >
                            {{ formatDate(balance.last_invoice_at) }}
                        </dd>
                    </div>
                </dl>
            </div>
        </div>
        <p v-else class="px-6 py-6 text-sm text-muted-foreground">
            Nothing invoiced yet. The balance appears here once this customer
            has an invoice.
        </p>
    </section>
</template>
