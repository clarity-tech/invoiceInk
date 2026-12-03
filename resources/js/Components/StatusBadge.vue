<script setup lang="ts">
import { computed } from 'vue';
import type { InvoiceStatus } from '@/types';

const props = defineProps<{
    status: InvoiceStatus;
}>();

/**
 * Each colour says what the status means, and none is the brand violet, which
 * is what links use: a violet "Sent" read as something to click. Kept in step
 * with InvoiceStatus::color() on the server, which colours the band on the
 * public document.
 *
 * - Draft: grey, not yet out.
 * - Sent: blue, out with the customer and waiting.
 * - Accepted: teal, a yes on an estimate. Not violet, which is the brand.
 * - Partially Paid: amber, money still owed.
 * - Paid: green, settled.
 * - Void: an outlined grey, struck through. Cancelled, so it needs nothing
 *   and should not draw the eye; red is kept for what does (overdue, a failed
 *   send). The line and the outline set it apart from Draft's grey without
 *   relying on colour.
 */
const config = computed(() => {
    const map: Record<InvoiceStatus, { label: string; classes: string }> = {
        draft: {
            label: 'Draft',
            classes: 'bg-secondary text-secondary-foreground',
        },
        sent: {
            label: 'Sent',
            classes: 'bg-status-sent text-status-sent-foreground',
        },
        accepted: {
            label: 'Accepted',
            classes: 'bg-status-accepted text-status-accepted-foreground',
        },
        partially_paid: {
            label: 'Partially Paid',
            classes: 'bg-warning-soft text-warning-soft-foreground',
        },
        paid: {
            label: 'Paid',
            classes: 'bg-success-soft text-success-soft-foreground',
        },
        void: {
            label: 'Void',
            classes:
                'bg-card text-muted-foreground line-through ring-1 ring-input ring-inset',
        },
    };

    return map[props.status];
});
</script>

<template>
    <span
        class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
        :class="config.classes"
    >
        {{ config.label }}
    </span>
</template>
