<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { Bell, Copy, Download, Search, Trash2 } from 'lucide-vue-next';
import { computed, onUnmounted, ref, watch } from 'vue';
import AiDraftButton from '@/Components/Invoice/AiDraftButton.vue';
import CreateDocumentActions from '@/Components/Invoice/CreateDocumentActions.vue';
import InvoiceListFilters, {
    type InvoiceListFilterOptions,
    type InvoiceListFilterState,
} from '@/Components/Invoice/InvoiceListFilters.vue';
import InvoiceListSummary, {
    type InvoiceListSummaryData,
    type SummaryFigure,
} from '@/Components/Invoice/InvoiceListSummary.vue';
import ListSortButton from '@/Components/Invoice/ListSortButton.vue';
import MoneyDisplay from '@/Components/MoneyDisplay.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Select } from '@/Components/ui/select';
import { formatDate } from '@/composables/useFormatDate';
import { overdueLabel } from '@/composables/useOverdueLabel';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/Layouts/AppLayout.vue';
import { download, trash } from '@/routes/invoices';
import type { Invoice } from '@/types';

const { can } = usePermissions();

interface PaginatedInvoices {
    data: Invoice[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    links: { url: string | null; label: string; active: boolean }[];
}

/** The list's tabs: both document types, or one. */
type Tab = 'all' | 'invoice' | 'estimate';

/** The columns the server sorts by; see InvoiceListSort. */
type SortColumn = 'number' | 'total' | 'issued' | 'due';
type SortDirection = 'asc' | 'desc';

/** The filters as the server applied them; anything it did not is null. */
interface AppliedFilters {
    type: 'invoice' | 'estimate' | null;
    status: string | null;
    customer?: number | null;
    period?: string | null;
    from?: string | null;
    to?: string | null;
    currency?: string | null;
    overdue?: boolean;
    outstanding?: boolean;
    paid?: string | null;
    search?: string | null;
    sort?: SortColumn | null;
    direction?: SortDirection | null;
    /** The page size in use; the server always sends it. */
    per_page?: number;
}

const props = withDefaults(
    defineProps<{
        invoices: PaginatedInvoices;
        filters: AppliedFilters;
        filterOptions?: InvoiceListFilterOptions;
        /** Null when the organization has no invoices yet: the strip is hidden. */
        summary?: InvoiceListSummaryData | null;
        /**
         * The page sizes the server accepts. It always sends them; the default is
         * the same list, so the page still renders if it ever does not.
         */
        pageSizes?: { options: number[]; default: number };
        /**
         * Each tab's statuses: an invoice is never Accepted and an estimate is
         * never paid, so neither tab offers what its documents cannot be. "All"
         * has every status either type can have.
         */
        statusOptionsByTab: Record<Tab, Record<string, string>>;
        aiDrafting: boolean;
        /** How many invoices and estimates are in Trash. */
        trashedCount?: number;
    }>(),
    {
        pageSizes: () => ({ options: [10, 25, 50], default: 25 }),
        trashedCount: 0,
    },
);

/**
 * Whether the balance is worth stating. Equal to the total it says nothing the
 * line above has not, and at zero the document is settled.
 */
function showsBalance(invoice: Invoice): boolean {
    const balance = invoice.remaining_balance;

    return (
        balance !== undefined &&
        balance !== null &&
        balance > 0 &&
        balance !== invoice.total
    );
}

/**
 * The email send is queued, so its outcome lands after the page did. A pending
 * or failed send is worth reporting; a successful one is already implied by the
 * document status, so it stays quiet rather than adding noise to every row.
 */
function sendState(invoice: Invoice): { label: string; class: string } | null {
    const delivery = invoice.latest_email_delivery;

    if (!delivery) {
        return null;
    }

    if (delivery.status === 'queued' || delivery.status === 'sending') {
        return { label: 'Sending…', class: 'text-faint-foreground' };
    }

    if (delivery.status === 'failed') {
        return { label: 'Send failed', class: 'text-destructive' };
    }

    return null;
}

const activeTab = ref<Tab>(props.filters.type ?? 'all');
const statusFilter = ref<string>(props.filters.status ?? '');
const perPage = ref<number>(props.filters.per_page ?? props.pageSizes.default);

const statusOptions = computed(() => props.statusOptionsByTab[activeTab.value]);

/**
 * Search runs on the server, so it spans every page rather than the rows this
 * one holds, and it rides along with the tab and the other filters like any
 * of them. Debounced so typing does not fire a request per keystroke;
 * `preserveState` keeps the box focused across the round trip.
 */
const searchQuery = ref(props.filters.search ?? '');

/**
 * The term the list was last asked for. A box that already agrees with it
 * needs no request, and the props that come back for it must not overwrite
 * the box, which may be a few keys ahead by then.
 */
let requestedSearch = searchQuery.value;

let searchTimeout: ReturnType<typeof setTimeout> | undefined;

watch(searchQuery, (value) => {
    clearTimeout(searchTimeout);

    if (value.trim() === requestedSearch) {
        return;
    }

    searchTimeout = setTimeout(applyFilters, 300);
});

// Inertia reuses this page for same-page visits, so Back to an unsearched list
// would otherwise leave the old term in the box. Only a term this page did not
// ask for is copied in: Back, Forward, or a link that carries one.
watch(
    () => props.filters.search,
    (value) => {
        const term = value ?? '';

        if (term === requestedSearch) {
            return;
        }

        requestedSearch = term;
        searchQuery.value = term;
    },
);

onUnmounted(() => {
    clearTimeout(searchTimeout);
});

function filterStateFrom(filters: AppliedFilters): InvoiceListFilterState {
    return {
        customer: filters.customer ?? null,
        period: filters.period ?? '',
        from: filters.from ?? '',
        to: filters.to ?? '',
        currency: filters.currency ?? '',
        overdue: filters.overdue ?? false,
        outstanding: filters.outstanding ?? false,
        paid: filters.paid ?? '',
    };
}

const listFilters = ref<InvoiceListFilterState>(filterStateFrom(props.filters));

// The bar shows what the server applied, not what was asked for: a dropped
// customer or a swapped date range is corrected in place. It also follows
// Back and Forward, which reuse this page without running setup again.
watch(
    () => props.filters,
    (filters) => {
        listFilters.value = filterStateFrom(filters);
    },
);

const filterOptions = computed<InvoiceListFilterOptions>(
    () => props.filterOptions ?? { customers: [], periods: [], currencies: [] },
);

const hasActiveFilters = computed(() => {
    const filters = listFilters.value;

    return Boolean(
        statusFilter.value ||
        searchQuery.value.trim() ||
        filters.customer !== null ||
        filters.period ||
        filters.currency ||
        filters.overdue ||
        filters.outstanding ||
        filters.paid,
    );
});

/**
 * Whether anything but the search narrows the list, as the server applied it.
 * Kept apart so an empty list can offer to clear the search on its own.
 */
const hasAppliedFilters = computed(() => {
    const filters = props.filters;

    return Boolean(
        filters.status ||
        filters.customer ||
        filters.period ||
        filters.currency ||
        filters.overdue ||
        filters.outstanding ||
        filters.paid,
    );
});

/** Whether the list is narrowed, so an empty one means "no match", not "none yet". */
const isFiltered = computed(
    () => Boolean(props.filters.search) || hasAppliedFilters.value,
);

const sortColumn = ref<SortColumn | null>(props.filters.sort ?? null);
const sortDirection = ref<SortDirection | null>(
    props.filters.direction ?? null,
);

// Back and Forward reuse this page without running setup again.
watch(
    () => [props.filters.sort, props.filters.direction] as const,
    ([column, direction]) => {
        sortColumn.value = column ?? null;
        sortDirection.value = direction ?? null;
    },
);

/**
 * The direction a first click sorts in, as InvoiceListSort::COLUMNS has it:
 * biggest totals and latest dates first, numbers and due dates in sequence.
 */
const firstDirection: Record<SortColumn, SortDirection> = {
    number: 'asc',
    total: 'desc',
    issued: 'desc',
    due: 'asc',
};

/**
 * One click sorts, a second reverses, a third goes back to newest first: the
 * order the list had before any column was clicked, which no header shows.
 */
function sortBy(column: SortColumn) {
    if (sortColumn.value !== column) {
        sortColumn.value = column;
        sortDirection.value = firstDirection[column];
    } else if (sortDirection.value === firstDirection[column]) {
        sortDirection.value = firstDirection[column] === 'asc' ? 'desc' : 'asc';
    } else {
        sortColumn.value = null;
        sortDirection.value = null;
    }

    applyFilters();
}

/** `aria-sort` for a header covering these columns, or none when unsorted. */
function ariaSort(...columns: SortColumn[]) {
    if (!sortColumn.value || !columns.includes(sortColumn.value)) {
        return undefined;
    }

    return sortDirection.value === 'asc' ? 'ascending' : 'descending';
}

/**
 * The headers are hidden on a phone, where rows are cards, so the same
 * orders are offered there as one select. "" is the default, newest first.
 */
const sortOptions: { value: string; label: string }[] = [
    { value: '', label: 'Newest first' },
    { value: 'number:asc', label: 'Number, ascending' },
    { value: 'number:desc', label: 'Number, descending' },
    { value: 'total:desc', label: 'Total, highest first' },
    { value: 'total:asc', label: 'Total, lowest first' },
    { value: 'issued:desc', label: 'Date, newest first' },
    { value: 'issued:asc', label: 'Date, oldest first' },
    { value: 'due:asc', label: 'Due, soonest first' },
    { value: 'due:desc', label: 'Due, latest first' },
];

const sortChoice = computed({
    get: () =>
        sortColumn.value ? `${sortColumn.value}:${sortDirection.value}` : '',
    set: (value: string | number | null | undefined) => {
        const [column, direction] = String(value ?? '').split(':') as [
            SortColumn | '',
            SortDirection | undefined,
        ];

        sortColumn.value = column || null;
        sortDirection.value = column ? (direction ?? null) : null;
        applyFilters();
    },
});

/**
 * The summary figure the list is showing exactly, to mark it: the Invoices
 * tab with that one toggle on and nothing else narrowing it, a search included.
 */
const currentFigure = computed<SummaryFigure | null>(() => {
    const filters = props.filters;
    const toggles = [
        filters.outstanding && 'outstanding',
        filters.overdue && 'overdue',
        filters.paid === 'this_month' && 'paid',
    ].filter(Boolean) as SummaryFigure[];

    const narrowedOtherwise =
        filters.status ||
        filters.search ||
        filters.customer ||
        filters.period ||
        filters.currency;

    return filters.type === 'invoice' &&
        toggles.length === 1 &&
        !narrowedOtherwise
        ? toggles[0]
        : null;
});

/**
 * Opens the list on exactly the invoices a figure adds up: the Invoices tab
 * and that figure's toggle, with every other filter and the search cleared.
 * Anything else would make the list disagree with the number just clicked.
 * The page size and the sort stay, since they change how the rows show, not
 * which.
 */
function showFigure(figure: SummaryFigure) {
    activeTab.value = 'invoice';
    statusFilter.value = '';
    searchQuery.value = '';
    listFilters.value = {
        ...filterStateFrom({ type: null, status: null }),
        outstanding: figure === 'outstanding',
        overdue: figure === 'overdue',
        paid: figure === 'paid' ? 'this_month' : '',
    };
    applyFilters();
}

/**
 * Every filter change rebuilds the query from scratch, which also drops the
 * page number: page 3 of one filter is not page 3 of the next. The page size
 * is carried along, but left out at the default so the usual URL stays clean.
 */
function applyFilters() {
    // A tab or filter change while a search is pending sends both at once.
    clearTimeout(searchTimeout);

    const params: Record<string, string> = {};
    const filters = listFilters.value;

    if (activeTab.value !== 'all') {
        params.type = activeTab.value;
    }

    if (statusFilter.value) {
        params.status = statusFilter.value;
    }

    if (filters.customer !== null) {
        params.customer = String(filters.customer);
    }

    if (filters.period) {
        params.period = filters.period;
    }

    if (filters.period === 'custom' && filters.from) {
        params.from = filters.from;
    }

    if (filters.period === 'custom' && filters.to) {
        params.to = filters.to;
    }

    if (filters.currency) {
        params.currency = filters.currency;
    }

    if (filters.overdue) {
        params.overdue = '1';
    }

    if (filters.outstanding) {
        params.outstanding = '1';
    }

    if (filters.paid) {
        params.paid = filters.paid;
    }

    const search = searchQuery.value.trim();
    requestedSearch = search;

    if (search) {
        params.search = search;
    }

    if (sortColumn.value && sortDirection.value) {
        params.sort = sortColumn.value;
        params.direction = sortDirection.value;
    }

    if (perPage.value !== props.pageSizes.default) {
        params.per_page = String(perPage.value);
    }

    router.get('/invoices', params, { preserveState: true, replace: true });
}

function onListFiltersChange(filters: InvoiceListFilterState) {
    listFilters.value = filters;
    applyFilters();
}

/**
 * Everything but the tab, which is where you are rather than a filter, and
 * the sort and the page size, which are how you like to read the list rather
 * than which documents are in it.
 */
function clearFilters() {
    statusFilter.value = '';
    searchQuery.value = '';
    listFilters.value = filterStateFrom({ type: null, status: null });
    applyFilters();
}

function clearSearch() {
    searchQuery.value = '';
    applyFilters();
}

function setTab(tab: Tab) {
    activeTab.value = tab;

    // Paid picked on Invoices means nothing on Estimates. Kept, it would
    // filter the list to nothing under a select showing no choice at all.
    if (statusFilter.value && !(statusFilter.value in statusOptions.value)) {
        statusFilter.value = '';
    }

    applyFilters();
}

function onStatusChange() {
    applyFilters();
}

function onPerPageChange() {
    applyFilters();
}

/**
 * The page-size picker is only worth showing once there is more than the
 * smallest page's worth of documents; below that every choice looks the same.
 */
function showsFooter(): boolean {
    return (
        props.invoices.last_page > 1 ||
        props.invoices.total > Math.min(...props.pageSizes.options)
    );
}

/**
 * Row actions are otherwise a page full of identical "View" / "Edit" / "PDF"
 * links. Naming each one with its document makes them distinguishable in a
 * screen reader's element list, where they are read out of context.
 */
function actionLabel(action: string, invoice: Invoice): string {
    return `${action} ${invoice.type} ${invoice.invoice_number}`;
}

/**
 * A row action's tooltip, for the desktop's icon-only buttons. It repeats in
 * words what the icon shows; the button's own aria-label is what a screen
 * reader announces, so the tooltip is hidden from it. Shown on keyboard focus
 * as well as hover, and anchored to the right edge so the last column cannot
 * push it out of the table's scroll area.
 */
const tooltipClass =
    'pointer-events-none absolute right-0 bottom-full z-20 mb-1 hidden rounded-md bg-foreground px-2 py-1 text-xs font-medium whitespace-nowrap text-background shadow-sm md:group-focus-within/tip:block md:group-hover/tip:block';

/**
 * Paginator labels arrive as markup ("&laquo; Previous", "1"). They are still
 * rendered as-is so the chevrons show, but a link announced as just "1" says
 * nothing about where it goes, so numeric pages get a spoken label.
 */
function pageLinkLabel(label: string): string {
    const text = label
        .replace(/&laquo;|&raquo;|«|»/g, '')
        .replace(/<[^>]*>/g, '')
        .trim();

    return /^\d+$/.test(text) ? `Go to page ${text}` : text;
}

const tabs: { key: Tab; label: string }[] = [
    { key: 'all', label: 'All' },
    { key: 'invoice', label: 'Invoices' },
    { key: 'estimate', label: 'Estimates' },
];
</script>

<template>
    <AppLayout title="Invoices & Estimates">
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-xl leading-tight font-semibold text-foreground">
                    Invoices & Estimates
                </h2>
                <CreateDocumentActions :ai-drafting="aiDrafting" />
            </div>
        </template>

        <div class="px-4 sm:px-0">
            <InvoiceListSummary
                v-if="summary"
                :summary="summary"
                :current="currentFigure"
                class="mb-4"
                @show="showFigure"
            />

            <!-- Filter Tabs and Status -->
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div
                    role="group"
                    aria-label="Filter by document type"
                    class="flex flex-wrap gap-1 rounded-lg bg-secondary p-1"
                >
                    <button
                        v-for="tab in tabs"
                        :key="tab.key"
                        type="button"
                        :aria-pressed="activeTab === tab.key"
                        class="cursor-pointer rounded-md px-4 py-2 text-sm font-medium transition-colors"
                        :class="
                            activeTab === tab.key
                                ? 'bg-card text-foreground shadow-sm'
                                : 'text-soft-foreground hover:text-foreground'
                        "
                        @click="setTab(tab.key)"
                    >
                        {{ tab.label }}
                    </button>
                </div>

                <!--
                    Between the tabs and the status, and the one control that
                    grows: on a phone it wraps to a full-width row of its own.
                -->
                <div class="relative w-full sm:w-auto sm:min-w-64 sm:flex-1">
                    <label for="invoice-search" class="sr-only">
                        Search invoices and estimates
                    </label>
                    <Search
                        class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-faint-foreground"
                        aria-hidden="true"
                    />
                    <!-- The shared control, not the select's older classes:
                         it keeps 16px on a touch screen, so tapping it does
                         not zoom the page on an iPhone. -->
                    <Input
                        id="invoice-search"
                        v-model="searchQuery"
                        type="search"
                        enterkeyhint="search"
                        autocomplete="off"
                        placeholder="Search number, customer, notes or amount"
                        class="pl-9"
                    />
                </div>

                <label for="status-filter" class="sr-only">
                    Filter by status
                </label>
                <select
                    id="status-filter"
                    v-model="statusFilter"
                    class="w-full max-w-full rounded-md border-input text-sm shadow-sm focus:border-ring focus:ring-ring sm:w-auto"
                    @change="onStatusChange"
                >
                    <option value="">All Statuses</option>
                    <option
                        v-for="(label, value) in statusOptions"
                        :key="value"
                        :value="value"
                    >
                        {{ label }}
                    </option>
                </select>

                <label for="sort-order" class="sr-only md:hidden">
                    Sort by
                </label>
                <!-- The shared control: 16px on a touch screen, so tapping
                     it does not zoom the page on an iPhone. -->
                <Select id="sort-order" v-model="sortChoice" class="md:hidden">
                    <option
                        v-for="option in sortOptions"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </option>
                </Select>
            </div>

            <InvoiceListFilters
                :model-value="listFilters"
                :options="filterOptions"
                class="mb-4"
                @update:model-value="onListFiltersChange"
            >
                <Button
                    v-if="hasActiveFilters"
                    type="button"
                    variant="ghost"
                    size="sm"
                    class="text-muted-foreground hover:text-foreground"
                    @click="clearFilters"
                >
                    Clear filters
                </Button>
            </InvoiceListFilters>

            <!--
                One table at every width. Below md it is restyled rather than
                swapped for a second card list: each row becomes a two-column
                card (who and what on the left, money and status on the right),
                so a phone shows every document without scrolling sideways, and
                there is still only one set of links for tests and screen
                readers to find. Every desktop class sits behind md:.
            -->
            <div
                tabindex="-1"
                aria-label="Invoices and estimates list"
                class="overflow-x-auto rounded-xl border border-border bg-card shadow-sm focus:ring-2 focus:ring-ring focus:outline-none"
            >
                <table
                    class="block w-full divide-y divide-border md:table md:min-w-full"
                >
                    <caption class="sr-only">
                        Invoices and estimates
                    </caption>
                    <thead class="hidden bg-muted/60 md:table-header-group">
                        <tr>
                            <th
                                scope="col"
                                :aria-sort="ariaSort('number')"
                                class="px-4 py-2.5 text-left text-xs font-medium text-muted-foreground"
                            >
                                <ListSortButton
                                    label="Number"
                                    :active="sortColumn === 'number'"
                                    :direction="sortDirection"
                                    @sort="sortBy('number')"
                                />
                            </th>
                            <th
                                scope="col"
                                class="px-4 py-2.5 text-left text-xs font-medium text-muted-foreground"
                            >
                                Customer
                            </th>
                            <th
                                scope="col"
                                :aria-sort="ariaSort('total')"
                                class="px-4 py-2.5 text-right text-xs font-medium text-muted-foreground"
                            >
                                <ListSortButton
                                    label="Total"
                                    :active="sortColumn === 'total'"
                                    :direction="sortDirection"
                                    @sort="sortBy('total')"
                                />
                            </th>
                            <th
                                scope="col"
                                class="px-4 py-2.5 text-left text-xs font-medium text-muted-foreground"
                            >
                                Status
                            </th>
                            <!--
                                The column shows both dates, the issue date
                                over the due date, so it sorts by either. One
                                aria-sort covers the cell; each button says
                                for itself whether it is the one sorting.
                            -->
                            <th
                                scope="col"
                                :aria-sort="ariaSort('issued', 'due')"
                                class="px-4 py-2.5 text-left text-xs font-medium text-muted-foreground"
                            >
                                <span class="inline-flex items-center gap-3">
                                    <ListSortButton
                                        label="Date"
                                        :active="sortColumn === 'issued'"
                                        :direction="sortDirection"
                                        @sort="sortBy('issued')"
                                    />
                                    <ListSortButton
                                        label="Due"
                                        :active="sortColumn === 'due'"
                                        :direction="sortDirection"
                                        @sort="sortBy('due')"
                                    />
                                </span>
                            </th>
                            <th
                                scope="col"
                                class="px-4 py-2.5 text-right text-xs font-medium text-muted-foreground"
                            >
                                Actions
                            </th>
                        </tr>
                    </thead>
                    <!--
                        Desktop rows are padded from here rather than on each
                        cell: py-2.5 instead of the cells' own md:py-4, which
                        left each row about 86px tall for two lines of text.
                        The phone card keeps its own spacing.
                    -->
                    <tbody
                        class="block divide-y divide-border bg-card md:table-row-group md:[&>tr>td]:py-2.5"
                    >
                        <tr
                            v-for="invoice in invoices.data"
                            :key="invoice.id"
                            class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-2 px-4 py-3 hover:bg-muted/40 md:table-row md:p-0"
                        >
                            <td
                                class="col-start-1 row-start-1 whitespace-nowrap md:px-4 md:py-4"
                            >
                                <!--
                                    The number is how a row is identified, so it
                                    is also how the document opens. Reading an
                                    invoice previously meant the Edit link --
                                    a form, for a question that only needed
                                    looking at it.
                                -->
                                <Link
                                    :href="`/invoices/${invoice.id}`"
                                    class="text-sm font-medium text-foreground hover:text-primary-soft-foreground hover:underline"
                                    :aria-label="actionLabel('Open', invoice)"
                                >
                                    {{ invoice.invoice_number }}
                                </Link>
                                <!--
                                    Outside the link, not inside it: the link's
                                    aria-label already names the type, and a
                                    badge swallowed by it would be read twice.

                                    Estimates only. Invoices are most of the
                                    list and their INV number already says
                                    what they are, so an "Invoice" pill on
                                    every row was noise; the exception is
                                    what is worth marking.
                                -->
                                <div
                                    v-if="invoice.type === 'estimate'"
                                    class="mt-1"
                                >
                                    <Badge variant="infoSoft">Estimate</Badge>
                                </div>
                            </td>
                            <!--
                                The one column that takes the table's spare
                                width (md:w-full), with md:max-w-0 so its text
                                wraps or truncates inside that width instead of
                                stretching the table. Every other column is
                                nowrap and sized to its content, so the room
                                they do not need goes to the names, which were
                                cut at 220px while the date column sat half
                                empty.
                            -->
                            <td
                                class="col-start-1 row-start-2 min-w-0 text-sm text-muted-foreground md:w-full md:max-w-0 md:min-w-48 md:px-4 md:py-4"
                            >
                                <!--
                                    The second way into the document, and the
                                    one people actually aim at: the number is
                                    precise but the customer and the subject
                                    are what a row is scanned for. Both lines
                                    sit inside the link, so its accessible name
                                    reads as the document rather than as a
                                    repeat of the number beside it.
                                -->
                                <Link
                                    :href="`/invoices/${invoice.id}`"
                                    class="group/customer block"
                                >
                                    <!-- Who the document is for is what a row
                                         is scanned by, so the name is the
                                         primary text and may take two lines
                                         before it is cut; the full name stays
                                         on `title`. -->
                                    <div
                                        class="line-clamp-2 text-foreground group-hover/customer:text-primary-soft-foreground"
                                        :title="invoice.customer?.name ?? 'N/A'"
                                    >
                                        {{ invoice.customer?.name ?? 'N/A' }}
                                    </div>
                                    <!-- Secondary, and one line: a subject can
                                         run to a paragraph, and the row should
                                         stay a predictable height. Full text
                                         stays on `title` for hover and
                                         assistive tech. -->
                                    <div
                                        v-if="invoice.subject"
                                        data-slot="subject"
                                        class="mt-0.5 truncate text-xs text-muted-foreground"
                                        :title="invoice.subject"
                                    >
                                        {{ invoice.subject }}
                                    </div>
                                </Link>
                            </td>
                            <td
                                class="col-start-2 row-start-1 text-right whitespace-nowrap md:px-4 md:py-4"
                            >
                                <div
                                    class="text-sm font-medium text-foreground"
                                >
                                    <MoneyDisplay
                                        :amount="invoice.total"
                                        :currency="invoice.currency"
                                    />
                                </div>
                                <div
                                    v-if="invoice.tax > 0"
                                    class="text-xs text-muted-foreground"
                                >
                                    Tax:
                                    <MoneyDisplay
                                        :amount="invoice.tax"
                                        :currency="invoice.currency"
                                    />
                                </div>
                                <!--
                                    Only when it differs from the total. On a
                                    part-paid document the total overstates what
                                    is actually collectable, and that was the
                                    only figure this column showed.
                                -->
                                <div
                                    v-if="showsBalance(invoice)"
                                    class="text-xs font-medium text-warning"
                                >
                                    Due:
                                    <MoneyDisplay
                                        :amount="invoice.remaining_balance!"
                                        :currency="invoice.currency"
                                    />
                                </div>
                            </td>
                            <td
                                class="col-start-2 row-span-2 row-start-2 text-right whitespace-nowrap md:px-4 md:py-4 md:text-left"
                            >
                                <StatusBadge :status="invoice.status" />
                                <!--
                                    Shown under the document status rather than in a
                                    column of its own: the Actions column here was
                                    clipped once already (f6550132) and a seventh
                                    column would put it back at the edge.
                                -->
                                <!--
                                    "Overdue" is not a status -- it is derived
                                    from due_at -- so the badge alone showed an
                                    invoice months late as plainly "Sent".
                                    The due date itself is not late yet: it
                                    reads "Due today" in amber, not red.
                                -->
                                <div
                                    v-if="
                                        invoice.is_overdue ||
                                        invoice.is_due_today
                                    "
                                    class="mt-1 text-xs font-medium"
                                    :class="
                                        invoice.is_overdue
                                            ? 'text-destructive'
                                            : 'text-warning'
                                    "
                                >
                                    {{ overdueLabel(invoice) }}
                                </div>
                                <div
                                    v-if="sendState(invoice)"
                                    class="mt-1 text-xs"
                                    :class="sendState(invoice)!.class"
                                >
                                    {{ sendState(invoice)!.label }}
                                </div>
                            </td>
                            <td
                                class="col-start-1 row-start-3 text-sm whitespace-nowrap text-muted-foreground md:table-cell md:px-4 md:py-4"
                                :class="{
                                    hidden:
                                        !invoice.issued_at && !invoice.due_at,
                                }"
                            >
                                <!-- A draft has no issue date yet. The table
                                     keeps its "-" to hold the column; on a
                                     phone it would be a lone dash in the card. -->
                                <span
                                    :class="{
                                        'hidden md:inline': !invoice.issued_at,
                                    }"
                                    >{{ formatDate(invoice.issued_at) }}</span
                                >
                                <!--
                                    The issue date was the only one shown, but
                                    the due date is the one that decides whether
                                    an invoice needs chasing.
                                -->
                                <div
                                    v-if="invoice.due_at"
                                    class="text-xs text-faint-foreground"
                                >
                                    Due {{ formatDate(invoice.due_at) }}
                                </div>
                            </td>
                            <td
                                class="col-span-2 row-start-4 text-sm whitespace-nowrap md:px-4 md:py-4 md:text-right"
                            >
                                <!--
                                    Six coloured links per row, repeated down
                                    the page, made the list read as a control
                                    panel rather than a list of documents.
                                    Opening, editing, sending, converting and
                                    deleting all belong to one document, so
                                    they live on that document's page; the
                                    number in the first column is the way in.

                                    What is left is the pair that are useful
                                    *without* opening anything: the PDF a row
                                    is often chased for, and the duplicate that
                                    starts the next document from this one.
                                    The PDF goes through the signed-in download
                                    route: the public one needs a signed share
                                    link, which a row does not carry.
                                    An overdue row also offers a reminder, which
                                    opens on the document's page.

                                    On a desktop each action is an icon in a
                                    slot of its own. As words they were a ragged
                                    run of different widths, and on a phone,
                                    where they start from the left, an overdue
                                    card's extra "Remind" pushed PDF and
                                    Duplicate along. Remind now comes last, and
                                    on a desktop keeps its slot when a row has
                                    nothing to chase, so nothing moves at either
                                    width. A phone keeps the words beside the
                                    icons: there is no hover to explain an icon,
                                    and a card has room for them.
                                -->
                                <!-- Flush left on a phone: -ml-3 takes back
                                     the ghost buttons' own padding so their
                                     text lines up with the card's. -->
                                <div
                                    class="-ml-3 flex items-center gap-1 md:ml-0 md:justify-end"
                                >
                                    <span class="group/tip relative">
                                        <Button
                                            as="a"
                                            variant="ghost"
                                            size="sm"
                                            class="text-muted-foreground hover:text-foreground md:size-8 md:px-0"
                                            :href="download.url(invoice.id)"
                                            :aria-label="`Download PDF of ${invoice.type} ${invoice.invoice_number}`"
                                        >
                                            <Download aria-hidden="true" />
                                            <span class="md:hidden">PDF</span>
                                        </Button>
                                        <span
                                            aria-hidden="true"
                                            :class="tooltipClass"
                                            >Download PDF</span
                                        >
                                    </span>
                                    <!-- Opens a pre-filled create form; nothing
                                         is saved until the user submits it. -->
                                    <span
                                        v-if="can('create')"
                                        class="group/tip relative"
                                    >
                                        <Button
                                            as="a"
                                            variant="ghost"
                                            size="sm"
                                            class="text-muted-foreground hover:text-foreground md:size-8 md:px-0"
                                            :href="`/invoices/${invoice.id}/duplicate`"
                                            :aria-label="
                                                actionLabel(
                                                    'Duplicate',
                                                    invoice,
                                                )
                                            "
                                        >
                                            <Copy aria-hidden="true" />
                                            <span class="md:hidden"
                                                >Duplicate</span
                                            >
                                        </Button>
                                        <span
                                            aria-hidden="true"
                                            :class="tooltipClass"
                                            >Duplicate</span
                                        >
                                    </span>
                                    <span
                                        v-if="
                                            invoice.is_overdue &&
                                            invoice.can_remind &&
                                            can('update')
                                        "
                                        class="group/tip relative"
                                    >
                                        <Button
                                            :as="Link"
                                            variant="ghost"
                                            size="sm"
                                            class="text-muted-foreground hover:text-foreground md:size-8 md:px-0"
                                            :href="`/invoices/${invoice.id}?remind=1`"
                                            :aria-label="
                                                actionLabel('Remind', invoice)
                                            "
                                        >
                                            <Bell aria-hidden="true" />
                                            <span class="md:hidden"
                                                >Remind</span
                                            >
                                        </Button>
                                        <span
                                            aria-hidden="true"
                                            :class="tooltipClass"
                                            >Send a reminder</span
                                        >
                                    </span>
                                    <!-- The empty slot. Only someone who
                                         could remind needs it: for anyone
                                         else no row has the bell. -->
                                    <span
                                        v-else-if="can('update')"
                                        aria-hidden="true"
                                        data-slot="remind-placeholder"
                                        class="hidden size-8 md:block"
                                    />
                                </div>
                            </td>
                        </tr>
                        <tr
                            v-if="invoices.data.length === 0 && isFiltered"
                            class="block md:table-row"
                        >
                            <!--
                                "No documents yet, create your first" is wrong
                                when there are documents and none matched.
                            -->
                            <td
                                colspan="6"
                                class="block px-6 py-12 text-center md:table-cell"
                            >
                                <h3
                                    class="text-sm font-semibold text-foreground"
                                >
                                    <template v-if="hasAppliedFilters">
                                        No documents match these filters
                                    </template>
                                    <template v-else>
                                        No documents match
                                    </template>
                                </h3>
                                <p class="mt-1 text-sm text-muted-foreground">
                                    <template v-if="filters.search">
                                        Nothing matches “{{ filters.search }}”
                                        here. Check the spelling, or try the
                                        number, the customer or the amount.
                                    </template>
                                    <template v-else>
                                        No document meets all of them at once.
                                        Clear the filters to see every document.
                                    </template>
                                </p>
                                <div
                                    class="mt-4 flex flex-wrap justify-center gap-3"
                                >
                                    <Button
                                        v-if="filters.search"
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        @click="clearSearch"
                                    >
                                        Clear search
                                    </Button>
                                    <Button
                                        v-if="hasAppliedFilters"
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        @click="clearFilters"
                                    >
                                        Clear filters
                                    </Button>
                                </div>
                            </td>
                        </tr>
                        <tr
                            v-if="invoices.data.length === 0 && !isFiltered"
                            class="block md:table-row"
                        >
                            <td
                                colspan="6"
                                class="block px-6 py-12 text-center md:table-cell"
                            >
                                <svg
                                    class="mx-auto h-12 w-12 text-faint-foreground"
                                    aria-hidden="true"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                    stroke-width="1"
                                    stroke="currentColor"
                                >
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z"
                                    />
                                </svg>
                                <h3
                                    class="mt-2 text-sm font-semibold text-foreground"
                                >
                                    No documents yet
                                </h3>
                                <p class="mt-1 text-sm text-muted-foreground">
                                    Get started by creating your first invoice
                                    or estimate.
                                </p>
                                <div
                                    v-if="can('create')"
                                    class="mt-4 flex justify-center gap-3"
                                >
                                    <a
                                        href="/invoices/create"
                                        class="rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground shadow-sm hover:bg-primary/90"
                                        >Create Invoice</a
                                    >
                                    <AiDraftButton v-if="aiDrafting" />
                                    <a
                                        href="/estimates/create"
                                        class="rounded-md bg-success px-4 py-2 text-sm font-medium text-success-foreground shadow-sm hover:bg-success/90"
                                        >Create Estimate</a
                                    >
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>

                <!-- Pagination -->
                <nav
                    v-if="showsFooter()"
                    aria-label="Pagination"
                    class="flex flex-wrap items-center justify-between gap-3 border-t border-border bg-card px-4 py-3 sm:px-6"
                >
                    <div class="flex items-center gap-4">
                        <p class="hidden text-sm text-soft-foreground sm:block">
                            Showing page
                            <span class="font-medium">{{
                                invoices.current_page
                            }}</span>
                            of
                            <span class="font-medium">{{
                                invoices.last_page
                            }}</span>
                            ({{ invoices.total }} total)
                        </p>
                        <div class="flex items-center gap-2">
                            <label
                                for="per-page"
                                class="text-sm whitespace-nowrap text-soft-foreground"
                            >
                                Rows per page
                            </label>
                            <select
                                id="per-page"
                                v-model.number="perPage"
                                class="rounded-md border-input py-1 pr-8 pl-2 text-sm shadow-sm focus:border-ring focus:ring-ring"
                                @change="onPerPageChange"
                            >
                                <option
                                    v-for="size in pageSizes.options"
                                    :key="size"
                                    :value="size"
                                >
                                    {{ size }}
                                </option>
                            </select>
                        </div>
                    </div>
                    <div
                        v-if="invoices.last_page > 1"
                        class="flex flex-1 justify-between gap-2 sm:justify-end"
                    >
                        <template
                            v-for="link in invoices.links"
                            :key="link.label"
                        >
                            <Link
                                v-if="link.url"
                                :href="link.url"
                                :aria-current="link.active ? 'page' : undefined"
                                :aria-label="pageLinkLabel(link.label)"
                                class="relative inline-flex items-center rounded-md border px-4 py-2 text-sm font-medium"
                                :class="
                                    link.active
                                        ? 'border-primary bg-primary-soft/50 text-primary'
                                        : 'border-input bg-card text-soft-foreground hover:bg-muted'
                                "
                                v-html="link.label"
                            />
                            <span
                                v-else
                                class="relative inline-flex items-center rounded-md border border-border bg-secondary px-4 py-2 text-sm font-medium text-faint-foreground"
                                v-html="link.label"
                            />
                        </template>
                    </div>
                </nav>
            </div>

            <!--
                Trash is visited rarely, and usually by someone scrolling for a
                document that is not in the list, so it is linked from under the
                list rather than from among the header's create actions. It only
                appears once there is something in it.
            -->
            <p
                v-if="trashedCount > 0"
                class="mt-4 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-muted-foreground"
            >
                <Trash2 class="size-4" aria-hidden="true" />
                <span
                    >{{ trashedCount }} deleted
                    {{ trashedCount === 1 ? 'document' : 'documents' }}</span
                >
                <span aria-hidden="true">&middot;</span>
                <Link
                    :href="trash.url()"
                    class="font-medium text-soft-foreground underline underline-offset-2 hover:text-foreground"
                    >Open Trash</Link
                >
            </p>
        </div>
    </AppLayout>
</template>
