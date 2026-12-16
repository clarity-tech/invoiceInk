<script setup lang="ts">
import { computed } from 'vue';
import { formatMoney } from '@/composables/useFormatMoney';
import {
    formatRate,
    isForeignInvoice,
    organizationCurrency,
    rateToMicro,
    summarisePayments,
} from '@/composables/usePaymentExchange';
import type { Invoice } from '@/types';

/**
 * Under the payments of an invoice in another currency: what the bank has
 * credited in the organization's currency so far, against the same payments
 * at the issue-date rate, and the exchange gain or loss between them. Shown
 * only once some payment has its amount credited recorded; the rest are valued
 * at the issue-date rate and the summary says how many.
 */
const props = defineProps<{
    invoice: Invoice;
}>();

const home = computed(() => organizationCurrency(props.invoice));

const summary = computed(() => summarisePayments(props.invoice));

const visible = computed(
    () =>
        !!home.value &&
        isForeignInvoice(props.invoice) &&
        summary.value.recordedCount > 0,
);

const issueRate = computed(() =>
    formatRate(rateToMicro(props.invoice.exchange_rate)),
);

const difference = computed(() => summary.value.difference);

const hasTds = computed(() =>
    (props.invoice.payments ?? []).some((payment) => payment.tds_amount > 0),
);

const unrecordedNote = computed(() => {
    // Shown only once one payment has its amount recorded, so there are
    // always at least two payments here.
    const missing = summary.value.unrecordedCount;
    const total = missing + summary.value.recordedCount;
    const one = missing === 1;
    const count = `${missing} of ${total} payments ${one ? 'has' : 'have'} no ${home.value} amount recorded.`;

    // With no real issue-date rate there is nothing to value them at.
    if (difference.value === null) {
        return `${count} ${one ? 'It cannot' : 'They cannot'} be valued without an issue-date rate, so ${one ? 'it is' : 'they are'} left out of the total.`;
    }

    return `${count} ${one ? 'It is' : 'They are'} valued at the issue-date rate, ${issueRate.value}, so ${one ? 'it adds' : 'they add'} nothing to the gain or loss.`;
});
</script>

<template>
    <div
        v-if="visible && home"
        class="border-t border-border bg-muted px-5 py-3 text-sm"
        data-testid="payments-received-summary"
    >
        <dl class="space-y-1">
            <div class="flex justify-between gap-4">
                <dt class="text-muted-foreground">Received in {{ home }}</dt>
                <dd class="font-semibold tabular-nums">
                    {{ formatMoney(summary.received, home) }}
                </dd>
            </div>
            <div v-if="difference !== null" class="flex justify-between gap-4">
                <dt class="text-muted-foreground">
                    The same at the issue-date rate ({{ issueRate }})
                </dt>
                <dd class="tabular-nums">
                    {{ formatMoney(summary.atIssueRate, home) }}
                </dd>
            </div>
            <div
                v-if="difference !== null"
                class="flex justify-between gap-4 border-t border-border pt-1 font-semibold"
            >
                <dt>
                    {{
                        difference > 0
                            ? 'Exchange gain'
                            : difference < 0
                              ? 'Exchange loss'
                              : 'Exchange difference'
                    }}
                </dt>
                <dd
                    class="tabular-nums"
                    :class="
                        difference > 0
                            ? 'text-success'
                            : difference < 0
                              ? 'text-destructive'
                              : 'text-muted-foreground'
                    "
                >
                    {{ difference > 0 ? '+' : difference < 0 ? '−' : ''
                    }}{{ formatMoney(Math.abs(difference), home) }}
                </dd>
            </div>
        </dl>
        <p
            v-if="difference === null"
            class="mt-1 text-xs text-muted-foreground"
        >
            This invoice has no exchange rate from its issue date to compare
            with, so only what the bank credited is shown.
        </p>
        <p
            v-if="summary.unrecordedCount > 0"
            class="mt-2 text-xs text-muted-foreground"
        >
            {{ unrecordedNote }}
        </p>
        <p v-if="hasTds" class="mt-1 text-xs text-muted-foreground">
            Cash only: TDS is withheld, not credited, so it is not counted.
        </p>
    </div>
</template>
