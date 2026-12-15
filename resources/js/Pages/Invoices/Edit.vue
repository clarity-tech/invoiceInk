<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref, computed } from 'vue';
import { Plus } from 'lucide-vue-next';
import ConfirmationModal from '@/Components/ConfirmationModal.vue';
import DocumentOpenActions from '@/Components/Invoice/DocumentOpenActions.vue';
import InvoiceForm from '@/Components/Invoice/InvoiceForm.vue';
import PaymentModal from '@/Components/Invoice/PaymentModal.vue';
import PaymentReceivedNote from '@/Components/Invoice/PaymentReceivedNote.vue';
import PaymentsReceivedSummary from '@/Components/Invoice/PaymentsReceivedSummary.vue';
import PaymentTimes from '@/Components/Invoice/PaymentTimes.vue';
import RemindAction from '@/Components/Invoice/RemindAction.vue';
import MoneyDisplay from '@/Components/MoneyDisplay.vue';
import {
    Breadcrumb,
    BreadcrumbItem,
    BreadcrumbLink,
    BreadcrumbPage,
    BreadcrumbSeparator,
} from '@/Components/ui/breadcrumb';
import { Button } from '@/Components/ui/button';
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/Components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/Components/ui/table';
import { useEmailSendProgress } from '@/composables/useEmailSendProgress';
import { formatDate } from '@/composables/useFormatDate';
import AppLayout from '@/Layouts/AppLayout.vue';
import type {
    Invoice,
    Customer,
    Location,
    Payment,
    TaxRateOption,
    InvoiceNumberingSeries,
    InvoiceAttachment,
    InvoiceReminderOffer,
    ShareLink,
    StatusCorrection,
    TdsPreset,
} from '@/types';

const props = defineProps<{
    invoice: Invoice;
    customers: Customer[];
    organizationLocations: Location[];
    taxOptions: TaxRateOption[];
    numberingSeries: InvoiceNumberingSeries[];
    statusOptions: Record<string, string>;
    /** Null unless the saved status is not one this type can have. */
    statusCorrection: StatusCorrection | null;
    taxLabels: Record<string, string>;
    attachments: InvoiceAttachment[];
    shareLink: ShareLink;
    indianStates: Record<string, string>;
    tdsPresets: TdsPreset[];
    /** Null when the invoice cannot be reminded about. */
    reminder: InvoiceReminderOffer | null;
    /** An email about this document is still being sent. */
    emailSending: boolean;
    /**
     * Whether the server would take a payment: false for an estimate and for
     * a void invoice. Invoice::acceptsPayments() is the rule.
     */
    acceptsPayments: boolean;
}>();

/**
 * Send lands on the document page, so this only matters when someone comes
 * back here mid-send. Until it settles, Save & Send and Remind wait; then the
 * document reloads once, so the status shows the draft became sent and a save
 * does not write the old status back.
 */
const { sending: emailSending } = useEmailSendProgress({
    invoiceId: () => props.invoice.id,
    sending: () => props.emailSending,
    reload: ['invoice', 'emailSending'],
});

const showPaymentModal = ref(false);
/** The payment the dialog edits; null when it records a new one. */
const editingPayment = ref<Payment | null>(null);

function recordPayment() {
    editingPayment.value = null;
    showPaymentModal.value = true;
}

/**
 * Not gated on acceptsPayments: a paid or void invoice takes no new payment,
 * but a mistake in one it already has still needs correcting.
 */
function editPayment(payment: Payment) {
    editingPayment.value = payment;
    showPaymentModal.value = true;
}

const confirmingPaymentDelete = ref(false);
const paymentToDelete = ref<number | null>(null);

const balanceDue = computed(() =>
    Math.max(0, (props.invoice.total ?? 0) - (props.invoice.amount_paid ?? 0)),
);

// The same customers the form offers TDS for, minus invoices that already carry it.
const tdsApplies = computed(
    () =>
        Object.keys(props.indianStates ?? {}).length > 0 &&
        props.invoice.customer?.gst_treatment !== 'overseas' &&
        !props.invoice.tds_amount,
);

function methodOf(payment: Payment): string {
    return (
        payment.payment_method
            ?.replace('_', ' ')
            ?.replace(/\b\w/g, (c: string) => c.toUpperCase()) ?? '—'
    );
}

function confirmDeletePayment(paymentId: number) {
    paymentToDelete.value = paymentId;
    confirmingPaymentDelete.value = true;
}

function deletePayment() {
    if (paymentToDelete.value === null) {
        return;
    }

    router.delete(
        `/invoices/${props.invoice.id}/payments/${paymentToDelete.value}`,
        {
            preserveScroll: true,
            onFinish: () => {
                paymentToDelete.value = null;
            },
        },
    );

    confirmingPaymentDelete.value = false;
}
</script>

<template>
    <AppLayout
        :title="`Edit ${invoice.type === 'estimate' ? 'Estimate' : 'Invoice'}`"
        hide-tab-bar
    >
        <template #header>
            <Breadcrumb>
                <BreadcrumbItem>
                    <BreadcrumbLink href="/invoices"> Invoices </BreadcrumbLink>
                </BreadcrumbItem>
                <BreadcrumbSeparator />
                <!--
                    The document itself is now a page, so the trail goes back to
                    it rather than jumping straight to the list. The final crumb
                    keeps its full "Edit Invoice" wording: it is the sentinel
                    several browser tests use to confirm this page loaded.
                -->
                <BreadcrumbItem>
                    <BreadcrumbLink :href="`/invoices/${invoice.id}`">
                        {{ invoice.invoice_number }}
                    </BreadcrumbLink>
                </BreadcrumbItem>
                <BreadcrumbSeparator />
                <BreadcrumbItem>
                    <BreadcrumbPage>
                        Edit
                        {{
                            invoice.type === 'estimate' ? 'Estimate' : 'Invoice'
                        }}
                    </BreadcrumbPage>
                </BreadcrumbItem>
            </Breadcrumb>

            <!--
                The document was identified only as "Edit Invoice". On a page
                carrying a total, a payment history and a balance due, the
                number appeared nowhere on screen -- so nothing said which
                invoice was open, or what state it was in.

                View public and Download PDF used to float in a bare row above
                the first card, belonging to no section. They open the document
                as it stands rather than changing it, so they belong up here
                with the rest of the page's identity -- as the same component
                the detail page uses, so the pair cannot drift apart again.

                The row's floor matches the detail page's (see Show.vue), 44px
                on touch, where the status select's 16px text makes it 42px.
            -->
            <div
                class="mt-1 flex min-h-10 flex-wrap items-center justify-between gap-x-4 gap-y-2 pointer-coarse:min-h-11"
            >
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <h2 class="text-lg font-semibold text-foreground">
                        {{ invoice.invoice_number }}
                    </h2>
                    <!--
                        The form teleports its Status field in here. A badge
                        sat here before, reporting a value the user had to
                        scroll down a card to change -- and reporting the saved
                        one, not the one they had just picked.
                    -->
                    <div id="document-status-control" />
                </div>

                <div
                    class="ml-auto flex flex-wrap items-center justify-end gap-2"
                >
                    <RemindAction
                        v-if="reminder"
                        :invoice="invoice"
                        :attachments="attachments"
                        :template-type="reminder.template_type"
                        :customer-reminder="reminder.customer"
                        :sending="emailSending"
                    />
                    <DocumentOpenActions
                        :invoice="invoice"
                        :share-link="shareLink"
                    />
                </div>
            </div>
        </template>

        <!--
            One wrapper owns the gutter and the step between sections. The
            layout already supplies the vertical page padding; `px-4 sm:px-0`
            is the phone gutter the layout stops short of.
        -->
        <div class="space-y-5 px-4 sm:px-0">
            <InvoiceForm
                mode="edit"
                :type="invoice.type"
                :invoice="invoice"
                :customers="customers"
                :organization-locations="organizationLocations"
                :tax-options="taxOptions"
                :numbering-series="numberingSeries"
                :status-options="statusOptions"
                :status-correction="statusCorrection"
                :tax-labels="taxLabels"
                :attachments="attachments"
                :indian-states="indianStates"
                :email-sending="emailSending"
            />

            <!--
                Payment history is reference material about a document already
                saved, so it reads last rather than interrupting the form. The
                detail page orders it the same way.
            -->
            <div v-if="invoice.type === 'invoice'">
                <Card>
                    <CardHeader>
                        <CardTitle>Payments</CardTitle>
                        <CardAction>
                            <!--
                                A void invoice keeps its payment history,
                                and a payment can still be deleted as a
                                correction, but it takes no new ones.
                            -->
                            <Button
                                v-if="acceptsPayments && balanceDue > 0"
                                variant="outline"
                                size="sm"
                                @click="recordPayment"
                            >
                                <Plus />
                                Record Payment
                            </Button>
                        </CardAction>
                    </CardHeader>

                    <CardContent class="px-0 py-0">
                        <dl
                            class="grid gap-px border-b border-border bg-border sm:grid-cols-3"
                        >
                            <div class="bg-card px-5 py-3">
                                <dt class="text-xs text-muted-foreground">
                                    Total
                                </dt>
                                <dd class="mt-0.5 text-sm font-semibold">
                                    <MoneyDisplay
                                        :amount="invoice.total ?? 0"
                                        :currency="invoice.currency"
                                    />
                                </dd>
                            </div>
                            <div class="bg-card px-5 py-3">
                                <dt class="text-xs text-muted-foreground">
                                    Paid
                                </dt>
                                <dd class="mt-0.5 text-sm font-semibold">
                                    <MoneyDisplay
                                        :amount="invoice.amount_paid ?? 0"
                                        :currency="invoice.currency"
                                    />
                                </dd>
                            </div>
                            <div class="bg-card px-5 py-3">
                                <dt class="text-xs text-muted-foreground">
                                    Balance Due
                                </dt>
                                <dd
                                    class="mt-0.5 text-sm font-semibold"
                                    :class="
                                        balanceDue > 0 ? 'text-destructive' : ''
                                    "
                                >
                                    <MoneyDisplay
                                        :amount="balanceDue"
                                        :currency="invoice.currency"
                                    />
                                </dd>
                            </div>
                        </dl>

                        <Table
                            v-if="invoice.payments && invoice.payments.length"
                        >
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Date</TableHead>
                                    <!--
                                        Below 640px method and reference
                                        fold under the date. Five columns
                                        made the table 545px wide on a 375px
                                        phone, with the amount -- the one
                                        figure a payment is -- off the right
                                        edge.
                                    -->
                                    <TableHead class="max-sm:hidden">
                                        Method
                                    </TableHead>
                                    <TableHead class="max-sm:hidden">
                                        Reference
                                    </TableHead>
                                    <TableHead class="text-right">
                                        Amount
                                    </TableHead>
                                    <TableHead class="w-0" />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                <TableRow
                                    v-for="payment in invoice.payments"
                                    :key="payment.id"
                                >
                                    <TableCell>
                                        <div class="whitespace-nowrap">
                                            {{
                                                formatDate(payment.payment_date)
                                            }}
                                        </div>
                                        <div
                                            class="mt-0.5 text-xs text-muted-foreground sm:hidden"
                                        >
                                            {{ methodOf(payment) }} ·
                                            {{ payment.reference ?? '—' }}
                                        </div>
                                        <PaymentTimes :payment="payment" />
                                    </TableCell>
                                    <TableCell
                                        class="text-muted-foreground max-sm:hidden"
                                    >
                                        {{ methodOf(payment) }}
                                    </TableCell>
                                    <TableCell
                                        class="text-muted-foreground max-sm:hidden"
                                    >
                                        {{ payment.reference ?? '—' }}
                                    </TableCell>
                                    <TableCell
                                        class="text-right font-medium tabular-nums"
                                    >
                                        <MoneyDisplay
                                            :amount="payment.amount"
                                            :currency="invoice.currency"
                                        />
                                        <PaymentReceivedNote
                                            :invoice="invoice"
                                            :payment="payment"
                                        />
                                        <div
                                            v-if="payment.tds_amount > 0"
                                            class="text-xs font-normal text-muted-foreground"
                                        >
                                            +
                                            <MoneyDisplay
                                                bare
                                                :amount="payment.tds_amount"
                                                :currency="invoice.currency"
                                            />
                                            TDS<template
                                                v-if="payment.tds_section"
                                            >
                                                ({{
                                                    payment.tds_section
                                                }})</template
                                            >
                                        </div>
                                    </TableCell>
                                    <TableCell class="text-right">
                                        <!--
                                            Stacked below 640px: side by side
                                            they would widen the actions
                                            column past what the date and
                                            amount leave on a phone, and the
                                            table would scroll sideways.
                                        -->
                                        <div
                                            class="flex flex-col items-end sm:flex-row sm:justify-end"
                                        >
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                class="text-muted-foreground"
                                                @click="editPayment(payment)"
                                            >
                                                Edit
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                class="text-muted-foreground hover:text-destructive"
                                                @click="
                                                    confirmDeletePayment(
                                                        payment.id,
                                                    )
                                                "
                                            >
                                                Delete
                                            </Button>
                                        </div>
                                    </TableCell>
                                </TableRow>
                            </TableBody>
                        </Table>

                        <p
                            v-else
                            class="px-5 py-6 text-center text-sm text-muted-foreground"
                        >
                            No payments recorded yet.
                        </p>

                        <PaymentsReceivedSummary :invoice="invoice" />
                    </CardContent>
                </Card>
            </div>
        </div>

        <!-- Payment Modal -->
        <PaymentModal
            :show="showPaymentModal"
            :invoice="invoice"
            :tds-applies="tdsApplies"
            :tds-presets="tdsPresets"
            :payment="editingPayment"
            @close="showPaymentModal = false"
        />

        <!-- Delete Payment Confirmation -->
        <ConfirmationModal
            :show="confirmingPaymentDelete"
            title="Delete Payment"
            message="Are you sure you want to delete this payment? This action cannot be undone."
            confirm-label="Delete"
            :destructive="true"
            @confirm="deletePayment"
            @cancel="
                confirmingPaymentDelete = false;
                paymentToDelete = null;
            "
        />
    </AppLayout>
</template>
