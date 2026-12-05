import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { Combobox } from '@/Components/ui/combobox';

const options = [
    { value: 1, label: 'Acme Labs' },
    { value: 2, label: 'Lakeside Clinic', hint: 'Archived' },
    { value: 3, label: 'Northwind Traders' },
];

function mountCombobox(modelValue: number | null = null) {
    return mount(Combobox, {
        props: {
            id: 'customer-filter',
            options,
            modelValue,
            placeholder: 'All customers',
            clearLabel: 'Show all customers',
        },
        attachTo: document.body,
    });
}

function optionLabels(wrapper: ReturnType<typeof mountCombobox>) {
    return wrapper
        .findAll('[role="option"]')
        .map((option) => option.find('span').text());
}

describe('Combobox', () => {
    it('is a collapsed combobox showing the current choice', () => {
        const wrapper = mountCombobox(3);
        const input = wrapper.get<HTMLInputElement>('input');

        expect(input.attributes('role')).toBe('combobox');
        expect(input.attributes('aria-expanded')).toBe('false');
        expect(input.attributes('aria-controls')).toBe(
            'customer-filter-listbox',
        );
        expect(input.element.value).toBe('Northwind Traders');
    });

    it('narrows the options as you type, ignoring case', async () => {
        const wrapper = mountCombobox();

        await wrapper.get('input').setValue('LAKE');

        expect(wrapper.get('input').attributes('aria-expanded')).toBe('true');
        expect(optionLabels(wrapper)).toEqual(['Lakeside Clinic']);
        expect(wrapper.text()).toContain('Archived');
    });

    it('says so when nothing matches', async () => {
        const wrapper = mountCombobox();

        await wrapper.get('input').setValue('Zephyr');

        expect(optionLabels(wrapper)).toEqual([]);
        expect(wrapper.text()).toContain('No matches');
    });

    it('chooses with the arrow keys and Enter, announcing the highlight', async () => {
        const wrapper = mountCombobox();
        const input = wrapper.get('input');

        await input.trigger('keydown', { key: 'ArrowDown' });

        expect(input.attributes('aria-expanded')).toBe('true');
        expect(input.attributes('aria-activedescendant')).toBe(
            'customer-filter-option-0',
        );

        await input.trigger('keydown', { key: 'ArrowDown' });
        await input.trigger('keydown', { key: 'ArrowDown' });
        await input.trigger('keydown', { key: 'ArrowDown' });

        // Wraps from the last option back to the first.
        expect(input.attributes('aria-activedescendant')).toBe(
            'customer-filter-option-0',
        );

        await input.trigger('keydown', { key: 'ArrowUp' });
        await input.trigger('keydown', { key: 'Enter' });

        expect(wrapper.emitted('update:modelValue')).toEqual([[3]]);
        expect(input.attributes('aria-expanded')).toBe('false');
    });

    it('chooses with a click', async () => {
        const wrapper = mountCombobox();

        await wrapper.get('input').trigger('click');
        await wrapper.findAll('[role="option"]')[1].trigger('click');

        expect(wrapper.emitted('update:modelValue')).toEqual([[2]]);
    });

    it('marks the current choice as selected and starts there', async () => {
        const wrapper = mountCombobox(2);

        await wrapper.get('input').trigger('click');

        const selected = wrapper.findAll('[aria-selected="true"]');
        expect(selected).toHaveLength(1);
        expect(selected[0].text()).toContain('Lakeside Clinic');
        expect(wrapper.get('input').attributes('aria-activedescendant')).toBe(
            'customer-filter-option-1',
        );
        // The box empties for searching but keeps the choice in view.
        expect(wrapper.get('input').attributes('placeholder')).toBe(
            'Lakeside Clinic',
        );
    });

    it('closes on Escape without changing the choice', async () => {
        const wrapper = mountCombobox(1);
        const input = wrapper.get<HTMLInputElement>('input');

        await input.setValue('North');
        await input.trigger('keydown', { key: 'Escape' });

        expect(input.attributes('aria-expanded')).toBe('false');
        expect(input.element.value).toBe('Acme Labs');
        expect(wrapper.emitted('update:modelValue')).toBeUndefined();
    });

    it('clears the choice with a labelled button', async () => {
        const wrapper = mountCombobox(1);

        await wrapper
            .get('button[aria-label="Show all customers"]')
            .trigger('click');

        expect(wrapper.emitted('update:modelValue')).toEqual([[null]]);
    });

    it('offers no clear button with nothing chosen', () => {
        const wrapper = mountCombobox();

        expect(wrapper.find('button').exists()).toBe(false);
    });
});
