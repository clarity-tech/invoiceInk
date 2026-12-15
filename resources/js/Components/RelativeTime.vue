<script setup lang="ts">
import { computed } from 'vue';
import { formatDateTime } from '@/composables/useFormatDate';
import { relativeTime, useNow } from '@/composables/useRelativeTime';

/**
 * "3 days ago", keeping the exact moment in the tooltip and in `datetime`.
 * Keeps itself current while the page stays open.
 */
const props = defineProps<{
    value: string | null | undefined;
}>();

const now = useNow();

const text = computed(() => relativeTime(props.value, now.value));
const exact = computed(() => formatDateTime(props.value));
</script>

<template>
    <time :datetime="value ?? undefined" :title="exact || undefined">{{
        text
    }}</time>
</template>
