<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Trash2 } from 'lucide-vue-next';
import AiDraftButton from './AiDraftButton.vue';
import { Button } from '@/Components/ui/button';
import { usePermissions } from '@/composables/usePermissions';
import { create as estimatesCreate } from '@/routes/estimates';
import { create as invoicesCreate, trash } from '@/routes/invoices';

/**
 * The create actions in the Invoices & Estimates header.
 *
 * Create Invoice is the one filled button. Create Estimate used to be filled
 * too, in a green from outside the brand palette, so the two competed for the
 * same click; it is an outline button now, a step below. Draft with AI keeps
 * its soft brand tint between them. Trash is a quiet text link: it is about
 * documents already gone, not about making one.
 */
defineProps<{
    /** Whether the organization has AI drafting switched on. */
    aiDrafting: boolean;
}>();

const { can } = usePermissions();
</script>

<template>
    <div class="ml-auto flex flex-wrap items-center justify-end gap-2">
        <Button
            :as="Link"
            :href="trash.url()"
            variant="ghost"
            class="text-muted-foreground hover:text-foreground"
        >
            <Trash2 aria-hidden="true" />
            Trash
        </Button>
        <template v-if="can('create')">
            <Button
                :as="Link"
                :href="estimatesCreate.url()"
                variant="outline"
                class="border-input shadow-sm"
            >
                Create Estimate
            </Button>
            <AiDraftButton v-if="aiDrafting" />
            <Button :as="Link" :href="invoicesCreate.url()" class="shadow-sm">
                Create Invoice
            </Button>
        </template>
    </div>
</template>
