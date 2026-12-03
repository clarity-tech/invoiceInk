<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import type { Organization } from '../types';

const props = defineProps<{
    organization: Organization;
}>();

const recentlySuccessful = ref(false);

const form = useForm({
    default_terms: props.organization.default_terms ?? '',
});

function submit() {
    form.put(`/organizations/${props.organization.id}/terms`, {
        preserveScroll: true,
        onSuccess: () => {
            recentlySuccessful.value = true;
            setTimeout(() => (recentlySuccessful.value = false), 2000);
        },
    });
}
</script>

<template>
    <form
        @submit.prevent="submit"
        class="rounded-xl border border-border bg-card"
    >
        <div class="border-b border-border px-6 py-4">
            <h2 class="text-lg font-semibold text-foreground">
                Terms &amp; Conditions
            </h2>
            <p class="mt-1 text-sm text-muted-foreground">
                New invoices and estimates start with these terms. Once a
                customer has a document with terms, their next one of the same
                kind starts with those instead. You can still change them on
                each document.
            </p>
        </div>

        <div class="p-6">
            <label
                for="default-terms"
                class="block text-sm font-medium text-soft-foreground"
                >Default terms</label
            >
            <textarea
                id="default-terms"
                v-model="form.default_terms"
                rows="6"
                maxlength="255"
                placeholder="e.g. Payment is due within 30 days. Late payments attract interest at 18% a year."
                class="mt-1 block w-full rounded-lg border-input shadow-sm focus:border-ring focus:ring-ring sm:text-sm"
            />
            <p
                v-if="form.errors.default_terms"
                class="mt-1 text-sm text-destructive"
            >
                {{ form.errors.default_terms }}
            </p>
        </div>

        <div
            class="flex items-center justify-end gap-3 border-t border-border bg-muted/50 px-6 py-4"
        >
            <span v-show="recentlySuccessful" class="text-sm text-success"
                >Saved.</span
            >
            <button
                type="submit"
                :disabled="form.processing"
                class="inline-flex items-center rounded-lg bg-primary px-4 py-2.5 text-sm font-semibold text-primary-foreground shadow-sm transition hover:bg-primary/90 focus:ring-2 focus:ring-ring focus:ring-offset-2 focus:outline-none disabled:opacity-50"
            >
                {{ form.processing ? 'Saving...' : 'Save Terms' }}
            </button>
        </div>
    </form>
</template>
