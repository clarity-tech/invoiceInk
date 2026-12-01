<script setup lang="ts">
import { useForm, useHttp } from '@inertiajs/vue3';
import { FileText, Paperclip, Sparkles, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import {
    customers as customersAction,
    documents as documentsAction,
} from '@/actions/App/Http/Controllers/InvoiceDraftContextController';
import { Button } from '@/Components/ui/button';
import {
    Dialog,
    DialogBody,
    DialogFooter,
    DialogHeader,
} from '@/Components/ui/dialog';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { formatDate } from '@/composables/useFormatDate';
import { formatMoney } from '@/composables/useFormatMoney';
import type { Currency } from '@/types';

/** A customer the draft can be for, as the picker lists them. */
interface CustomerOption {
    id: number;
    name: string;
}

/** One of the chosen customer's documents, to start from. */
interface DocumentOption {
    id: number;
    invoice_number: string;
    type?: 'invoice' | 'estimate';
    issued_at?: string | null;
    total?: number;
    currency?: Currency;
}

const props = withDefaults(
    defineProps<{
        show: boolean;
        type?: 'invoice' | 'estimate';
        /** Preselected by the shortcut on a customer's or a document's page. */
        customer?: CustomerOption | null;
        /** Preselected by "Draft next with AI" on a document's page. */
        template?: DocumentOption | null;
    }>(),
    { type: 'invoice', customer: null, template: null },
);

const emit = defineEmits<{ close: [] }>();

const form = useForm<{
    type: 'invoice' | 'estimate';
    text: string;
    file: File | null;
    customer_id: number | null;
    template_invoice_id: number | null;
}>({
    type: props.type,
    text: '',
    file: null,
    customer_id: props.customer?.id ?? null,
    template_invoice_id: props.template?.id ?? null,
});

/*
 * The picker's lists load when the dialog first opens, not with the page:
 * most drafts never use them. A list that fails to load leaves the picker
 * as it was; drafting without a customer still works.
 */
const customerList = useHttp<
    Record<string, never>,
    { customers: CustomerOption[] }
>({});
const documentList = useHttp<
    Record<string, never>,
    { documents: DocumentOption[] }
>({});
const customers = ref<CustomerOption[] | null>(null);
const documents = ref<DocumentOption[]>([]);
const lookupFailed = ref(false);

function loadCustomers() {
    if (customers.value !== null || customerList.processing) {
        return;
    }

    customerList
        .get(customersAction.url(), {
            onSuccess: (response) => {
                customers.value = response.customers;
            },
            onHttpException: () => {
                lookupFailed.value = true;

                return false;
            },
            onNetworkError: () => {
                lookupFailed.value = true;

                return false;
            },
        })
        .catch(() => {});
}

function loadDocuments(customerId: number) {
    documents.value = [];

    documentList
        .get(documentsAction.url(customerId), {
            onSuccess: (response) => {
                // A slower answer for a customer since changed is dropped.
                if (form.customer_id === customerId) {
                    documents.value = response.documents;
                }
            },
            onHttpException: () => {
                lookupFailed.value = true;

                return false;
            },
            onNetworkError: () => {
                lookupFailed.value = true;

                return false;
            },
        })
        .catch(() => {});
}

// A shortcut's preselection applies each time the dialog opens; without one,
// what the person picked last time is kept, like the text they typed.
watch(
    () => props.show,
    (open) => {
        if (!open) {
            return;
        }

        if (props.customer) {
            form.customer_id = props.customer.id;
            form.template_invoice_id = props.template?.id ?? null;
        }

        loadCustomers();

        if (form.customer_id !== null) {
            loadDocuments(form.customer_id);
        }
    },
    { immediate: true },
);

function chooseCustomer() {
    form.template_invoice_id = null;
    documents.value = [];

    if (form.customer_id !== null) {
        loadDocuments(form.customer_id);
    }
}

// The preselected customer and document are offered before the lists arrive,
// and a template older than the latest documents is offered all the same.
const customerOptions = computed<CustomerOption[]>(() => {
    const list = customers.value ?? [];
    const preselected = props.customer;

    return preselected && !list.some(({ id }) => id === preselected.id)
        ? [preselected, ...list]
        : list;
});

const documentOptions = computed<DocumentOption[]>(() => {
    const preselected = props.template;

    return preselected &&
        form.customer_id === props.customer?.id &&
        !documents.value.some(({ id }) => id === preselected.id)
        ? [preselected, ...documents.value]
        : documents.value;
});

function documentLabel(document: DocumentOption): string {
    const parts = [document.invoice_number];

    if (document.issued_at) {
        parts.push(formatDate(document.issued_at));
    }

    if (document.total !== undefined && document.currency) {
        parts.push(formatMoney(document.total, document.currency));
    }

    return parts.join(' · ');
}

const chosenTemplate = computed(
    () =>
        documentOptions.value.find(
            ({ id }) => id === form.template_invoice_id,
        ) ?? null,
);

const contextHint = computed(() => {
    if (chosenTemplate.value) {
        return `AI starts from ${chosenTemplate.value.invoice_number} and changes only what you describe. Rates it reuses are flagged for you to check.`;
    }

    if (form.customer_id !== null) {
        return "AI sees this customer's recent documents and may reuse their rates, flagged for you to check.";
    }

    return null;
});

const placeholder = computed(() => {
    if (chosenTemplate.value) {
        return `Same as ${chosenTemplate.value.invoice_number}, but 25 hours this month.`;
    }

    return props.type === 'estimate'
        ? 'Could you quote us for redesigning our five-page website? We would like it live by December.'
        : 'Please invoice us for 40 hours of development in October at ₹2,000 an hour. Our PO is 4512.';
});

const description = computed(() =>
    props.type === 'estimate'
        ? "Paste a client's enquiry or attach their brief or request for quote. AI fills in the estimate for you to check."
        : 'Paste a message or attach a purchase order, quote or timesheet. AI fills in the invoice for you to check.',
);

const fileInput = ref<HTMLInputElement | null>(null);

const canDraft = computed(
    () => !form.processing && (form.text.trim() !== '' || form.file !== null),
);

// "draft" carries a failed or rate-limited request; the others are validation.
const error = computed(() => {
    const errors = form.errors as Record<string, string | undefined>;

    return (
        errors.draft ??
        errors.customer_id ??
        errors.template_invoice_id ??
        errors.text ??
        errors.file ??
        null
    );
});

function pickFile(event: Event) {
    form.file = (event.target as HTMLInputElement).files?.[0] ?? null;
}

function clearFile() {
    form.file = null;

    if (fileInput.value) {
        fileInput.value.value = '';
    }
}

// On success the server opens the create form with the draft, which remounts
// this page; only a failure keeps the dialog and what was entered.
function draft() {
    form.post('/invoices/draft', {
        forceFormData: true,
        preserveState: 'errors',
        preserveScroll: 'errors',
    });
}
</script>

<template>
    <Dialog
        :open="show"
        size="md"
        aria-labelledby="draft-from-document-title"
        @close="emit('close')"
    >
        <DialogHeader
            title-id="draft-from-document-title"
            title="Draft from a document"
            :description="description"
            @close="emit('close')"
        >
            <template #icon>
                <Sparkles />
            </template>
        </DialogHeader>

        <DialogBody>
            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label
                        for="draft-customer"
                        class="mb-1.5 block text-sm font-medium text-soft-foreground"
                    >
                        Customer
                        <span class="font-normal text-muted-foreground">
                            (optional)
                        </span>
                    </label>
                    <Select
                        id="draft-customer"
                        v-model="form.customer_id"
                        @change="chooseCustomer"
                    >
                        <option :value="null">
                            Work it out from the document
                        </option>
                        <option
                            v-for="option in customerOptions"
                            :key="option.id"
                            :value="option.id"
                        >
                            {{ option.name }}
                        </option>
                    </Select>
                </div>
                <div>
                    <label
                        for="draft-template"
                        class="mb-1.5 block text-sm font-medium text-soft-foreground"
                    >
                        Start from
                        <span class="font-normal text-muted-foreground">
                            (optional)
                        </span>
                    </label>
                    <Select
                        id="draft-template"
                        v-model="form.template_invoice_id"
                        :disabled="form.customer_id === null"
                    >
                        <option :value="null">
                            {{
                                form.customer_id === null
                                    ? 'Choose a customer first'
                                    : documentList.processing
                                      ? 'Loading their documents...'
                                      : documentOptions.length
                                        ? 'Nothing, just their history'
                                        : 'No earlier documents'
                            }}
                        </option>
                        <option
                            v-for="option in documentOptions"
                            :key="option.id"
                            :value="option.id"
                        >
                            {{ documentLabel(option) }}
                        </option>
                    </Select>
                </div>
                <p
                    v-if="contextHint || lookupFailed"
                    class="text-xs text-muted-foreground sm:col-span-2"
                    data-testid="draft-context-hint"
                >
                    {{
                        lookupFailed
                            ? 'Customers and their documents could not be loaded just now. You can still draft without them.'
                            : contextHint
                    }}
                </p>
            </div>

            <div>
                <label
                    for="draft-text"
                    class="mb-1.5 block text-sm font-medium text-soft-foreground"
                >
                    Paste text
                </label>
                <Textarea
                    id="draft-text"
                    v-model="form.text"
                    rows="7"
                    :placeholder="placeholder"
                />
            </div>

            <div>
                <span
                    class="mb-1.5 block text-sm font-medium text-soft-foreground"
                >
                    Or attach a file
                </span>
                <div
                    v-if="form.file"
                    class="flex items-center gap-3 rounded-lg border border-border bg-background px-3 py-2.5 text-sm"
                >
                    <FileText class="size-4 shrink-0 text-primary" />
                    <span class="min-w-0 flex-1 truncate">{{
                        form.file.name
                    }}</span>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="size-7 text-muted-foreground"
                        aria-label="Remove file"
                        @click="clearFile"
                    >
                        <X />
                    </Button>
                </div>
                <label
                    v-else
                    for="draft-file"
                    class="flex cursor-pointer items-center justify-center gap-2 rounded-lg border border-dashed border-input px-3 py-4 text-sm text-muted-foreground transition-colors hover:border-primary hover:text-primary"
                >
                    <Paperclip class="size-4" />
                    PDF up to 10 MB, or an image up to 7 MB
                </label>
                <input
                    id="draft-file"
                    ref="fileInput"
                    type="file"
                    accept=".pdf,.png,.jpg,.jpeg,.webp"
                    class="sr-only"
                    @change="pickFile"
                />
            </div>

            <p v-if="error" class="text-sm text-destructive" role="alert">
                {{ error }}
            </p>
        </DialogBody>

        <DialogFooter>
            <template #meta>
                Read by AI. Nothing is saved until you save the {{ type }}.
            </template>
            <Button variant="outline" @click="emit('close')">Cancel</Button>
            <Button :disabled="!canDraft" @click="draft">
                <Sparkles />
                {{ form.processing ? 'Reading...' : `Draft ${type}` }}
            </Button>
        </DialogFooter>
    </Dialog>
</template>
