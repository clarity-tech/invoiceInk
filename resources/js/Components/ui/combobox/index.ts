export { default as Combobox } from './Combobox.vue';

/** One choice in a Combobox. `hint` is shown muted beside the label. */
export interface ComboboxOption {
    value: string | number;
    label: string;
    hint?: string;
}
