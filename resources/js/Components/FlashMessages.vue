<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { RotateCcw } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, useId } from 'vue';
import { Button } from '@/Components/ui/button';
import { useFlash } from '@/composables/useFlash';

const { flash, hasFlash } = useFlash();
const visible = ref(false);
let hideTimer: ReturnType<typeof setTimeout> | null = null;
let stopListening: (() => void)[] = [];

/** How long a message stays up on its own. */
const PLAIN_MESSAGE_MS = 4000;

/**
 * A message with a Restore button is something to act on, not just to read:
 * four seconds is barely enough to find the button, let alone reach it with a
 * keyboard. It also holds while the pointer or focus is on it (see `isHeld`).
 */
const ACTION_MESSAGE_MS = 10000;

/**
 * Whether the visit under way asked for some props and not the flash. A
 * partial reload leaves every prop it did not ask for at its previous value,
 * so announcing after one would repeat news already shown: a send settling on
 * the document page used to bring "Sending the invoice." back beside "Email
 * sent".
 */
let flashLeftOut = false;

const successBox = ref<HTMLElement | null>(null);
const successTextId = useId();

/**
 * Whether the pointer is over the success message. Reset on every announce:
 * the message can change under a pointer that never leaves -- clicking
 * Restore swaps it for "… restored successfully." right where the pointer
 * is -- and a flag that stuck would hold the next message with a Restore up
 * for good.
 */
let pointerInside = false;

/** The success message carries a URL that undoes what it reports. */
const hasAction = computed(
    () => !!(flash.value.success && flash.value.restore),
);

function clearHideTimer() {
    if (hideTimer) {
        clearTimeout(hideTimer);
        hideTimer = null;
    }
}

/**
 * Someone is on the way to the Restore button, or on it.
 *
 * Focus is read from the document rather than tracked, because a focused
 * element that is removed -- the button, once the restore lands -- does not
 * reliably fire `focusout`, and a stale flag would pin the next message.
 */
function isHeld(): boolean {
    if (!hasAction.value) {
        return false;
    }

    return (
        pointerInside ||
        (!!successBox.value &&
            successBox.value.contains(document.activeElement))
    );
}

function scheduleHide() {
    clearHideTimer();

    if (!visible.value || (hasAction.value && pointerInside)) {
        return;
    }

    hideTimer = setTimeout(
        () => {
            hideTimer = null;

            // Leaving the message schedules this again.
            if (!isHeld()) {
                visible.value = false;
            }
        },
        hasAction.value ? ACTION_MESSAGE_MS : PLAIN_MESSAGE_MS,
    );
}

/**
 * Show whatever the latest response flashed, for four seconds -- ten when it
 * offers a Restore.
 *
 * Tied to the response rather than to the value, because the value is not
 * reliably new. Inertia reuses the previous object for any prop that comes
 * back deep-equal (see `isEqual` in its response handler), so saving twice in
 * a row -- the same page, the same words -- changes nothing a watcher could
 * see, and the second save confirmed itself silently. A visit always fires an
 * event, whatever it carries.
 */
function announce() {
    clearHideTimer();
    pointerInside = false;

    // A page that flashed nothing clears the one still on screen, rather than
    // carrying someone else's news into it.
    visible.value = hasFlash.value;

    if (!hasFlash.value) {
        return;
    }

    scheduleHide();
}

function onPointerEnter() {
    pointerInside = true;

    if (hasAction.value) {
        clearHideTimer();
    }
}

function onPointerLeave() {
    pointerInside = false;

    if (hasAction.value) {
        scheduleHide();
    }
}

function onFocusIn() {
    if (hasAction.value) {
        clearHideTimer();
    }
}

function onFocusOut(event: FocusEvent) {
    // Moving between things inside the message is not leaving it.
    if (
        !hasAction.value ||
        successBox.value?.contains(event.relatedTarget as Node | null)
    ) {
        return;
    }

    scheduleHide();
}

/**
 * Undo in place. The restore actions answer with `back()` and their own
 * "… restored successfully.", which replaces this message through the usual
 * visit events, and their full props bring the record back into the list --
 * including a customer row the list removed optimistically.
 */
function restore() {
    if (!flash.value.restore) {
        return;
    }

    router.post(flash.value.restore, {}, { preserveScroll: true });
}

// The first page of a session arrives with the document rather than through a
// visit, so it is announced here -- during setup, before the first render, so
// the message is in the markup rather than appearing a tick later.
announce();

onMounted(() => {
    stopListening = [
        router.on('start', ({ detail: { visit } }) => {
            flashLeftOut =
                visit.only.length > 0
                    ? !visit.only.includes('flash')
                    : visit.except.includes('flash');
        }),
        router.on('success', () => {
            if (!flashLeftOut) {
                announce();
            }
        }),
    ];
});

onBeforeUnmount(() => {
    clearHideTimer();

    stopListening.forEach((stop) => stop());
});

const showError = computed(() => visible.value && !!flash.value.error);
const showPolite = computed(
    () =>
        visible.value &&
        !!(flash.value.success || flash.value.info || flash.value.message),
);
</script>

<template>
    <div>
        <!--
        The live regions are always in the DOM and only their contents change.
        A region that is inserted and populated in the same tick is commonly
        missed by screen readers, which is what `v-if` on the wrapper used to
        do — so the wrapper stays and the messages come and go inside it.

        Errors are assertive because they report an action that did not happen
        (a failed delete or convert); everything else is polite.

        Layout classes are bound rather than static so an empty region occupies
        no space and adds no margin.

        The Restore button sits inside the polite region, so it is announced
        with the message ("… moved to Trash. Restore") and says what is on
        offer. Its description points back at the message, so reaching it by
        Tab says what it restores.
    -->
        <div
            role="status"
            aria-live="polite"
            aria-atomic="true"
            :class="showPolite ? 'mb-4 px-4 sm:px-0' : ''"
        >
            <template v-if="showPolite">
                <div
                    v-if="flash.success"
                    ref="successBox"
                    class="flex items-center gap-3 rounded-md bg-success-soft/50 p-4"
                    @pointerenter="onPointerEnter"
                    @pointerleave="onPointerLeave"
                    @focusin="onFocusIn"
                    @focusout="onFocusOut"
                >
                    <p
                        :id="successTextId"
                        class="min-w-0 flex-1 text-sm font-medium text-success-soft-foreground"
                    >
                        {{ flash.success }}
                    </p>
                    <Button
                        v-if="hasAction"
                        type="button"
                        variant="outline"
                        size="sm"
                        :aria-describedby="successTextId"
                        @click="restore"
                    >
                        <RotateCcw aria-hidden="true" />
                        Restore
                    </Button>
                </div>
                <div v-if="flash.info" class="rounded-md bg-info-soft/50 p-4">
                    <p class="text-sm font-medium text-info-soft-foreground">
                        {{ flash.info }}
                    </p>
                </div>
                <div
                    v-if="flash.message"
                    class="rounded-md bg-info-soft/50 p-4"
                >
                    <p class="text-sm font-medium text-info-soft-foreground">
                        {{ flash.message }}
                    </p>
                </div>
            </template>
        </div>

        <div
            role="alert"
            aria-live="assertive"
            aria-atomic="true"
            :class="showError ? 'mb-4 px-4 sm:px-0' : ''"
        >
            <div v-if="showError" class="rounded-md bg-destructive-soft/50 p-4">
                <p class="text-sm font-medium text-destructive-soft-foreground">
                    {{ flash.error }}
                </p>
            </div>
        </div>
    </div>
</template>
