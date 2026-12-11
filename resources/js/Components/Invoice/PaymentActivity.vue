<script setup lang="ts">
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import type { PaymentActivityEntry } from '@/types';

/**
 * Who recorded, edited or deleted a payment, newest first.
 *
 * The server builds each line (see PaymentActivity::description()), and it is
 * printed as text: a reference or a note in it was typed by a person.
 */
defineProps<{
    entries: PaymentActivityEntry[];
}>();

function when(iso: string | null): string {
    if (!iso) {
        return '';
    }

    return new Date(iso).toLocaleString('en-IN', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}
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
                    <time
                        :datetime="entry.created_at ?? undefined"
                        class="shrink-0 text-xs text-muted-foreground tabular-nums"
                    >
                        {{ when(entry.created_at) }}
                    </time>
                </li>
            </ul>
        </CardContent>
    </Card>
</template>
