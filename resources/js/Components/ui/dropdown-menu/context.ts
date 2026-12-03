import type { InjectionKey } from 'vue';

export interface DropdownMenuContext {
    /** Close the menu and hand focus back to its trigger. */
    close: () => void;
}

export const dropdownMenuKey: InjectionKey<DropdownMenuContext> =
    Symbol('dropdown-menu');
