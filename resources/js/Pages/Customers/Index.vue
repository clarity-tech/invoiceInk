<script setup lang="ts">
import { Link, useForm, router } from '@inertiajs/vue3';
import { Loader2, MessageCircle, Trash2 } from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import ConfirmationModal from '@/Components/ConfirmationModal.vue';
import { customerFormDialog } from '@/Components/lazyDialogs';
import MoneyDisplay from '@/Components/MoneyDisplay.vue';
import { DropdownMenu, DropdownMenuItem } from '@/Components/ui/dropdown-menu';
import { useLazyDialog } from '@/composables/useLazyDialog';
import { formatLocationSummary } from '@/composables/useLocationFormat';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/Layouts/AppLayout.vue';
import { trash } from '@/routes/customers';
import { index as invoiceList } from '@/routes/invoices';
import type { Customer, CustomerOwed, Contact } from '@/types';

const { can } = usePermissions();

/**
 * A customer as the list receives it: with a location count, and a WhatsApp
 * link that the server sets only for a phone that can be a mobile.
 */
type ListedCustomer = Customer & {
    locations_count: number;
    /** One entry per currency; empty when they owe nothing. */
    owed?: CustomerOwed[];
    whatsapp_url?: string | null;
};

interface PaginatedCustomers {
    data: ListedCustomer[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    links: { url: string | null; label: string; active: boolean }[];
}

const props = defineProps<{
    customers: PaginatedCustomers;
    currencies: Record<string, string>;
    countries: Record<string, string>;
    countryNames: Record<string, string>;
    taxLabels: Record<string, string>;
    defaultPhoneCountry?: string | null;
    indianStates: Record<string, string>;
    gstTreatments: Record<string, string>;
    filters: { search: string };
    /** How many of the organization's customers are in Trash. */
    trashedCount?: number;
}>();

const isMounted = ref(false);

// Focus lands here after a confirmed delete: the row that opened the
// dialog is removed, so the dialog cannot hand focus back to it.
const listRegion = ref<HTMLElement | null>(null);
onMounted(() => {
    isMounted.value = true;
});

/**
 * Search runs on the server so it spans every page, not just the ten rows the
 * current page happens to hold. Debounced so typing does not fire a request per
 * keystroke; `preserveState` keeps the input focused across the round trip.
 */
const searchQuery = ref(props.filters.search ?? '');

let searchTimeout: ReturnType<typeof setTimeout> | undefined;

watch(searchQuery, (value) => {
    // Skip when the box already agrees with the server, which is the case for
    // the props-driven sync below. Without this, restoring the input would fire
    // a redundant request for results the page is already showing.
    if (value.trim() === (props.filters.search ?? '')) {
        return;
    }

    clearTimeout(searchTimeout);

    searchTimeout = setTimeout(() => {
        router.get('/customers', value.trim() ? { search: value.trim() } : {}, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['customers', 'filters'],
        });
    }, 300);
});

// Inertia reuses this component for same-page visits, so setup does not re-run.
// Navigating back to an unfiltered /customers would otherwise leave the previous
// term sitting in the box above a full, unfiltered list.
watch(
    () => props.filters.search,
    (value) => {
        searchQuery.value = value ?? '';
    },
);

onUnmounted(() => {
    clearTimeout(searchTimeout);
});

const showForm = ref(false);

// The form's phone field carries libphonenumber, so it loads on first use
// rather than with the listing. See useLazyDialog.
const CustomerForm = customerFormDialog.component;
const formDialog = useLazyDialog(customerFormDialog);

const form = useForm({
    name: '',
    phone: '',
    phone_country: '',
    currency: 'INR',
    place_of_supply: '',
    gst_treatment: 'domestic',
    contacts: [{ name: '', email: '' }] as Contact[],
});

function openCreate() {
    formDialog.open(() => {
        form.reset();
        form.contacts = [{ name: '', email: '' }];
        form.clearErrors();
        showForm.value = true;
    }, 'create');
}

// Editing happens on the customer's own page, which the name links to.
function submitCustomer() {
    form.post('/customers', {
        // Creating redirects to the new customer's detail page so the
        // "now add a location" prompt is actionable. Scroll is only worth
        // preserving when validation sends us back to this same listing.
        preserveScroll: 'errors',
        onSuccess: () => {
            showForm.value = false;
        },
    });
}

function cancelForm() {
    showForm.value = false;
}

// Delete state
const confirmingDelete = ref(false);
const customerToDelete = ref<Customer | null>(null);

function confirmDelete(customer: Customer) {
    customerToDelete.value = customer;
    confirmingDelete.value = true;
}

/**
 * Names the customer, because the menu that opened the dialog is gone by now
 * and nothing else on screen says which row is about to go.
 */
const trashMessage = computed(
    () =>
        `${customerToDelete.value?.name ?? 'This customer'} moves to Trash, where you can restore them. Deleting a customer for good is a separate step taken from there.`,
);

const deleting = ref(false);

function deleteCustomer() {
    if (!customerToDelete.value) {
        return;
    }

    const id = customerToDelete.value.id;

    confirmingDelete.value = false;
    customerToDelete.value = null;
    deleting.value = true;

    // Optimistic: remove from list immediately, auto-reverts on failure
    router
        .optimistic((props: any) => ({
            customers: {
                ...props.customers,
                data: props.customers.data.filter((c: any) => c.id !== id),
                total: Math.max(0, props.customers.total - 1),
            },
            // So the Trash line under the list appears with the row's removal.
            trashedCount: (props.trashedCount ?? 0) + 1,
        }))
        .delete(`/customers/${id}`, {
            preserveScroll: true,
            onFinish: () => {
                deleting.value = false;
            },
        });
}

/** The invoice list showing exactly the invoices behind an overdue figure. */
function overdueInvoices(customer: Customer, balance: CustomerOwed): string {
    return invoiceList.url({
        query: {
            type: 'invoice',
            customer: customer.id,
            currency: balance.currency,
            overdue: 1,
        },
    });
}

function primaryEmail(customer: Customer): string {
    return customer.emails?.[0]?.email ?? '';
}

/** "City, State" of the primary location, or '' when there is none to show. */
function primaryLocationSummary(customer: ListedCustomer): string {
    const loc = customer.primary_location;

    return loc ? formatLocationSummary(loc, props.countryNames) : '';
}

function countLocations(count: number): string {
    return `${count} ${count === 1 ? 'location' : 'locations'}`;
}

/**
 * The line under the primary address. Most customers have one location, so a
 * "1 location" line under every row said nothing; only extra locations are
 * worth a line. Without a primary address to show there is nothing to be
 * "more" than, and the main line gives the count instead.
 */
function otherLocations(customer: ListedCustomer): string {
    const others = customer.locations_count - 1;

    if (others < 1 || !primaryLocationSummary(customer)) {
        return '';
    }

    return `+${others} more ${others === 1 ? 'location' : 'locations'}`;
}
</script>

<template>
    <AppLayout title="Customers">
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl leading-tight font-semibold text-foreground">
                    Customers
                </h2>
                <div class="flex gap-2">
                    <button
                        v-if="can('create')"
                        type="button"
                        class="cursor-pointer rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground shadow-sm hover:bg-primary/90"
                        :aria-busy="formDialog.opening === 'create'"
                        v-on="formDialog.intent"
                        @click="openCreate"
                    >
                        <Loader2
                            v-if="formDialog.opening === 'create'"
                            class="mr-1.5 -ml-0.5 inline size-4 animate-spin align-[-3px]"
                            aria-hidden="true"
                        />
                        Add Customer
                    </button>
                </div>
            </div>
        </template>

        <div class="px-4 sm:px-0">
            <!-- Search -->
            <div class="mb-4">
                <div class="relative max-w-sm">
                    <svg
                        class="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-faint-foreground"
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke-width="1.5"
                        stroke="currentColor"
                    >
                        <path
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z"
                        />
                    </svg>
                    <input
                        v-model="searchQuery"
                        type="text"
                        placeholder="Search by name, email, or phone..."
                        class="block w-full rounded-md border-input pl-10 text-sm shadow-sm focus:border-ring focus:ring-ring"
                    />
                </div>
            </div>

            <!-- Customer Form Modal -->
            <Teleport v-if="isMounted && showForm" to="body">
                <div class="fixed inset-0 z-50 overflow-y-auto">
                    <div
                        class="flex min-h-screen items-end justify-center px-4 pt-4 pb-20 text-center sm:block sm:p-0"
                    >
                        <div
                            class="fixed inset-0 bg-overlay transition-opacity"
                            @click="cancelForm"
                        />
                        <span
                            class="hidden sm:inline-block sm:h-screen sm:align-middle"
                            aria-hidden="true"
                            >&#8203;</span
                        >
                        <div
                            class="relative inline-block transform overflow-hidden rounded-lg bg-card text-left align-bottom shadow-xl transition-all sm:my-8 sm:w-full sm:max-w-xl sm:align-middle"
                            role="dialog"
                            aria-modal="true"
                            aria-label="Add Customer"
                        >
                            <div class="bg-card px-4 pt-5 pb-4 sm:p-6">
                                <h3
                                    class="mb-4 text-lg leading-6 font-medium text-foreground"
                                >
                                    Add Customer
                                </h3>
                                <CustomerForm
                                    :form="form"
                                    :currencies="currencies"
                                    :countries="countries"
                                    :is-editing="false"
                                    :default-country="
                                        defaultPhoneCountry ?? 'US'
                                    "
                                    :indian-states="indianStates"
                                    :gst-treatments="gstTreatments"
                                    @submit="submitCustomer"
                                    @cancel="cancelForm"
                                />
                            </div>
                        </div>
                    </div>
                </div>
            </Teleport>

            <!--
                Customer Table. One table at every width: below md each row is
                restyled into a card (name and actions on top, contact details
                under them) instead of a table that scrolls sideways on a
                phone. Every desktop class sits behind md:.
            -->
            <div
                ref="listRegion"
                tabindex="-1"
                aria-label="Customers list"
                class="overflow-x-auto rounded-xl border border-border bg-card shadow-sm focus:ring-2 focus:ring-ring focus:outline-none"
            >
                <table
                    class="block w-full divide-y divide-border md:table md:min-w-full"
                >
                    <thead class="hidden bg-muted/60 md:table-header-group">
                        <tr>
                            <!-- Below xl the currency column gives its room
                                 to what is owed (those amounts carry their
                                 own symbol), and below lg the location does.
                                 Both stay on the customer's page. -->
                            <!-- The name is what people scan for, so it
                                 gets the widest column and wraps to two
                                 lines before anything is cut off. Email
                                 and location truncate (with the full text
                                 in a title) at narrower caps below xl, so
                                 they give way to it on smaller screens. -->
                            <th
                                class="w-[30%] px-4 py-2.5 text-left text-xs font-medium text-muted-foreground"
                            >
                                Name
                            </th>
                            <th
                                class="px-4 py-2.5 text-left text-xs font-medium text-muted-foreground"
                            >
                                Email
                            </th>
                            <th
                                class="px-4 py-2.5 text-left text-xs font-medium text-muted-foreground"
                            >
                                Phone
                            </th>
                            <th
                                class="hidden px-4 py-2.5 text-left text-xs font-medium text-muted-foreground xl:table-cell"
                            >
                                Currency
                            </th>
                            <th
                                class="hidden px-4 py-2.5 text-left text-xs font-medium text-muted-foreground lg:table-cell"
                            >
                                Location
                            </th>
                            <th
                                class="px-4 py-2.5 text-right text-xs font-medium text-muted-foreground"
                            >
                                Owes
                            </th>
                            <th
                                class="px-4 py-2.5 text-right text-xs font-medium text-muted-foreground"
                            >
                                Actions
                            </th>
                        </tr>
                    </thead>
                    <tbody
                        class="block divide-y divide-border bg-card md:table-row-group"
                    >
                        <template
                            v-for="customer in customers.data"
                            :key="customer.id"
                        >
                            <tr
                                class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-1 px-4 py-3 hover:bg-muted/40 md:table-row md:p-0"
                            >
                                <td
                                    class="col-start-1 row-start-1 min-w-0 text-sm font-medium text-foreground md:px-4 md:py-4"
                                >
                                    <Link
                                        :href="`/customers/${customer.id}`"
                                        class="line-clamp-2 break-words text-primary hover:text-primary-soft-foreground"
                                        :title="customer.name"
                                    >
                                        {{ customer.name }}
                                    </Link>
                                </td>
                                <!-- An empty cell would leave a gap in the
                                     card, so a phone drops it; the table
                                     keeps it to hold its column. -->
                                <td
                                    class="col-start-1 row-start-2 min-w-0 text-sm text-muted-foreground md:table-cell md:px-4 md:py-4"
                                    :class="{
                                        hidden: !primaryEmail(customer),
                                    }"
                                >
                                    <a
                                        v-if="primaryEmail(customer)"
                                        :href="`mailto:${primaryEmail(customer)}`"
                                        class="block truncate rounded-sm underline-offset-2 hover:text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none md:max-w-32 lg:max-w-40 xl:max-w-60"
                                        :title="primaryEmail(customer)"
                                    >
                                        {{ primaryEmail(customer) }}
                                    </a>
                                    <template v-else>
                                        <span
                                            class="text-faint-foreground"
                                            aria-hidden="true"
                                            >&mdash;</span
                                        >
                                        <span class="sr-only">No email</span>
                                    </template>
                                </td>
                                <td
                                    class="col-start-1 row-start-3 text-sm whitespace-nowrap text-muted-foreground md:table-cell md:px-4 md:py-4"
                                    :class="{
                                        hidden: !customer.phone,
                                    }"
                                >
                                    <div
                                        v-if="customer.phone"
                                        class="flex items-center gap-1"
                                    >
                                        <a
                                            :href="`tel:${customer.phone}`"
                                            class="rounded-sm underline-offset-2 hover:text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        >
                                            {{
                                                customer.formatted_phone ??
                                                customer.phone
                                            }}
                                        </a>
                                        <!-- WhatsApp is how many of these
                                             customers are reached, and wa.me
                                             opens a chat without saving the
                                             number first. The server leaves
                                             the link out for landlines. -->
                                        <a
                                            v-if="customer.whatsapp_url"
                                            :href="customer.whatsapp_url"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            :aria-label="`Chat with ${customer.name} on WhatsApp`"
                                            title="Chat on WhatsApp"
                                            class="-my-1 inline-flex size-7 shrink-0 items-center justify-center rounded-md text-faint-foreground transition-colors hover:bg-success-soft hover:text-success-soft-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        >
                                            <MessageCircle
                                                class="size-4"
                                                aria-hidden="true"
                                            />
                                        </a>
                                    </div>
                                    <template v-else>
                                        <span
                                            class="text-faint-foreground"
                                            aria-hidden="true"
                                            >&mdash;</span
                                        >
                                        <span class="sr-only">No phone</span>
                                    </template>
                                </td>
                                <td
                                    class="col-start-2 row-start-2 text-right text-sm whitespace-nowrap text-muted-foreground md:hidden md:px-4 md:py-4 md:text-left xl:table-cell"
                                >
                                    {{ customer.currency ?? '-' }}
                                </td>
                                <td
                                    class="col-span-2 row-start-4 min-w-0 text-sm text-muted-foreground md:hidden md:px-4 md:py-4 lg:table-cell"
                                >
                                    <div
                                        v-if="primaryLocationSummary(customer)"
                                        class="truncate md:max-w-40 xl:max-w-50"
                                        :title="
                                            primaryLocationSummary(customer)
                                        "
                                    >
                                        {{ primaryLocationSummary(customer) }}
                                    </div>
                                    <div
                                        v-else-if="customer.locations_count > 0"
                                    >
                                        {{
                                            countLocations(
                                                customer.locations_count,
                                            )
                                        }}
                                    </div>
                                    <!-- A customer can have no location
                                         yet; it is added on the detail page
                                         the name links to. -->
                                    <div v-else class="text-faint-foreground">
                                        No locations yet
                                    </div>
                                    <div
                                        v-if="otherLocations(customer)"
                                        class="mt-1 text-xs text-faint-foreground"
                                    >
                                        {{ otherLocations(customer) }}
                                    </div>
                                </td>
                                <!-- Never added across currencies. The
                                     overdue part is within the figure above
                                     it, save for a draft past its due date. -->
                                <td
                                    class="col-start-2 row-start-3 text-right text-sm whitespace-nowrap tabular-nums md:table-cell md:px-4 md:py-4"
                                    :class="{ hidden: !customer.owed?.length }"
                                >
                                    <div
                                        v-for="balance in customer.owed"
                                        :key="balance.currency"
                                        :data-testid="`owed-${balance.currency}`"
                                        class="not-first:mt-1.5"
                                    >
                                        <div class="text-foreground">
                                            <!-- A card has no column
                                                 header to say what the
                                                 figure is. -->
                                            <span
                                                class="mr-1 text-xs text-muted-foreground md:sr-only"
                                                >Owes</span
                                            >
                                            <MoneyDisplay
                                                :amount="balance.outstanding"
                                                :currency="balance.currency"
                                            />
                                        </div>
                                        <Link
                                            v-if="balance.overdue > 0"
                                            :href="
                                                overdueInvoices(
                                                    customer,
                                                    balance,
                                                )
                                            "
                                            class="rounded-sm text-xs text-destructive underline-offset-2 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        >
                                            <MoneyDisplay
                                                :amount="balance.overdue"
                                                :currency="balance.currency"
                                            />
                                            overdue
                                        </Link>
                                    </div>
                                    <template v-if="!customer.owed?.length">
                                        <span
                                            class="text-faint-foreground"
                                            aria-hidden="true"
                                            >&mdash;</span
                                        >
                                        <span class="sr-only"
                                            >Owes nothing</span
                                        >
                                    </template>
                                </td>
                                <td
                                    class="col-start-2 row-start-1 text-sm whitespace-nowrap md:px-4 md:py-4"
                                >
                                    <!--
                                        Moving the customer to trash sits
                                        behind the menu rather than on every
                                        row. Editing happens on the
                                        customer's page, which the name links
                                        to. The negative margin keeps the
                                        larger tap target from making each
                                        row taller.
                                    -->
                                    <div
                                        class="-my-2 -mr-2 flex items-center justify-end gap-0.5 md:-my-1.5"
                                    >
                                        <DropdownMenu
                                            v-if="can('delete')"
                                            :label="`More actions for ${customer.name}`"
                                        >
                                            <DropdownMenuItem
                                                variant="destructive"
                                                @select="
                                                    confirmDelete(customer)
                                                "
                                            >
                                                <Trash2 aria-hidden="true" />
                                                Move to trash
                                            </DropdownMenuItem>
                                        </DropdownMenu>
                                    </div>
                                </td>
                            </tr>
                        </template>
                        <tr
                            v-if="customers.data.length === 0"
                            class="block md:table-row"
                        >
                            <td
                                colspan="7"
                                class="block px-4 py-12 text-center md:table-cell"
                            >
                                <template v-if="searchQuery">
                                    <svg
                                        class="mx-auto h-12 w-12 text-faint-foreground"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                        stroke-width="1"
                                        stroke="currentColor"
                                    >
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z"
                                        />
                                    </svg>
                                    <h3
                                        class="mt-2 text-sm font-semibold text-foreground"
                                    >
                                        No results found
                                    </h3>
                                    <p
                                        class="mt-1 text-sm text-muted-foreground"
                                    >
                                        No customers match "{{ searchQuery }}".
                                        Try a different search term.
                                    </p>
                                </template>
                                <template v-else>
                                    <svg
                                        class="mx-auto h-12 w-12 text-faint-foreground"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                        stroke-width="1"
                                        stroke="currentColor"
                                    >
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-4.5 0 2.625 2.625 0 0 1 4.5 0Zm-13.5 0a2.25 2.25 0 1 1-4.5 0 2.25 2.25 0 0 1 4.5 0Z"
                                        />
                                    </svg>
                                    <h3
                                        class="mt-2 text-sm font-semibold text-foreground"
                                    >
                                        No customers yet
                                    </h3>
                                    <p
                                        class="mt-1 text-sm text-muted-foreground"
                                    >
                                        Add your first customer to start
                                        creating invoices.
                                    </p>
                                    <div v-if="can('create')" class="mt-4">
                                        <button
                                            type="button"
                                            class="rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground shadow-sm hover:bg-primary/90"
                                            :aria-busy="
                                                formDialog.opening === 'create'
                                            "
                                            v-on="formDialog.intent"
                                            @click="openCreate"
                                        >
                                            <Loader2
                                                v-if="
                                                    formDialog.opening ===
                                                    'create'
                                                "
                                                class="mr-1.5 -ml-0.5 inline size-4 animate-spin align-[-3px]"
                                                aria-hidden="true"
                                            />
                                            Add Customer
                                        </button>
                                    </div>
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>

                <!-- Pagination -->
                <nav
                    v-if="customers.last_page > 1"
                    class="flex items-center justify-between border-t border-border bg-card px-4 py-3 sm:px-6"
                >
                    <div class="hidden sm:block">
                        <p class="text-sm text-soft-foreground">
                            Showing page
                            <span class="font-medium">{{
                                customers.current_page
                            }}</span>
                            of
                            <span class="font-medium">{{
                                customers.last_page
                            }}</span>
                            ({{ customers.total }} total)
                        </p>
                    </div>
                    <div
                        class="flex flex-1 justify-between gap-2 sm:justify-end"
                    >
                        <template
                            v-for="link in customers.links"
                            :key="link.label"
                        >
                            <button
                                v-if="link.url"
                                type="button"
                                class="relative inline-flex items-center rounded-md border px-4 py-2 text-sm font-medium"
                                :class="
                                    link.active
                                        ? 'border-primary bg-primary-soft/50 text-primary'
                                        : 'border-input bg-card text-soft-foreground hover:bg-muted'
                                "
                                @click="router.get(link.url!)"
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
                customer who is not in the list, so it is linked from under the
                list rather than from beside Add Customer. It only appears once
                there is something in it, as on the invoice list.
            -->
            <p
                v-if="(trashedCount ?? 0) > 0"
                class="mt-4 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-muted-foreground"
            >
                <Trash2 class="size-4" aria-hidden="true" />
                <span
                    >{{ trashedCount }} deleted
                    {{ trashedCount === 1 ? 'customer' : 'customers' }}</span
                >
                <span aria-hidden="true">&middot;</span>
                <Link
                    :href="trash.url()"
                    class="font-medium text-soft-foreground underline underline-offset-2 hover:text-foreground"
                    >Open Trash</Link
                >
            </p>
        </div>

        <!-- Move to trash confirmation -->
        <ConfirmationModal
            :restore-focus-to="listRegion"
            :show="confirmingDelete"
            title="Move to trash"
            :message="trashMessage"
            confirm-label="Move to trash"
            :destructive="true"
            @confirm="deleteCustomer"
            @cancel="confirmingDelete = false"
        />
    </AppLayout>
</template>
