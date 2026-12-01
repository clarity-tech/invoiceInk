<script setup lang="ts">
import { Sparkles } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import DraftFromDocumentDialog from './DraftFromDocumentDialog.vue';
import type { Currency } from '@/types';

const props = withDefaults(
    defineProps<{
        type?: 'invoice' | 'estimate';
        /** Opens the dialog with this customer chosen. */
        customer?: { id: number; name: string } | null;
        /** Opens the dialog starting from this document of that customer. */
        template?: {
            id: number;
            invoice_number: string;
            issued_at?: string | null;
            total?: number;
            currency?: Currency;
        } | null;
        label?: string;
        /** `sm` matches the small buttons of a document page's action row. */
        size?: 'default' | 'sm';
    }>(),
    {
        type: 'invoice',
        customer: null,
        template: null,
        label: 'Draft with AI',
        size: 'default',
    },
);

const open = ref(false);

const title = computed(() =>
    props.template
        ? `Draft the next ${props.type} from ${props.template.invoice_number} with AI`
        : props.customer
          ? `Fill in an ${props.type} for ${props.customer.name} from a message, PDF or photo`
          : `Fill in an ${props.type} from a message, PDF or photo`,
);
</script>

<template>
    <div class="contents">
        <button
            type="button"
            :title="title"
            class="inline-flex items-center gap-1.5 rounded-md bg-primary-soft text-sm font-medium text-primary-soft-foreground shadow-sm ring-1 ring-primary/30 transition hover:ring-primary/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none [&_svg]:size-4 [&_svg]:text-primary"
            :class="size === 'sm' ? 'h-8 px-3' : 'px-4 py-2'"
            @click="open = true"
        >
            <Sparkles />
            {{ label }}
        </button>

        <Teleport to="body">
            <DraftFromDocumentDialog
                :show="open"
                :type="type"
                :customer="customer"
                :template="template"
                @close="open = false"
            />
        </Teleport>
    </div>
</template>
