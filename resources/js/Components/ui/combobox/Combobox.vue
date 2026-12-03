<script setup lang="ts">
import { X } from 'lucide-vue-next';
import { computed, nextTick, ref, watch, type HTMLAttributes } from 'vue';
import { controlClasses } from '../input';
import type { ComboboxOption } from '.';
import { cn } from '@/lib/utils';

/**
 * A text box that narrows a list as you type, for choosing one of more
 * options than a native `<select>` is comfortable with.
 *
 * Built to the WAI-ARIA combobox pattern: the input keeps focus throughout,
 * the highlighted option is announced through `aria-activedescendant`, and
 * the arrow keys, Enter and Escape behave as in a native picker. There is no
 * listbox library in the app, and one control does not justify adding one.
 */
const props = withDefaults(
    defineProps<{
        id: string;
        options: ComboboxOption[];
        placeholder?: string;
        emptyText?: string;
        /** Spoken name of the clear button, e.g. "Clear customer". */
        clearLabel?: string;
        class?: HTMLAttributes['class'];
    }>(),
    {
        placeholder: '',
        emptyText: 'No matches',
        clearLabel: 'Clear',
        class: undefined,
    },
);

const model = defineModel<string | number | null>({ default: null });

const input = ref<HTMLInputElement | null>(null);
const open = ref(false);
const query = ref('');
const activeIndex = ref(-1);

const listboxId = computed(() => `${props.id}-listbox`);
const optionId = (index: number) => `${props.id}-option-${index}`;

const selected = computed(
    () => props.options.find((option) => option.value === model.value) ?? null,
);

const filtered = computed(() => {
    const term = query.value.trim().toLocaleLowerCase();

    return term === ''
        ? props.options
        : props.options.filter((option) =>
              option.label.toLocaleLowerCase().includes(term),
          );
});

/**
 * Closed, the box shows the choice. Open, it is a search field, with the
 * choice kept as its placeholder so it is not lost from view.
 */
const inputValue = computed(() =>
    open.value ? query.value : (selected.value?.label ?? ''),
);

const inputPlaceholder = computed(() =>
    open.value && selected.value ? selected.value.label : props.placeholder,
);

function openList() {
    if (open.value) {
        return;
    }

    open.value = true;
    query.value = '';

    const current = filtered.value.findIndex(
        (option) => option.value === model.value,
    );
    activeIndex.value = current >= 0 ? current : 0;
}

function close() {
    open.value = false;
    query.value = '';
    activeIndex.value = -1;
}

function choose(option: ComboboxOption) {
    model.value = option.value;
    close();
}

function clear() {
    model.value = null;
    close();
    input.value?.focus();
}

function move(step: number) {
    const count = filtered.value.length;

    if (count === 0) {
        return;
    }

    activeIndex.value = (activeIndex.value + step + count) % count;
}

function onInput(event: Event) {
    query.value = (event.target as HTMLInputElement).value;
    open.value = true;
    activeIndex.value = filtered.value.length > 0 ? 0 : -1;
}

function onKeydown(event: KeyboardEvent) {
    switch (event.key) {
        case 'ArrowDown':
            event.preventDefault();

            if (open.value) {
                move(1);
            } else {
                openList();
            }

            break;
        case 'ArrowUp':
            event.preventDefault();

            if (open.value) {
                move(-1);
            } else {
                openList();
            }

            break;
        case 'Enter':
            if (open.value && filtered.value[activeIndex.value]) {
                event.preventDefault();
                choose(filtered.value[activeIndex.value]);
            }

            break;
        case 'Escape':
            if (open.value) {
                event.preventDefault();
                close();
            }

            break;
        case 'Tab':
            close();
            break;
    }
}

// Keep the highlighted option in view as the arrow keys move through a
// list longer than the panel.
watch(activeIndex, async (index) => {
    if (index < 0) {
        return;
    }

    await nextTick();
    document
        .getElementById(optionId(index))
        ?.scrollIntoView?.({ block: 'nearest' });
});
</script>

<template>
    <div :class="cn('relative', props.class)">
        <input
            :id="id"
            ref="input"
            type="text"
            role="combobox"
            autocomplete="off"
            aria-autocomplete="list"
            :aria-expanded="open"
            :aria-controls="listboxId"
            :aria-activedescendant="
                open && activeIndex >= 0 ? optionId(activeIndex) : undefined
            "
            :value="inputValue"
            :placeholder="inputPlaceholder"
            :class="cn(controlClasses, selected && !open ? 'pr-9' : '')"
            @input="onInput"
            @keydown="onKeydown"
            @click="openList"
            @blur="close"
        />
        <button
            v-if="selected && !open"
            type="button"
            :aria-label="clearLabel"
            class="absolute top-1/2 right-2 flex size-6 -translate-y-1/2 cursor-pointer items-center justify-center rounded text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            @click="clear"
        >
            <X class="size-4" aria-hidden="true" />
        </button>
        <!--
            mousedown is prevented so a click does not blur the input first,
            which would close the list before the option is chosen.
        -->
        <ul
            v-show="open"
            :id="listboxId"
            role="listbox"
            class="absolute z-30 mt-1 max-h-64 w-full min-w-56 overflow-y-auto rounded-md border border-border bg-popover py-1 text-sm text-popover-foreground shadow-lg"
            @mousedown.prevent
        >
            <li
                v-for="(option, index) in filtered"
                :id="optionId(index)"
                :key="option.value"
                role="option"
                :aria-selected="option.value === model"
                class="flex cursor-pointer items-center justify-between gap-3 px-3 py-2"
                :class="[
                    index === activeIndex
                        ? 'bg-accent text-accent-foreground'
                        : '',
                    option.value === model ? 'font-medium' : '',
                ]"
                @mouseenter="activeIndex = index"
                @click="choose(option)"
            >
                <span class="truncate">{{ option.label }}</span>
                <span
                    v-if="option.hint"
                    class="shrink-0 text-xs text-muted-foreground"
                    >{{ option.hint }}</span
                >
            </li>
            <li
                v-if="filtered.length === 0"
                class="px-3 py-2 text-muted-foreground"
                role="presentation"
            >
                {{ emptyText }}
            </li>
        </ul>
    </div>
</template>
