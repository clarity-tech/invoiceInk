<script setup lang="ts">
import { computed } from 'vue';
import RelativeTime from '@/Components/RelativeTime.vue';
import type { Payment } from '@/types';

/**
 * When a payment was recorded and, if it was changed since, when. Two short
 * lines rather than one long one: this sits under the date in a table that
 * already has to fit a 375px phone.
 *
 * The exact moments are in each time's tooltip; who did it is in the Activity
 * card, which this does not repeat.
 */
const props = defineProps<{
    payment: Pick<Payment, 'created_at' | 'updated_at'>;
}>();

/**
 * A payment row is inserted with `updated_at` on the same instant as
 * `created_at`, and `PaymentService::updatePayment()` is the only thing that
 * writes it again, and only when something changed. So a later `updated_at`
 * means it was edited. A second of slack keeps a fraction of one from reading
 * as an edit. This holds for payments, not for every record: an invoice's
 * `updated_at` moves whenever a payment changes its status.
 */
const edited = computed(() => {
    const { created_at, updated_at } = props.payment;

    if (!created_at || !updated_at) {
        return false;
    }

    return (
        new Date(updated_at).getTime() - new Date(created_at).getTime() >= 1000
    );
});
</script>

<template>
    <div
        class="mt-0.5 flex flex-col text-xs font-normal text-muted-foreground"
        data-testid="payment-times"
    >
        <span> Recorded <RelativeTime :value="payment.created_at" /> </span>
        <span v-if="edited">
            Edited <RelativeTime :value="payment.updated_at" />
        </span>
    </div>
</template>
