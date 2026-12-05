<script setup lang="ts">
import { ArrowDown, ArrowUp, ArrowUpDown } from 'lucide-vue-next';
import { computed } from 'vue';

/**
 * A column header's sort control. The header cell carries `aria-sort`; this
 * is the button inside it, so the column can be sorted from the keyboard
 * like any other button.
 *
 * The active one also says its direction in words. The Date header holds two
 * of these (issue date and due date) under a single `aria-sort`, and the
 * spoken state is what tells them apart.
 */
const props = defineProps<{
    label: string;
    active: boolean;
    direction: 'asc' | 'desc' | null;
}>();

defineEmits<{ sort: [] }>();

const state = computed(() => {
    if (!props.active) {
        return '';
    }

    return props.direction === 'asc'
        ? ', sorted ascending'
        : ', sorted descending';
});
</script>

<template>
    <button
        type="button"
        class="group inline-flex cursor-pointer items-center gap-1 rounded-sm font-medium hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        :class="active ? 'text-foreground' : ''"
        @click="$emit('sort')"
    >
        {{ label }}<span class="sr-only">{{ state }}</span>
        <ArrowUp
            v-if="active && direction === 'asc'"
            class="size-3.5"
            aria-hidden="true"
        />
        <ArrowDown v-else-if="active" class="size-3.5" aria-hidden="true" />
        <ArrowUpDown
            v-else
            class="size-3.5 opacity-40 group-hover:opacity-100"
            aria-hidden="true"
        />
    </button>
</template>
