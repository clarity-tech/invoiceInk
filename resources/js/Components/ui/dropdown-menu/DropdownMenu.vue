<script setup lang="ts">
import { Ellipsis } from 'lucide-vue-next';
import {
    nextTick,
    onBeforeUnmount,
    provide,
    ref,
    useId,
    watch,
    type HTMLAttributes,
} from 'vue';
import { dropdownMenuKey } from './context';
import { cn } from '@/lib/utils';

/**
 * A "⋯" button that opens a short list of actions, for the ones that should
 * not sit one click away on every row: something destructive, or rarely used.
 *
 * It follows the WAI-ARIA menu button pattern. Enter, Space or Down opens it
 * on the first item and Up on the last; the arrows, Home and End move between
 * items; Escape closes it and returns to the button; Tab closes it and carries
 * on to the next control after the button. A click anywhere else closes it.
 *
 * The menu is teleported to <body> and placed with fixed coordinates, because
 * the tables it lives in scroll sideways (`overflow-x-auto`), and an overflow
 * container clips anything absolutely positioned inside it, which cut the
 * menu off on the last row.
 */
const props = withDefaults(
    defineProps<{
        /**
         * The trigger shows only an icon, so this is its accessible name.
         * Name the row it acts on: "More actions for Acme Labs".
         */
        label: string;
        /** Which edge of the trigger the menu lines up with. */
        align?: 'start' | 'end';
        class?: HTMLAttributes['class'];
    }>(),
    { align: 'end', class: undefined },
);

defineOptions({ inheritAttrs: false });

const open = ref(false);
const trigger = ref<HTMLButtonElement | null>(null);
const menu = ref<HTMLElement | null>(null);
const position = ref({ top: 0, left: 0 });

const id = useId();
const triggerId = `dropdown-trigger-${id}`;
const menuId = `dropdown-menu-${id}`;

/** Room kept between the menu and the edges of the viewport. */
const VIEWPORT_MARGIN = 8;
/** Space between the trigger and the menu. */
const GAP = 4;

function items(): HTMLElement[] {
    return Array.from(
        menu.value?.querySelectorAll<HTMLElement>(
            '[role="menuitem"]:not([disabled])',
        ) ?? [],
    );
}

/**
 * Below the trigger, flipped above it when there is no room below (the last
 * rows of a list near the bottom of the screen), and kept inside the
 * viewport sideways so a phone never scrolls to reach it.
 */
function place() {
    if (!trigger.value || !menu.value) {
        return;
    }

    const anchor = trigger.value.getBoundingClientRect();
    const { width, height } = menu.value.getBoundingClientRect();
    const viewportWidth = document.documentElement.clientWidth;
    const viewportHeight = window.innerHeight;

    const preferredLeft =
        props.align === 'end' ? anchor.right - width : anchor.left;
    const left = Math.max(
        VIEWPORT_MARGIN,
        Math.min(preferredLeft, viewportWidth - width - VIEWPORT_MARGIN),
    );

    const below = anchor.bottom + GAP;
    const above = anchor.top - GAP - height;
    const fitsBelow = below + height <= viewportHeight - VIEWPORT_MARGIN;
    const top = !fitsBelow && above >= VIEWPORT_MARGIN ? above : below;

    position.value = { top, left };
}

async function show(focus: 'first' | 'last') {
    open.value = true;
    await nextTick();
    place();

    const list = items();
    (focus === 'first' ? list[0] : list[list.length - 1])?.focus();
}

/**
 * Closing returns focus to the trigger unless the user has already put it
 * somewhere else, by clicking another control.
 */
function close(returnFocus = true) {
    if (!open.value) {
        return;
    }

    open.value = false;

    if (returnFocus) {
        trigger.value?.focus();
    }
}

provide(dropdownMenuKey, { close: () => close() });

function toggle() {
    if (open.value) {
        close();
    } else {
        show('first');
    }
}

function onTriggerKeydown(event: KeyboardEvent) {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        show(event.key === 'ArrowDown' ? 'first' : 'last');
    }
}

function onMenuKeydown(event: KeyboardEvent) {
    const list = items();
    const current = list.indexOf(document.activeElement as HTMLElement);

    switch (event.key) {
        case 'ArrowDown':
            event.preventDefault();
            list[(current + 1) % list.length]?.focus();
            break;
        case 'ArrowUp':
            event.preventDefault();
            list[(current - 1 + list.length) % list.length]?.focus();
            break;
        case 'Home':
            event.preventDefault();
            list[0]?.focus();
            break;
        case 'End':
            event.preventDefault();
            list[list.length - 1]?.focus();
            break;
        case 'Escape':
            event.preventDefault();
            close();
            break;
        case 'Tab':
            // Focus goes back to the trigger without preventing the default,
            // so the browser's own Tab then moves on from the trigger to the
            // next (or, with Shift, the previous) control in the row.
            close();
            break;
    }
}

function onPointerDownOutside(event: PointerEvent) {
    const target = event.target as Node | null;

    if (trigger.value?.contains(target) || menu.value?.contains(target)) {
        return;
    }

    close(false);
}

function listen() {
    document.addEventListener('pointerdown', onPointerDownOutside, true);
    window.addEventListener('scroll', place, true);
    window.addEventListener('resize', place);
}

function unlisten() {
    document.removeEventListener('pointerdown', onPointerDownOutside, true);
    window.removeEventListener('scroll', place, true);
    window.removeEventListener('resize', place);
}

watch(open, (isOpen) => (isOpen ? listen() : unlisten()));

onBeforeUnmount(unlisten);
</script>

<template>
    <button
        :id="triggerId"
        ref="trigger"
        v-bind="$attrs"
        type="button"
        aria-haspopup="menu"
        :aria-expanded="open"
        :aria-controls="open ? menuId : undefined"
        :aria-label="label"
        data-slot="dropdown-menu-trigger"
        :class="
            cn(
                'inline-flex size-9 shrink-0 cursor-pointer items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none aria-expanded:bg-muted aria-expanded:text-foreground md:size-8',
                props.class,
            )
        "
        @click="toggle"
        @keydown="onTriggerKeydown"
    >
        <!-- "⋯" unless the caller draws its own, such as a split button's
             chevron. Whatever goes here is decoration: the button is named by
             its label. -->
        <slot name="trigger">
            <Ellipsis class="size-4" aria-hidden="true" />
        </slot>
    </button>
    <Teleport to="body">
        <div
            v-if="open"
            :id="menuId"
            ref="menu"
            role="menu"
            :aria-labelledby="triggerId"
            tabindex="-1"
            data-slot="dropdown-menu"
            class="fixed z-50 min-w-44 rounded-lg border border-border bg-popover p-1 text-popover-foreground shadow-lg outline-none"
            :style="{
                top: `${position.top}px`,
                left: `${position.left}px`,
            }"
            @keydown="onMenuKeydown"
        >
            <slot />
        </div>
    </Teleport>
</template>
