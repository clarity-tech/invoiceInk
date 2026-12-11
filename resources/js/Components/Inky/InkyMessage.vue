<script setup lang="ts">
import { CircleAlert } from 'lucide-vue-next';
import { computed } from 'vue';
import InkyFigure from './InkyFigure.vue';
import InkyMark from './InkyMark.vue';
import type { ChatMessage } from '@/composables/useInky';
import { isKnownFigure } from '@/lib/inky';
import { renderInkyText } from '@/lib/inkyText';

const props = defineProps<{
    message: ChatMessage;
}>();

const streaming = computed(() => props.message.status === 'streaming');
const figures = computed(() => props.message.figures.filter(isKnownFigure));
const blocks = computed(() =>
    renderInkyText(props.message.content, { streaming: streaming.value }),
);

/** Nothing has come back yet, and no lookup has been named. */
const thinking = computed(
    () =>
        streaming.value &&
        !props.message.working &&
        !props.message.content &&
        figures.value.length === 0,
);
</script>

<template>
    <div v-if="message.role === 'user'" class="flex justify-end">
        <!-- You: plain text in a soft violet bubble, never rendered as markdown. -->
        <p
            class="max-w-[85%] rounded-2xl rounded-br-md bg-primary-soft px-3.5 py-2 text-sm leading-relaxed break-words whitespace-pre-wrap text-primary-soft-foreground"
        >
            {{ message.content }}
        </p>
    </div>

    <div v-else class="min-w-0 space-y-3" data-inky-reply>
        <!--
            Inky: no bubble. The answer sits on the panel itself, figures first
            and the words that explain them below, so it reads like a page of
            the app and not a chat.
        -->
        <InkyFigure
            v-for="figure in figures"
            :key="figure.id"
            :figure="figure"
        />

        <div
            v-if="blocks.length > 0"
            class="space-y-2.5 text-sm leading-relaxed text-foreground"
        >
            <template v-for="(block, index) in blocks" :key="index">
                <p
                    v-if="block.type === 'paragraph'"
                    class="break-words whitespace-pre-line"
                >
                    <template v-for="(span, at) in block.spans" :key="at">
                        <strong v-if="span.bold" class="font-semibold">{{
                            span.text
                        }}</strong>
                        <template v-else>{{ span.text }}</template>
                    </template>
                </p>
                <component
                    :is="block.type === 'bullets' ? 'ul' : 'ol'"
                    v-else
                    :start="block.type === 'numbered' ? block.start : undefined"
                    class="space-y-1 pl-5 marker:text-muted-foreground"
                    :class="
                        block.type === 'bullets' ? 'list-disc' : 'list-decimal'
                    "
                >
                    <li
                        v-for="(item, at) in block.items"
                        :key="at"
                        class="pl-0.5 break-words"
                    >
                        <template v-for="(span, spanAt) in item" :key="spanAt">
                            <strong v-if="span.bold" class="font-semibold">{{
                                span.text
                            }}</strong>
                            <template v-else>{{ span.text }}</template>
                        </template>
                    </li>
                </component>
            </template>
        </div>

        <!-- Working: the lookup under way, in the quiet voice of a status line. -->
        <div
            v-if="streaming && (message.working || thinking)"
            class="flex items-center gap-2 text-sm text-muted-foreground"
            data-inky-working
        >
            <InkyMark
                class="size-4 shrink-0 text-primary motion-safe:animate-pulse"
            />
            <span class="min-w-0 truncate">{{
                message.working ?? 'Thinking'
            }}</span>
            <span class="flex shrink-0 gap-0.5" aria-hidden="true">
                <span
                    v-for="delay in [0, 150, 300]"
                    :key="delay"
                    class="size-1 rounded-full bg-muted-foreground/70 motion-safe:animate-pulse"
                    :style="{ animationDelay: `${delay}ms` }"
                />
            </span>
        </div>

        <p
            v-if="message.status === 'error' && message.error"
            class="flex items-start gap-2 rounded-lg bg-destructive-soft px-3 py-2 text-sm text-destructive-soft-foreground"
            data-inky-error
        >
            <CircleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <span class="min-w-0 break-words">{{ message.error }}</span>
        </p>
        <p
            v-else-if="message.status === 'stopped'"
            class="text-xs text-muted-foreground italic"
        >
            Stopped
        </p>
    </div>
</template>
