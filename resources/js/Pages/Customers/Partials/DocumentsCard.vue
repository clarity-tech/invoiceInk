<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import MoneyDisplay from '@/Components/MoneyDisplay.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import { Badge } from '@/Components/ui/badge';
import { formatDate } from '@/composables/useFormatDate';
import { overdueLabel } from '@/composables/useOverdueLabel';
import { show as showInvoice } from '@/routes/invoices';
import type { CustomerDocument, Paginated } from '@/types';

defineProps<{
    documents: Paginated<CustomerDocument>;
}>();

/**
 * Paginator labels arrive as markup ("&laquo; Previous", "1"). Numeric pages
 * get a spoken label, as on the invoice list, since "1" alone says nothing
 * about where the link goes.
 */
function pageLinkLabel(label: string): string {
    const text = label
        .replace(/&laquo;|&raquo;|«|»/g, '')
        .replace(/<[^>]*>/g, '')
        .trim();

    return /^\d+$/.test(text) ? `Go to page ${text}` : text;
}
</script>

<template>
    <section
        aria-labelledby="customer-documents-heading"
        class="bg-card shadow-sm sm:rounded-lg"
    >
        <div class="border-b border-border px-6 py-4">
            <h3
                id="customer-documents-heading"
                class="text-sm font-medium text-foreground"
            >
                Invoices &amp; estimates ({{ documents.total }})
            </h3>
        </div>

        <!--
            A table from md up. Below it each row becomes a two-column card --
            the document on the left, the money and status on the right -- the
            way the invoice list does it, so a phone needs no sideways scroll.
        -->
        <table
            v-if="documents.data.length"
            class="block w-full md:table md:min-w-full"
        >
            <caption class="sr-only">
                Invoices and estimates for this customer, newest first
            </caption>
            <thead class="hidden bg-muted/60 md:table-header-group">
                <tr>
                    <th
                        scope="col"
                        class="px-6 py-2.5 text-left text-xs font-medium text-muted-foreground"
                    >
                        Number
                    </th>
                    <th
                        scope="col"
                        class="px-4 py-2.5 text-left text-xs font-medium text-muted-foreground"
                    >
                        Date
                    </th>
                    <th
                        scope="col"
                        class="px-4 py-2.5 text-left text-xs font-medium text-muted-foreground"
                    >
                        Due
                    </th>
                    <th
                        scope="col"
                        class="px-4 py-2.5 text-right text-xs font-medium text-muted-foreground"
                    >
                        Total
                    </th>
                    <th
                        scope="col"
                        class="px-4 py-2.5 text-right text-xs font-medium text-muted-foreground"
                    >
                        Balance due
                    </th>
                    <th
                        scope="col"
                        class="px-6 py-2.5 text-left text-xs font-medium text-muted-foreground"
                    >
                        Status
                    </th>
                </tr>
            </thead>
            <tbody class="block divide-y divide-border md:table-row-group">
                <tr
                    v-for="document in documents.data"
                    :key="document.id"
                    class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-1 px-6 py-3 hover:bg-muted/40 md:table-row md:p-0"
                    :data-testid="`document-${document.id}`"
                >
                    <td
                        class="col-start-1 row-start-1 md:px-6 md:py-3 md:whitespace-nowrap"
                    >
                        <Link
                            :href="showInvoice.url(document.id)"
                            class="text-sm font-medium text-foreground hover:text-primary-soft-foreground hover:underline"
                        >
                            {{ document.invoice_number }}
                        </Link>
                        <Badge
                            v-if="document.type === 'estimate'"
                            variant="infoSoft"
                            class="ml-2 align-middle"
                        >
                            Estimate
                        </Badge>
                    </td>
                    <td
                        class="col-start-1 row-start-2 text-xs text-muted-foreground md:px-4 md:py-3 md:text-sm md:whitespace-nowrap"
                    >
                        <span class="md:hidden">Issued </span>
                        {{ formatDate(document.issued_at) }}
                    </td>
                    <td
                        class="col-start-1 row-start-3 text-xs text-muted-foreground md:px-4 md:py-3 md:text-sm md:whitespace-nowrap"
                        :class="{ 'hidden md:table-cell': !document.due_at }"
                    >
                        <span class="md:hidden">Due </span>
                        {{ formatDate(document.due_at) }}
                        <div
                            v-if="
                                document.balance_due &&
                                (document.days_overdue || document.is_due_today)
                            "
                            class="text-xs font-medium"
                            :class="
                                document.days_overdue
                                    ? 'text-destructive'
                                    : 'text-warning'
                            "
                        >
                            {{ overdueLabel(document) }}
                        </div>
                    </td>
                    <td
                        class="col-start-2 row-start-1 text-right text-sm font-medium whitespace-nowrap text-foreground tabular-nums md:px-4 md:py-3"
                    >
                        <MoneyDisplay
                            :amount="document.total"
                            :currency="document.currency"
                        />
                    </td>
                    <td
                        class="col-start-2 row-start-2 text-right text-xs whitespace-nowrap tabular-nums md:px-4 md:py-3 md:text-sm"
                        :class="
                            document.balance_due
                                ? 'font-medium text-foreground'
                                : 'text-faint-foreground'
                        "
                    >
                        <template v-if="document.balance_due !== null">
                            <span class="md:hidden">Due </span>
                            <MoneyDisplay
                                :amount="document.balance_due"
                                :currency="document.currency"
                            />
                        </template>
                        <span v-else class="hidden md:inline">
                            <span aria-hidden="true">&mdash;</span>
                            <span class="sr-only">Nothing due</span>
                        </span>
                    </td>
                    <td
                        class="col-start-2 row-span-2 row-start-3 text-right md:px-6 md:py-3 md:text-left"
                    >
                        <StatusBadge :status="document.status" />
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-else class="px-6 py-6 text-sm text-muted-foreground">
            No invoices or estimates for this customer yet.
        </p>

        <nav
            v-if="documents.last_page > 1"
            aria-label="Invoices and estimates pages"
            class="flex items-center justify-between gap-3 border-t border-border px-6 py-3"
        >
            <p class="hidden text-sm text-soft-foreground sm:block">
                Page {{ documents.current_page }} of {{ documents.last_page }}
            </p>
            <div
                class="flex flex-1 flex-wrap justify-between gap-2 sm:justify-end"
            >
                <template v-for="link in documents.links" :key="link.label">
                    <!-- Only the list reloads, and the page stays where it is. -->
                    <Link
                        v-if="link.url"
                        :href="link.url"
                        :only="['documents']"
                        preserve-scroll
                        preserve-state
                        :aria-current="link.active ? 'page' : undefined"
                        :aria-label="pageLinkLabel(link.label)"
                        class="inline-flex items-center rounded-md border px-3 py-1.5 text-sm font-medium"
                        :class="
                            link.active
                                ? 'border-primary bg-primary-soft/50 text-primary'
                                : 'border-input bg-card text-soft-foreground hover:bg-muted'
                        "
                        v-html="link.label"
                    />
                    <span
                        v-else
                        class="inline-flex items-center rounded-md border border-border bg-secondary px-3 py-1.5 text-sm font-medium text-faint-foreground"
                        v-html="link.label"
                    />
                </template>
            </div>
        </nav>
    </section>
</template>
