<script setup lang="ts">
import { Link, useHttp } from '@inertiajs/vue3';
import {
    ChevronDown,
    FileText,
    Loader2,
    Paperclip,
    Sparkles,
    X,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { store as suggestPayment } from '@/actions/App/Http/Controllers/PaymentSuggestionController';
import { Button } from '@/Components/ui/button';
import { Textarea } from '@/Components/ui/textarea';
import { formatMoney } from '@/composables/useFormatMoney';
import type { Invoice, PaymentSuggestion, SuggestedPayment } from '@/types';

const props = defineProps<{ invoice: Invoice }>();

const emit = defineEmits<{ apply: [payment: SuggestedPayment] }>();

const open = ref(false);
const result = ref<PaymentSuggestion | null>(null);
const failure = ref<string | null>(null);
const fileInput = ref<HTMLInputElement | null>(null);

const http = useHttp<
    { text: string; file: File | null },
    { suggestion: PaymentSuggestion }
>({ text: '', file: null });

const canRead = computed(
    () => !http.processing && (http.text.trim() !== '' || http.file !== null),
);

// "suggestion" carries a refusal or a failed read; the others are validation.
const error = computed(() => {
    const errors = http.errors as Record<string, string | undefined>;

    return (
        failure.value ?? errors.suggestion ?? errors.text ?? errors.file ?? null
    );
});

function pickFile(event: Event) {
    http.file = (event.target as HTMLInputElement).files?.[0] ?? null;
}

function clearFile() {
    http.file = null;

    if (fileInput.value) {
        fileInput.value.value = '';
    }
}

function read() {
    failure.value = null;
    result.value = null;

    http.post(suggestPayment.url(props.invoice.id), {
        onSuccess: ({ suggestion }) => {
            result.value = suggestion;

            if (suggestion.payment) {
                emit('apply', suggestion.payment);
            }
        },
        onHttpException: () => {
            failure.value =
                'The document could not be read just now. Try again, or fill in the payment yourself.';

            return false;
        },
        onNetworkError: () => {
            failure.value =
                'The document could not be read just now. Try again, or fill in the payment yourself.';

            return false;
        },
    }).catch(() => {});
}

function fmt(amount: number): string {
    return formatMoney(amount, props.invoice.currency);
}
</script>

<template>
    <div
        class="border-b border-border px-6 py-3"
        data-testid="payment-from-document"
    >
        <button
            type="button"
            class="flex w-full items-center gap-2 text-left text-sm font-medium text-foreground"
            :aria-expanded="open"
            aria-controls="payment-from-document-panel"
            @click="open = !open"
        >
            <Sparkles class="size-4 shrink-0 text-primary" />
            <span class="flex-1"
                >Fill from a statement, remittance or message</span
            >
            <ChevronDown
                class="size-4 shrink-0 text-muted-foreground transition-transform"
                :class="{ 'rotate-180': open }"
            />
        </button>

        <div
            v-if="open"
            id="payment-from-document-panel"
            class="mt-3 space-y-3"
        >
            <p class="text-xs text-muted-foreground">
                Paste a bank message, attach a bank statement, remittance advice
                or screenshot, or give both. AI reads it and fills the form
                below for you to check. What you give it is sent to the AI
                service your organization turned on, and nothing is recorded
                until you press Record Payment.
            </p>

            <Textarea
                v-model="http.text"
                rows="3"
                aria-label="Payment message"
                placeholder="e.g. Received 1,18,000 from Northwind Traders on 5 Dec, UTR 9001, for INV-26001"
            />

            <div>
                <div
                    v-if="http.file"
                    class="flex items-center gap-3 rounded-lg border border-border bg-background px-3 py-2 text-sm"
                >
                    <FileText class="size-4 shrink-0 text-primary" />
                    <span class="min-w-0 flex-1 truncate">{{
                        http.file.name
                    }}</span>
                    <Button
                        type="button"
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
                    for="payment-document-file"
                    class="flex cursor-pointer items-center justify-center gap-2 rounded-lg border border-dashed border-input px-3 py-3 text-sm text-muted-foreground transition-colors hover:border-primary hover:text-primary"
                >
                    <Paperclip class="size-4" />
                    PDF up to 10 MB, or an image up to 7 MB
                </label>
                <input
                    id="payment-document-file"
                    ref="fileInput"
                    type="file"
                    accept=".pdf,.png,.jpg,.jpeg,.webp,application/pdf,image/png,image/jpeg,image/webp"
                    class="sr-only"
                    @change="pickFile"
                />
            </div>

            <Button type="button" size="sm" :disabled="!canRead" @click="read">
                <Loader2 v-if="http.processing" class="animate-spin" />
                <Sparkles v-else />
                {{ http.processing ? 'Reading...' : 'Read it' }}
            </Button>

            <p v-if="error" class="text-xs text-destructive" role="alert">
                {{ error }}
            </p>

            <div
                v-if="result"
                class="space-y-2 text-sm"
                role="status"
                data-testid="payment-suggestion-result"
            >
                <p v-if="result.payment" class="text-soft-foreground">
                    <span class="font-medium text-foreground"
                        >Filled in from {{ result.source }}.</span
                    >
                    {{ result.reason }}
                </p>
                <p v-else class="text-soft-foreground">
                    <span class="font-medium text-foreground"
                        >Nothing in {{ result.source }} fits this invoice.</span
                    >
                    <template v-if="result.read > 0">
                        {{ result.read }}
                        {{
                            result.read === 1 ? 'payment was' : 'payments were'
                        }}
                        read.
                    </template>
                </p>

                <ul
                    v-if="result.warnings.length"
                    class="space-y-1 rounded-md border border-warning/25 bg-warning-soft/50 px-3 py-2 text-xs text-warning-soft-foreground"
                    data-testid="payment-suggestion-warnings"
                >
                    <li v-for="warning in result.warnings" :key="warning">
                        {{ warning }}
                    </li>
                </ul>

                <div
                    v-if="result.also.length"
                    data-testid="payment-suggestion-also"
                >
                    <p class="text-xs font-medium text-soft-foreground">
                        The document also seems to pay
                    </p>
                    <ul class="mt-1 space-y-1">
                        <li
                            v-for="other in result.also"
                            :key="other.invoice_id"
                            class="flex flex-wrap items-baseline gap-x-2 text-xs"
                        >
                            <Link
                                :href="other.url"
                                class="font-medium text-primary hover:underline"
                                >{{ other.invoice_number }}</Link
                            >
                            <span v-if="other.amount !== null">{{
                                fmt(other.amount)
                            }}</span>
                            <span class="text-muted-foreground">{{
                                other.reason
                            }}</span>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</template>
