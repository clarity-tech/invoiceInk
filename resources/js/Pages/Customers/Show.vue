<script setup lang="ts">
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Loader2, Plus } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import ConfirmationModal from '@/Components/ConfirmationModal.vue';
import AiDraftButton from '@/Components/Invoice/AiDraftButton.vue';
import {
    customerFormDialog,
    customerReminderDialog,
} from '@/Components/lazyDialogs';
import LocationModal from '@/Components/LocationModal.vue';
import MoneyDisplay from '@/Components/MoneyDisplay.vue';
import { formatDate } from '@/composables/useFormatDate';
import {
    formatLocationLine,
    formatLocationSummary,
} from '@/composables/useLocationFormat';
import { overdueLabel } from '@/composables/useOverdueLabel';
import { useLazyDialog } from '@/composables/useLazyDialog';
import { usePermissions } from '@/composables/usePermissions';
import { taxLabelFor } from '@/composables/useTaxLabel';
import AppLayout from '@/Layouts/AppLayout.vue';
import BalanceSummary from './Partials/BalanceSummary.vue';
import DocumentsCard from './Partials/DocumentsCard.vue';
import PaymentsCard from './Partials/PaymentsCard.vue';
import { create as createInvoice } from '@/routes/invoices';
import type {
    Contact,
    Customer,
    CustomerBalance,
    CustomerDocument,
    CustomerPayment,
    CustomerReminderDraft,
    CustomerStatementOptions,
    Location,
    Paginated,
} from '@/types';
import StatementAction from './Partials/StatementAction.vue';

const { can } = usePermissions();

const page = usePage();

/** Draft an invoice for this customer, under the same checks as the list's button. */
const canDraftWithAi = computed(
    () => page.props.auth?.currentTeam?.ai === true && can('create'),
);

const props = defineProps<{
    customer: Customer & {
        locations?: Location[];
        archived_locations?: Location[];
    };
    currencies: Record<string, string>;
    countries: Record<string, string>;
    countryNames: Record<string, string>;
    taxLabels: Record<string, string>;
    defaultPhoneCountry?: string | null;
    indianStates: Record<string, string>;
    gstTreatments: Record<string, string>;
    /** Set when arriving straight from creating the customer. */
    promptLocation?: boolean;
    /** Null when nothing is owed. */
    reminder: CustomerReminderDraft | null;
    statement: CustomerStatementOptions;
    /** One per currency invoiced in; empty before the first invoice. */
    balances: CustomerBalance[];
    documents: Paginated<CustomerDocument>;
    /** The latest few, newest first. */
    payments: CustomerPayment[];
}>();

/** The create form, opened with this customer and their address filled in. */
const newInvoiceUrl = computed(() =>
    createInvoice.url({ query: { customer: props.customer.id } }),
);

// The edit form (libphonenumber) and the reminder (the email editor) load on
// first use rather than with the page. See useLazyDialog.
const CustomerForm = customerFormDialog.component;
const CustomerReminderModal = customerReminderDialog.component;
const formDialog = useLazyDialog(customerFormDialog);
const reminderDialog = useLazyDialog(customerReminderDialog);

const showReminderModal = ref(false);

function openReminder() {
    reminderDialog.open(() => {
        showReminderModal.value = true;
    });
}

const isMounted = ref(false);
onMounted(() => {
    isMounted.value = true;

    // Arriving from customer creation: open the location modal rather than
    // leaving "add at least one location" as something to go and find.
    if (props.promptLocation) {
        openAddLocation();
    }
});

// Edit form
const showForm = ref(false);

const form = useForm({
    name: '',
    phone: '',
    phone_country: '',
    currency: 'INR',
    place_of_supply: '',
    gst_treatment: 'domestic',
    contacts: [{ name: '', email: '' }] as Contact[],
});

function openEdit() {
    formDialog.open(() => {
        form.name = props.customer.name;
        form.phone = props.customer.phone ?? '';
        form.phone_country = props.customer.phone_country ?? '';
        form.currency = props.customer.currency ?? 'INR';
        form.place_of_supply = props.customer.place_of_supply ?? '';
        form.gst_treatment = props.customer.gst_treatment ?? 'domestic';
        form.contacts = props.customer.emails?.length
            ? [...props.customer.emails]
            : [{ name: '', email: '' }];
        form.clearErrors();
        showForm.value = true;
    });
}

function submitCustomer() {
    form.put(`/customers/${props.customer.id}`, {
        preserveScroll: true,
        onSuccess: () => {
            showForm.value = false;
        },
    });
}

// Location management
const showLocationModal = ref(false);
const editingLocation = ref<Location | null>(null);

function openAddLocation() {
    editingLocation.value = null;
    showLocationModal.value = true;
}

function openEditLocation(location: Location) {
    editingLocation.value = location;
    showLocationModal.value = true;
}

function setPrimary(locationId: number) {
    router.post(
        `/customers/${props.customer.id}/primary-location/${locationId}`,
        {},
        { preserveScroll: true },
    );
}

const confirmingLocationDelete = ref(false);
const locationToDelete = ref<number | null>(null);

function confirmDeleteLocation(locationId: number) {
    locationToDelete.value = locationId;
    confirmingLocationDelete.value = true;
}

function deleteLocation() {
    if (locationToDelete.value === null) {
        return;
    }

    router.delete(
        `/customers/${props.customer.id}/locations/${locationToDelete.value}`,
        {
            preserveScroll: true,
            onSuccess: () => {
                confirmingLocationDelete.value = false;
                locationToDelete.value = null;
            },
        },
    );
}

const restoringLocation = ref<number | null>(null);

function restoreLocation(locationId: number) {
    restoringLocation.value = locationId;
    router.post(
        `/customers/${props.customer.id}/locations/${locationId}/restore`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                restoringLocation.value = null;
            },
        },
    );
}

const confirmingLocationForceDelete = ref(false);
const locationToForceDelete = ref<number | null>(null);

function confirmForceDeleteLocation(locationId: number) {
    locationToForceDelete.value = locationId;
    confirmingLocationForceDelete.value = true;
}

function forceDeleteLocation() {
    if (locationToForceDelete.value === null) {
        return;
    }

    const locationId = locationToForceDelete.value;

    confirmingLocationForceDelete.value = false;
    locationToForceDelete.value = null;

    router.delete(
        `/customers/${props.customer.id}/locations/${locationId}/force`,
        {
            preserveScroll: true,
        },
    );
}

const showArchived = ref(false);
</script>

<template>
    <AppLayout :title="customer.name">
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <Link
                        href="/customers"
                        class="text-sm text-muted-foreground hover:text-soft-foreground"
                    >
                        &larr; Customers
                    </Link>
                    <h2
                        class="text-xl leading-tight font-semibold text-foreground"
                    >
                        {{ customer.name }}
                    </h2>
                </div>
                <div class="flex flex-wrap items-center justify-end gap-2">
                    <AiDraftButton
                        v-if="canDraftWithAi"
                        :customer="{ id: customer.id, name: customer.name }"
                    />
                    <StatementAction
                        :customer-id="customer.id"
                        :options="statement"
                    />
                    <button
                        v-if="can('update')"
                        type="button"
                        class="cursor-pointer rounded-md bg-card px-4 py-2 text-sm font-medium text-soft-foreground shadow-sm ring-1 ring-input hover:bg-muted"
                        :aria-busy="formDialog.busy"
                        v-on="formDialog.intent"
                        @click="openEdit"
                    >
                        <Loader2
                            v-if="formDialog.busy"
                            class="mr-1.5 -ml-0.5 inline size-4 animate-spin align-[-3px]"
                            aria-hidden="true"
                        />
                        Edit Customer
                    </button>
                    <Link
                        v-if="can('create')"
                        :href="newInvoiceUrl"
                        class="inline-flex items-center gap-1.5 rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground shadow-sm hover:bg-primary/90"
                    >
                        <Plus class="-ml-0.5 size-4" aria-hidden="true" />
                        New invoice
                    </Link>
                </div>
            </div>
        </template>

        <div class="space-y-6 py-4">
            <BalanceSummary :balances="balances" />

            <!-- Details -->
            <div class="bg-card p-6 shadow-sm sm:rounded-lg">
                <h3 class="mb-4 text-sm font-medium text-foreground">
                    Details
                </h3>
                <dl class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div>
                        <dt class="text-xs text-muted-foreground uppercase">
                            Phone
                        </dt>
                        <dd class="mt-1 text-sm text-foreground">
                            {{ customer.formatted_phone ?? '-' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted-foreground uppercase">
                            Currency
                        </dt>
                        <dd class="mt-1 text-sm text-foreground">
                            {{ customer.currency ?? '-' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted-foreground uppercase">
                            Billing address
                        </dt>
                        <dd class="mt-1 text-sm text-foreground">
                            {{
                                formatLocationSummary(
                                    customer.primary_location ?? null,
                                    countryNames,
                                ) || '-'
                            }}
                        </dd>
                    </div>
                </dl>

                <div class="mt-6">
                    <dt class="text-xs text-muted-foreground uppercase">
                        Contacts
                    </dt>
                    <dd class="mt-2 space-y-1">
                        <div
                            v-for="(contact, index) in customer.emails ?? []"
                            :key="index"
                            class="text-sm text-foreground"
                        >
                            <span
                                v-if="contact.name"
                                class="text-muted-foreground"
                                >{{ contact.name }} &middot; </span
                            >{{ contact.email }}
                        </div>
                        <div
                            v-if="!customer.emails?.length"
                            class="text-sm text-muted-foreground"
                        >
                            No contacts
                        </div>
                    </dd>
                </div>
            </div>

            <div v-if="reminder" class="bg-card shadow-sm sm:rounded-lg">
                <div
                    class="flex items-center justify-between border-b border-border px-6 py-4"
                >
                    <h3 class="text-sm font-medium text-foreground">
                        Unpaid invoices ({{ reminder.invoices.length }})
                    </h3>
                    <button
                        v-if="can('update')"
                        type="button"
                        class="cursor-pointer text-sm font-medium text-primary hover:text-primary-soft-foreground"
                        :aria-busy="reminderDialog.busy"
                        v-on="reminderDialog.intent"
                        @click="openReminder"
                    >
                        <Loader2
                            v-if="reminderDialog.busy"
                            class="mr-1 inline size-4 animate-spin align-[-3px]"
                            aria-hidden="true"
                        />
                        Send reminder
                    </button>
                </div>
                <ul class="divide-y divide-border">
                    <li
                        v-for="invoice in reminder.invoices"
                        :key="invoice.id"
                        class="flex items-center justify-between gap-3 px-6 py-3 text-sm"
                    >
                        <div>
                            <Link
                                :href="`/invoices/${invoice.id}`"
                                class="font-medium text-foreground hover:underline"
                            >
                                {{ invoice.invoice_number }}
                            </Link>
                            <div class="text-xs text-muted-foreground">
                                Due {{ formatDate(invoice.due_at) }}
                                <span
                                    v-if="
                                        invoice.days_overdue !== null ||
                                        invoice.is_due_today
                                    "
                                    :class="
                                        invoice.days_overdue !== null
                                            ? 'text-destructive'
                                            : 'text-warning'
                                    "
                                >
                                    · {{ overdueLabel(invoice) }}
                                </span>
                            </div>
                        </div>
                        <MoneyDisplay
                            class="text-foreground tabular-nums"
                            :amount="invoice.remaining_balance"
                            :currency="invoice.currency"
                        />
                    </li>
                </ul>
            </div>

            <DocumentsCard :documents="documents" />

            <PaymentsCard :payments="payments" />

            <!-- Locations -->
            <div class="bg-card shadow-sm sm:rounded-lg">
                <div
                    class="flex items-center justify-between border-b border-border px-6 py-4"
                >
                    <h3 class="text-sm font-medium text-foreground">
                        Locations ({{ customer.locations?.length ?? 0 }})
                    </h3>
                    <button
                        v-if="can('update')"
                        type="button"
                        class="cursor-pointer text-sm font-medium text-primary hover:text-primary-soft-foreground"
                        @click="openAddLocation"
                    >
                        + Add location
                    </button>
                </div>

                <div
                    v-if="customer.locations?.length"
                    class="divide-y divide-border"
                >
                    <div
                        v-for="loc in customer.locations"
                        :key="loc.id"
                        class="flex items-start justify-between px-6 py-4"
                    >
                        <div class="text-sm">
                            <div class="flex items-center gap-2">
                                <span class="font-medium text-foreground">{{
                                    loc.name
                                }}</span>
                                <span
                                    v-if="
                                        customer.primary_location_id === loc.id
                                    "
                                    class="inline-flex items-center rounded-full bg-success-soft px-2 py-0.5 text-xs font-medium text-success-soft-foreground"
                                    >Primary</span
                                >
                            </div>
                            <div class="mt-1 text-muted-foreground">
                                {{ formatLocationLine(loc, countryNames) }}
                            </div>
                            <div
                                v-if="loc.tax_id"
                                class="mt-1 text-faint-foreground"
                            >
                                {{ taxLabelFor(loc.country, taxLabels) }}:
                                {{ loc.tax_id }}
                            </div>
                        </div>
                        <div class="flex shrink-0 gap-3">
                            <button
                                v-if="
                                    can('update') &&
                                    customer.primary_location_id !== loc.id
                                "
                                type="button"
                                class="cursor-pointer text-xs text-primary hover:text-primary-soft-foreground"
                                @click="setPrimary(loc.id)"
                            >
                                Set Primary
                            </button>
                            <button
                                v-if="can('update')"
                                type="button"
                                class="cursor-pointer text-xs text-primary hover:text-primary-soft-foreground"
                                @click="openEditLocation(loc)"
                            >
                                Edit
                            </button>
                            <button
                                v-if="can('delete')"
                                type="button"
                                class="cursor-pointer text-xs text-destructive hover:text-destructive-soft-foreground"
                                @click="confirmDeleteLocation(loc.id)"
                            >
                                Delete
                            </button>
                        </div>
                    </div>
                </div>
                <p
                    v-else
                    class="px-6 py-8 text-center text-sm text-muted-foreground"
                >
                    No locations yet. An invoice needs a billing address, so add
                    one here.
                </p>
            </div>

            <!-- Archived locations -->
            <div
                v-if="customer.archived_locations?.length"
                class="bg-card shadow-sm sm:rounded-lg"
            >
                <button
                    type="button"
                    class="flex w-full cursor-pointer items-center gap-2 px-6 py-4 text-left"
                    :aria-expanded="showArchived"
                    @click="showArchived = !showArchived"
                >
                    <svg
                        class="h-3 w-3 text-faint-foreground transition-transform"
                        :class="{ 'rotate-90': showArchived }"
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke="currentColor"
                    >
                        <path
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            stroke-width="2"
                            d="M9 5l7 7-7 7"
                        />
                    </svg>
                    <span class="text-sm font-medium text-muted-foreground"
                        >Archived ({{
                            customer.archived_locations.length
                        }})</span
                    >
                </button>

                <div
                    v-if="showArchived"
                    class="divide-y divide-border border-t border-border"
                >
                    <div
                        v-for="loc in customer.archived_locations"
                        :key="loc.id"
                        class="flex items-start justify-between px-6 py-4 text-faint-foreground"
                    >
                        <div class="text-sm">
                            <div class="font-medium">{{ loc.name }}</div>
                            <div class="mt-1">
                                {{ formatLocationLine(loc, countryNames) }}
                            </div>
                        </div>
                        <div class="flex shrink-0 gap-3">
                            <button
                                v-if="can('update')"
                                type="button"
                                class="cursor-pointer text-xs text-primary hover:text-primary-soft-foreground disabled:cursor-not-allowed disabled:opacity-50"
                                :disabled="restoringLocation === loc.id"
                                @click="restoreLocation(loc.id)"
                            >
                                {{
                                    restoringLocation === loc.id
                                        ? 'Restoring...'
                                        : 'Restore'
                                }}
                            </button>
                            <button
                                v-if="can('delete')"
                                type="button"
                                class="cursor-pointer text-xs text-destructive hover:text-destructive-soft-foreground"
                                @click="confirmForceDeleteLocation(loc.id)"
                            >
                                Delete Forever
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Edit Customer Modal -->
        <Teleport v-if="isMounted && showForm" to="body">
            <div class="fixed inset-0 z-50 overflow-y-auto">
                <div
                    class="flex min-h-screen items-end justify-center px-4 pt-4 pb-20 text-center sm:block sm:p-0"
                >
                    <div
                        class="fixed inset-0 bg-overlay transition-opacity"
                        @click="showForm = false"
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
                        aria-label="Edit Customer"
                    >
                        <div class="bg-card px-4 pt-5 pb-4 sm:p-6">
                            <h3
                                class="mb-4 text-lg leading-6 font-medium text-foreground"
                            >
                                Edit Customer
                            </h3>
                            <CustomerForm
                                :form="form"
                                :currencies="currencies"
                                :countries="countries"
                                :is-editing="true"
                                :default-country="defaultPhoneCountry ?? 'US'"
                                :indian-states="indianStates"
                                :gst-treatments="gstTreatments"
                                @submit="submitCustomer"
                                @cancel="showForm = false"
                            />
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>

        <CustomerReminderModal
            v-if="reminder && reminderDialog.loaded"
            :show="showReminderModal"
            :customer="customer"
            :reminder="reminder"
            @close="showReminderModal = false"
        />

        <LocationModal
            :show="showLocationModal"
            :customer-id="customer.id"
            :location="editingLocation"
            :countries="countries"
            :tax-labels="taxLabels"
            @close="
                showLocationModal = false;
                editingLocation = null;
            "
        />

        <ConfirmationModal
            :show="confirmingLocationDelete"
            title="Delete Location"
            message="Delete this location? It will be archived and can be restored later. Invoices that already use it will still display the address."
            confirm-label="Delete"
            :destructive="true"
            @confirm="deleteLocation"
            @cancel="confirmingLocationDelete = false"
        />

        <ConfirmationModal
            :show="confirmingLocationForceDelete"
            title="Delete Location Forever"
            message="Permanently delete this archived location? This cannot be undone. If any invoice references it, the deletion will be blocked."
            confirm-label="Delete Forever"
            :destructive="true"
            @confirm="forceDeleteLocation"
            @cancel="confirmingLocationForceDelete = false"
        />
    </AppLayout>
</template>
