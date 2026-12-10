<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import {
    ArrowRight,
    ArrowUp,
    FileText,
    History,
    LayoutDashboard,
    SquarePen,
    Square,
    Trash2,
    User,
    X,
} from 'lucide-vue-next';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import InkyMark from './InkyMark.vue';
import InkyMessage from './InkyMessage.vue';
import { formatDate } from '@/composables/useFormatDate';
import { useInky } from '@/composables/useInky';
import {
    MAX_MESSAGE_LENGTH,
    deriveInkyContext,
    messageLength,
    starterPrompts,
} from '@/lib/inky';

const page = usePage();
const inky = useInky();
const { state } = inky;

// --- Whose conversation this is ------------------------------------------

const auth = computed(
    () =>
        (page.props.auth ?? {}) as {
            user?: { id: number } | null;
            currentTeam?: { id: number } | null;
        },
);

watch(
    () => [auth.value.user?.id, auth.value.currentTeam?.id] as const,
    ([userId, teamId]) => {
        if (userId !== undefined && teamId !== undefined) {
            inky.bindScope(userId, teamId);
        }
    },
    { immediate: true },
);

// --- The page the user is on ---------------------------------------------

const pageContext = computed(() =>
    deriveInkyContext(
        page.component as string | undefined,
        page.props as Record<string, unknown>,
    ),
);

const starters = computed(() =>
    starterPrompts(pageContext.value.context?.page),
);

const chipIcon = computed(() => {
    const context = pageContext.value.context;

    if (context?.invoice_id) {
        return FileText;
    }

    return context?.customer_id ? User : LayoutDashboard;
});

// --- Composer -------------------------------------------------------------

const input = ref<HTMLTextAreaElement | null>(null);
const count = computed(() => messageLength(state.draft));
const tooLong = computed(() => count.value > MAX_MESSAGE_LENGTH);
const showCounter = computed(() => count.value >= MAX_MESSAGE_LENGTH - 200);
const canSend = computed(
    () => !state.streaming && state.draft.trim() !== '' && !tooLong.value,
);

function resizeInput() {
    const el = input.value;

    if (el) {
        el.style.height = 'auto';
        el.style.height = `${Math.min(el.scrollHeight, 144)}px`;
    }
}

function focusInput() {
    input.value?.focus({ preventScroll: true });
}

function submit() {
    if (!canSend.value) {
        return;
    }

    stickToEnd = true;
    void inky.send(state.draft, pageContext.value.context);
}

function ask(prompt: string) {
    // Sending clears the composer; a half-typed message is not the prompt's to take.
    const unsent = state.draft;

    stickToEnd = true;
    void inky.send(prompt, pageContext.value.context);
    state.draft = unsent;
}

function onEnter(event: KeyboardEvent) {
    // Enter that confirms an IME's composition is not a send.
    if (event.isComposing) {
        return;
    }

    event.preventDefault();
    submit();
}

function startOver() {
    inky.newChat();
    historyOpen.value = false;
    void nextTick(focusInput);
}

watch(
    () => state.draft,
    () => void nextTick(resizeInput),
);

// Disabled while it streams, so it has lost focus by the time the answer ends.
watch(
    () => state.streaming,
    (streaming) => {
        if (!streaming && state.open) {
            void nextTick(() => {
                if (
                    !document.activeElement ||
                    document.activeElement === document.body
                ) {
                    focusInput();
                }
            });
        }
    },
);

// --- Reading the answer ------------------------------------------------------

const scroller = ref<HTMLElement | null>(null);
let stickToEnd = true;

function onScroll() {
    const el = scroller.value;

    if (el) {
        stickToEnd = el.scrollHeight - el.scrollTop - el.clientHeight < 64;
    }
}

function scrollToEnd() {
    const el = scroller.value;

    if (el) {
        el.scrollTop = el.scrollHeight;
    }
}

/** Anything that changes what is on screen, so the view follows a growing answer. */
const shape = computed(() => {
    const last = state.messages[state.messages.length - 1];

    return [
        state.messages.length,
        last?.content.length,
        last?.figures.length,
        last?.working,
        last?.status,
        state.loadingConversation,
    ].join('|');
});

watch(shape, () => {
    if (stickToEnd) {
        void nextTick(scrollToEnd);
    }
});

watch(
    () => state.conversationId,
    () => {
        stickToEnd = true;
    },
);

watch(scroller, (el) => {
    if (el) {
        scrollToEnd();
    }
});

// --- History -----------------------------------------------------------------

const historyOpen = ref(false);
const historyBox = ref<HTMLElement | null>(null);
const confirming = ref<string | null>(null);

async function toggleHistory() {
    historyOpen.value = !historyOpen.value;
    confirming.value = null;

    if (historyOpen.value) {
        await inky.loadHistory();
    }
}

function openConversation(id: string) {
    historyOpen.value = false;
    stickToEnd = true;
    void inky.loadConversation(id);
}

function remove(id: string) {
    confirming.value = null;
    void inky.deleteConversation(id);
}

function when(iso: string): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const days = Math.round(
        (new Date().setHours(0, 0, 0, 0) -
            new Date(date).setHours(0, 0, 0, 0)) /
            86_400_000,
    );

    if (days === 0) {
        return 'Today';
    }

    return days === 1 ? 'Yesterday' : formatDate(iso);
}

function onPointerDown(event: PointerEvent) {
    const target = event.target as Node | null;

    if (
        historyOpen.value &&
        target &&
        !historyBox.value?.contains(target) &&
        !(target as HTMLElement).closest?.('[data-history-toggle]')
    ) {
        historyOpen.value = false;
    }
}

// --- Open and close ----------------------------------------------------------

const root = ref<HTMLElement | null>(null);
let opener: HTMLElement | null = null;

watch(
    () => state.open,
    (open, wasOpen) => {
        if (open && !wasOpen) {
            // Only a change of state moves focus, not this panel being built
            // again for the next page: on a phone that would raise the keyboard
            // on every navigation.
            opener = document.activeElement as HTMLElement | null;
            void nextTick(focusInput);
        } else if (!open && wasOpen) {
            const here = document.activeElement;
            const inside =
                !here || here === document.body || !!root.value?.contains(here);

            historyOpen.value = false;

            if (inside) {
                void nextTick(returnFocus);
            }
        }
    },
);

function returnFocus() {
    if (opener?.isConnected) {
        opener.focus();

        return;
    }

    for (const launcher of document.querySelectorAll<HTMLElement>(
        '[data-inky-launcher]',
    )) {
        launcher.focus();

        if (document.activeElement === launcher) {
            return;
        }
    }
}

/** Esc, with focus in the panel: the history first if it is open, else the panel. */
function onEscape() {
    if (historyOpen.value) {
        historyOpen.value = false;

        return;
    }

    inky.close();
}

let unregisterShortcut: (() => void) | null = null;

onMounted(() => {
    unregisterShortcut = inky.registerShortcut();
    document.addEventListener('pointerdown', onPointerDown);
    void inky.ensureLoaded();
    resizeInput();
});

onBeforeUnmount(() => {
    unregisterShortcut?.();
    document.removeEventListener('pointerdown', onPointerDown);
});

const iconButton =
    'inline-flex size-11 shrink-0 items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-accent hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:pointer-events-none disabled:opacity-40 md:size-8';
</script>

<template>
    <div>
        <Transition
            enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
            enter-from-class="opacity-0 max-md:translate-y-4 md:translate-x-4"
            leave-active-class="transition duration-150 ease-in motion-reduce:transition-none"
            leave-to-class="opacity-0 max-md:translate-y-4 md:translate-x-4"
        >
            <!--
                Not modal: nothing dims, nothing is inert, and on a desktop the
                page beside it stays readable and clickable. Below md it is a
                sheet over everything, the tab bar included (the bar steps
                aside for the keyboard anyway, which would leave a gap).
                Dialogs are z-50 and open above it.
            -->
            <section
                v-if="state.open"
                id="inky-panel"
                ref="root"
                role="dialog"
                aria-label="Inky"
                class="fixed inset-0 z-40 flex flex-col bg-canvas pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)] text-foreground md:inset-y-0 md:right-0 md:left-auto md:w-105 md:border-l md:border-border md:pt-0 md:pb-0 md:shadow-2xl"
                @keydown.esc="onEscape"
            >
                <!-- Header -->
                <header
                    class="relative flex h-14 shrink-0 items-center gap-1 border-b border-border bg-card pr-2 pl-4 md:h-12 md:pr-1.5"
                >
                    <InkyMark class="size-6 shrink-0 text-primary" />
                    <div class="mr-auto ml-2 min-w-0">
                        <h2
                            class="text-sm leading-tight font-semibold text-foreground"
                        >
                            Inky
                        </h2>
                        <p
                            v-if="state.title"
                            class="truncate text-xs leading-tight text-muted-foreground"
                        >
                            {{ state.title }}
                        </p>
                    </div>

                    <button
                        type="button"
                        :class="iconButton"
                        aria-label="New chat"
                        title="New chat"
                        :disabled="
                            state.messages.length === 0 && !state.conversationId
                        "
                        @click="startOver"
                    >
                        <SquarePen class="size-4.5" aria-hidden="true" />
                    </button>
                    <button
                        type="button"
                        data-history-toggle
                        :class="[
                            iconButton,
                            historyOpen && 'bg-accent text-foreground',
                        ]"
                        aria-label="History"
                        title="History"
                        aria-haspopup="true"
                        :aria-expanded="historyOpen"
                        @click="toggleHistory"
                    >
                        <History class="size-4.5" aria-hidden="true" />
                    </button>
                    <button
                        type="button"
                        :class="iconButton"
                        aria-label="Close Inky"
                        title="Close (Esc)"
                        @click="inky.close()"
                    >
                        <X class="size-4.5" aria-hidden="true" />
                    </button>

                    <!-- History: a list under the header, not a menu, because each row has two buttons. -->
                    <div
                        v-if="historyOpen"
                        ref="historyBox"
                        class="absolute inset-x-2 top-full z-10 mt-1 max-h-[min(24rem,60vh)] overflow-y-auto overscroll-contain rounded-xl border border-border bg-popover p-1 text-popover-foreground shadow-lg"
                        aria-label="Past conversations"
                        role="region"
                    >
                        <p
                            v-if="
                                state.historyStatus === 'loading' &&
                                state.history.length === 0
                            "
                            class="px-3 py-4 text-sm text-muted-foreground"
                        >
                            Loading...
                        </p>
                        <p
                            v-else-if="
                                state.historyStatus === 'error' &&
                                state.history.length === 0
                            "
                            class="px-3 py-4 text-sm text-muted-foreground"
                        >
                            Past conversations could not be loaded.
                        </p>
                        <p
                            v-else-if="state.history.length === 0"
                            class="px-3 py-4 text-sm text-muted-foreground"
                        >
                            No past conversations yet.
                        </p>
                        <ul v-else class="space-y-0.5">
                            <li
                                v-for="entry in state.history"
                                :key="entry.id"
                                class="flex items-center gap-1 rounded-lg"
                                :class="
                                    entry.id === state.conversationId
                                        ? 'bg-primary-soft/50'
                                        : 'hover:bg-muted'
                                "
                            >
                                <template v-if="confirming === entry.id">
                                    <span
                                        class="min-w-0 flex-1 truncate px-3 text-sm text-foreground"
                                    >
                                        Delete this conversation?
                                    </span>
                                    <button
                                        type="button"
                                        class="h-11 rounded-lg px-3 text-sm font-medium text-destructive hover:bg-destructive-soft md:h-8"
                                        @click="remove(entry.id)"
                                    >
                                        Delete
                                    </button>
                                    <button
                                        type="button"
                                        class="h-11 rounded-lg px-3 text-sm text-muted-foreground hover:bg-accent md:h-8"
                                        @click="confirming = null"
                                    >
                                        Keep
                                    </button>
                                </template>
                                <template v-else>
                                    <button
                                        type="button"
                                        class="flex min-h-11 min-w-0 flex-1 flex-col items-start justify-center rounded-lg px-3 py-1.5 text-left focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none md:min-h-9"
                                        @click="openConversation(entry.id)"
                                    >
                                        <span
                                            class="w-full truncate text-sm font-medium text-foreground"
                                            >{{
                                                entry.title || 'Untitled'
                                            }}</span
                                        >
                                        <span
                                            class="text-xs text-muted-foreground"
                                            >{{ when(entry.updated_at) }}</span
                                        >
                                    </button>
                                    <button
                                        type="button"
                                        :class="iconButton"
                                        :aria-label="`Delete ${entry.title || 'conversation'}`"
                                        @click="confirming = entry.id"
                                    >
                                        <Trash2
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </template>
                            </li>
                        </ul>
                    </div>
                </header>

                <!-- The conversation. The live region: each answer is read once, when it is whole. -->
                <div
                    ref="scroller"
                    role="log"
                    aria-label="Conversation"
                    aria-live="polite"
                    :aria-busy="state.streaming"
                    class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-4 py-4"
                    @scroll.passive="onScroll"
                >
                    <div
                        v-if="state.loadingConversation"
                        class="space-y-3 pt-2"
                        aria-hidden="true"
                    >
                        <div
                            class="ml-auto h-9 w-2/3 rounded-2xl bg-primary-soft/60 motion-safe:animate-pulse"
                        />
                        <div
                            class="h-3 w-full rounded bg-muted-foreground/15 motion-safe:animate-pulse"
                        />
                        <div
                            class="h-3 w-5/6 rounded bg-muted-foreground/15 motion-safe:animate-pulse"
                        />
                    </div>

                    <!-- Empty: what Inky is, and where to begin. -->
                    <div
                        v-else-if="state.messages.length === 0"
                        class="flex min-h-full flex-col justify-center pb-4"
                        data-inky-empty
                    >
                        <span
                            class="mb-3 inline-flex size-11 items-center justify-center rounded-2xl bg-primary-soft"
                        >
                            <InkyMark class="size-7 text-primary" />
                        </span>
                        <p
                            class="max-w-xs text-sm leading-relaxed text-soft-foreground"
                        >
                            Ask about your invoices, customers and payments. I
                            read your data; I never change it.
                        </p>
                        <ul class="mt-5 space-y-2">
                            <li v-for="prompt in starters" :key="prompt">
                                <button
                                    type="button"
                                    class="group flex min-h-11 w-full items-center justify-between gap-3 rounded-xl border border-border bg-card px-3.5 py-2.5 text-left text-sm text-foreground shadow-sm transition-colors hover:border-primary/40 hover:bg-primary-soft/30 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    @click="ask(prompt)"
                                >
                                    <span class="min-w-0">{{ prompt }}</span>
                                    <ArrowRight
                                        class="size-4 shrink-0 text-faint-foreground transition-transform group-hover:text-primary motion-safe:group-hover:translate-x-0.5"
                                        aria-hidden="true"
                                    />
                                </button>
                            </li>
                        </ul>
                    </div>

                    <div v-else class="space-y-5">
                        <InkyMessage
                            v-for="message in state.messages"
                            :key="message.key"
                            :message="message"
                        />
                    </div>
                </div>

                <!-- Composer -->
                <div
                    class="shrink-0 border-t border-border bg-card px-3 pt-2.5 pb-3"
                >
                    <p
                        v-if="state.error"
                        role="alert"
                        class="mb-2 flex items-start gap-2 rounded-lg bg-destructive-soft px-3 py-2 text-sm text-destructive-soft-foreground"
                    >
                        <span class="min-w-0 flex-1 break-words">{{
                            state.error
                        }}</span>
                        <button
                            type="button"
                            class="-mr-1 inline-flex size-6 shrink-0 items-center justify-center rounded hover:bg-destructive/10"
                            aria-label="Dismiss"
                            @click="state.error = null"
                        >
                            <X class="size-3.5" aria-hidden="true" />
                        </button>
                    </p>

                    <p
                        v-if="pageContext.label"
                        class="mb-2 inline-flex max-w-full items-center gap-1.5 rounded-full bg-primary-soft/50 py-1 pr-3 pl-2 text-xs text-primary-soft-foreground"
                        data-inky-context
                    >
                        <component
                            :is="chipIcon"
                            class="size-3.5 shrink-0"
                            aria-hidden="true"
                        />
                        <span class="min-w-0 truncate"
                            >Looking at
                            <span class="font-medium">{{
                                pageContext.label
                            }}</span></span
                        >
                    </p>

                    <form
                        class="flex items-end gap-2 rounded-2xl border border-input bg-background py-1.5 pr-1.5 pl-3.5 transition-colors focus-within:border-ring focus-within:ring-1 focus-within:ring-ring"
                        @submit.prevent="submit"
                    >
                        <textarea
                            id="inky-input"
                            ref="input"
                            v-model="state.draft"
                            rows="1"
                            aria-label="Message Inky"
                            :placeholder="
                                state.streaming
                                    ? 'Inky is answering'
                                    : 'Ask Inky'
                            "
                            :disabled="state.streaming"
                            class="max-h-36 min-h-6 min-w-0 flex-1 resize-none self-center border-0 bg-transparent p-0 text-base leading-6 text-foreground placeholder:text-muted-foreground focus:ring-0 focus:outline-none disabled:opacity-60 md:text-sm"
                            @keydown.enter.exact="onEnter"
                        />
                        <button
                            v-if="state.streaming"
                            type="button"
                            class="inline-flex size-11 shrink-0 items-center justify-center rounded-full bg-foreground text-background transition hover:opacity-85 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none md:size-9"
                            aria-label="Stop"
                            title="Stop"
                            @click="inky.stop()"
                        >
                            <Square
                                class="size-3.5 fill-current"
                                aria-hidden="true"
                            />
                        </button>
                        <button
                            v-else
                            type="submit"
                            class="inline-flex size-11 shrink-0 items-center justify-center rounded-full bg-primary text-primary-foreground transition hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none disabled:bg-secondary disabled:text-faint-foreground md:size-9"
                            aria-label="Send"
                            title="Send"
                            :disabled="!canSend"
                        >
                            <ArrowUp class="size-4.5" aria-hidden="true" />
                        </button>
                    </form>

                    <p
                        v-if="showCounter"
                        class="mt-1.5 text-right text-xs tabular-nums"
                        :class="
                            tooLong
                                ? 'font-medium text-destructive'
                                : 'text-muted-foreground'
                        "
                        :role="tooLong ? 'alert' : undefined"
                        data-inky-counter
                    >
                        {{ count.toLocaleString('en-US') }} /
                        {{ MAX_MESSAGE_LENGTH.toLocaleString('en-US') }}
                    </p>
                </div>
            </section>
        </Transition>
    </div>
</template>
