<script setup lang="ts">
import { inject, type Component, type HTMLAttributes } from 'vue';
import { dropdownMenuKey } from './context';
import { cn } from '@/lib/utils';

const props = withDefaults(
    defineProps<{
        variant?: 'default' | 'destructive';
        /**
         * Render as something other than a `<button>`, as `ui/button` does:
         * Inertia's `Link` (with an `href`) for an item that goes somewhere, so
         * cmd-, ctrl- and middle-click still open it in a new tab.
         */
        as?: string | Component;
        class?: HTMLAttributes['class'];
    }>(),
    { variant: 'default', as: 'button', class: undefined },
);

const emit = defineEmits<{ select: [] }>();

const menu = inject(dropdownMenuKey, null);

/**
 * The menu closes, and focus is back on its trigger, before the action runs.
 * An action that opens a dialog therefore records the trigger as the place to
 * return to when the dialog is dismissed, rather than this item, which is
 * gone by then.
 */
function select() {
    menu?.close();
    emit('select');
}

/**
 * Space activates a menu item. A button does that by itself; a link only
 * answers Enter, so it is clicked here, which also lets a link's own handler
 * make the visit.
 */
function onKeydown(event: KeyboardEvent) {
    if (props.as !== 'button' && event.key === ' ') {
        event.preventDefault();
        (event.currentTarget as HTMLElement).click();
    }
}
</script>

<template>
    <component
        :is="as"
        :type="as === 'button' ? 'button' : undefined"
        role="menuitem"
        tabindex="-1"
        data-slot="dropdown-menu-item"
        :class="
            cn(
                'flex w-full cursor-pointer items-center gap-2 rounded-md px-3 py-2.5 text-left text-sm font-medium outline-none select-none md:py-2 [&_svg]:size-4 [&_svg]:shrink-0',
                variant === 'destructive'
                    ? 'text-destructive hover:bg-destructive-soft focus-visible:bg-destructive-soft'
                    : 'text-popover-foreground hover:bg-muted focus-visible:bg-muted',
                props.class,
            )
        "
        @click="select"
        @keydown="onKeydown"
    >
        <slot />
    </component>
</template>
