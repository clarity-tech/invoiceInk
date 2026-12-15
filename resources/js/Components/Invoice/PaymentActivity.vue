<script setup lang="ts">
import RelativeTime from '@/Components/RelativeTime.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { formatDateTime } from '@/composables/useFormatDate';
import type { PaymentActivityEntry } from '@/types';

/**
 * Who recorded, edited or deleted a payment, newest first.
 *
 * The server builds each line (see PaymentActivity::description()), and it is
 * printed as text: a reference or a note in it was typed by a person.
 *
 * Each line says how long ago it happened and, beside it, the exact moment:
 * "2 hours ago" is what a person reads, but a trail is also what someone
 * reaches for to answer "what time was this changed", and a tooltip is out of
 * reach on a phone.
 */
defineProps<{
    entries: PaymentActivityEntry[];
}>();
</script>

<template>
    <!--
        Only once there is something to say, and apart from the Payments card:
        deleting the last payment empties that table, and this is where it is
        still recorded that it was there.
    -->
    <Card v-if="entries.length" data-testid="payment-activity">
        <CardHeader>
            <CardTitle>Activity</CardTitle>
            <p class="text-xs text-muted-foreground">
                The latest changes to this invoice's payments.
            </p>
        </CardHeader>
        <CardContent class="text-sm">
            <ul class="space-y-3">
                <li
                    v-for="entry in entries"
                    :key="entry.id"
                    class="flex flex-col gap-0.5 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4"
                >
                    <span class="min-w-0 break-words text-foreground">
                        {{ entry.description }}
                    </span>
                    <span
                        class="shrink-0 text-xs text-muted-foreground tabular-nums"
                    >
                        <RelativeTime :value="entry.created_at" />
                        <template v-if="entry.created_at">
                            · {{ formatDateTime(entry.created_at) }}
                        </template>
                    </span>
                </li>
            </ul>
        </CardContent>
    </Card>
</template>
