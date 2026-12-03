<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronDown, FileText, Plus, Sparkles, Trash2 } from 'lucide-vue-next';
import { ref } from 'vue';
import DraftFromDocumentDialog from './DraftFromDocumentDialog.vue';
import { Button } from '@/Components/ui/button';
import { DropdownMenu, DropdownMenuItem } from '@/Components/ui/dropdown-menu';
import { usePermissions } from '@/composables/usePermissions';
import { create as estimatesCreate } from '@/routes/estimates';
import { create as invoicesCreate, trash } from '@/routes/invoices';

/**
 * The create actions in the Invoices & Estimates header.
 *
 * One primary: New invoice, which is what this page is visited to do most.
 * The other ways to start a document sit in the menu on its right-hand half,
 * so the header no longer carries two filled buttons of different colours
 * competing for the same click. Trash is a quiet text link: it is about
 * documents already gone, not about making one.
 *
 * The menu is the shared DropdownMenu, with its trigger dressed as the second
 * half of the primary button and drawing a chevron rather than its usual "⋯",
 * as a split button does. Choosing Draft with AI closes it and puts focus back
 * on that trigger before the dialog opens, so dismissing the dialog returns
 * there.
 */
defineProps<{
    /** Whether the organization has AI drafting switched on. */
    aiDrafting: boolean;
}>();

const { can } = usePermissions();

const draftOpen = ref(false);
</script>

<template>
    <div class="ml-auto flex items-center gap-2">
        <Button
            :as="Link"
            :href="trash.url()"
            variant="ghost"
            class="text-muted-foreground hover:text-foreground"
        >
            <Trash2 aria-hidden="true" />
            Trash
        </Button>

        <div v-if="can('create')" class="inline-flex rounded-md shadow-sm">
            <Button
                :as="Link"
                :href="invoicesCreate.url()"
                class="rounded-r-none"
            >
                <Plus aria-hidden="true" />
                New invoice
            </Button>
            <DropdownMenu
                label="More ways to create"
                class="group size-9 rounded-l-none border-l border-primary-foreground/25 bg-primary text-primary-foreground hover:bg-primary/90 hover:text-primary-foreground focus-visible:ring-offset-2 aria-expanded:bg-primary/90 aria-expanded:text-primary-foreground md:size-9"
            >
                <template #trigger>
                    <ChevronDown
                        class="size-4 transition-transform duration-150 group-aria-expanded:rotate-180"
                        aria-hidden="true"
                    />
                </template>
                <!-- A link, so cmd-, ctrl- and middle-click open it in a new
                     tab. -->
                <DropdownMenuItem :as="Link" :href="estimatesCreate.url()">
                    <FileText
                        class="text-muted-foreground"
                        aria-hidden="true"
                    />
                    New estimate
                </DropdownMenuItem>
                <!-- The hint is a description rather than part of the name, so
                     the item is announced and found as "Draft with AI", the
                     same as the button it replaces. -->
                <DropdownMenuItem
                    v-if="aiDrafting"
                    class="items-start"
                    aria-describedby="create-document-draft-hint"
                    @select="draftOpen = true"
                >
                    <Sparkles class="mt-0.5 text-primary" aria-hidden="true" />
                    <span>
                        <span class="block">Draft with AI</span>
                        <span
                            id="create-document-draft-hint"
                            aria-hidden="true"
                            class="block max-w-52 text-xs font-normal text-muted-foreground"
                        >
                            Fill in an invoice from a message, PDF or photo
                        </span>
                    </span>
                </DropdownMenuItem>
            </DropdownMenu>
        </div>

        <Teleport v-if="aiDrafting && can('create')" to="body">
            <DraftFromDocumentDialog
                :show="draftOpen"
                type="invoice"
                @close="draftOpen = false"
            />
        </Teleport>
    </div>
</template>
