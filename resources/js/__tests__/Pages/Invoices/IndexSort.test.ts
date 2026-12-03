import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { makeInvoice } from '../../helpers';

const { mockRouterGet } = vi.hoisted(() => ({ mockRouterGet: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Link: { template: '<a><slot /></a>' },
    router: { get: mockRouterGet },
    usePage: () => ({
        props: {
            auth: { currentTeam: { id: 1, role: 'owner', permissions: ['*'] } },
            flash: {},
        },
    }),
}));

import InvoicesIndex from '@/Pages/Invoices/Index.vue';

type Filters = {
    type: 'invoice' | 'estimate' | null;
    status: string | null;
    sort: 'number' | 'total' | 'issued' | 'due' | null;
    direction: 'asc' | 'desc' | null;
    per_page?: number;
};

const unsorted: Filters = {
    type: null,
    status: null,
    sort: null,
    direction: null,
};

function mountWith(filters: Partial<Filters> = {}) {
    return mount(InvoicesIndex, {
        props: {
            invoices: {
                data: [makeInvoice({ id: 1 })],
                current_page: 1,
                last_page: 1,
                per_page: 10,
                total: 1,
                links: [],
            },
            filters: { ...unsorted, ...filters },
            statusOptionsByTab: {
                all: { sent: 'Sent', paid: 'Paid' },
                invoice: { sent: 'Sent', paid: 'Paid' },
                estimate: { sent: 'Sent' },
            },
            aiDrafting: false,
        },
        global: {
            stubs: {
                AppLayout: { template: '<div><slot /></div>' },
                AiDraftButton: { template: '<button>Draft with AI</button>' },
                MoneyDisplay: { template: '<span />' },
                StatusBadge: { template: '<span />' },
            },
        },
    });
}

/** The header button whose visible label is this, e.g. "Total". */
function sortButton(wrapper: ReturnType<typeof mountWith>, label: string) {
    return wrapper
        .findAll('thead button')
        .find((button) => button.text().startsWith(label))!;
}

function header(wrapper: ReturnType<typeof mountWith>, label: string) {
    return wrapper
        .findAll('thead th')
        .find((th) => th.text().startsWith(label))!;
}

describe('Invoices/Index sorting', () => {
    beforeEach(() => {
        mockRouterGet.mockClear();
    });

    it('makes Number, Total, Date and Due buttons, with no column marked sorted', () => {
        const wrapper = mountWith();

        expect(
            wrapper.findAll('thead button').map((button) => button.text()),
        ).toEqual(['Number', 'Total', 'Date', 'Due']);
        expect(wrapper.findAll('thead th[aria-sort]')).toHaveLength(0);
    });

    it('sorts a column in its first direction on the first click', async () => {
        const wrapper = mountWith();

        await sortButton(wrapper, 'Total').trigger('click');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { sort: 'total', direction: 'desc' },
            expect.objectContaining({ preserveState: true, replace: true }),
        );

        await sortButton(wrapper, 'Number').trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { sort: 'number', direction: 'asc' },
            expect.any(Object),
        );
    });

    it('reverses on the second click and goes back to newest first on the third', async () => {
        const wrapper = mountWith({ sort: 'total', direction: 'desc' });

        await sortButton(wrapper, 'Total').trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { sort: 'total', direction: 'asc' },
            expect.any(Object),
        );

        await wrapper.setProps({
            filters: { ...unsorted, sort: 'total', direction: 'asc' },
        });
        await sortButton(wrapper, 'Total').trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            {},
            expect.any(Object),
        );
    });

    it('marks the sorted column with aria-sort and says the direction', () => {
        const wrapper = mountWith({ sort: 'total', direction: 'asc' });

        expect(header(wrapper, 'Total').attributes('aria-sort')).toBe(
            'ascending',
        );
        expect(header(wrapper, 'Number').attributes('aria-sort')).toBe(
            undefined,
        );
        expect(sortButton(wrapper, 'Total').text()).toBe(
            'Total, sorted ascending',
        );
    });

    it('tells the two date buttons apart under one aria-sort', () => {
        const wrapper = mountWith({ sort: 'due', direction: 'asc' });

        expect(header(wrapper, 'Date').attributes('aria-sort')).toBe(
            'ascending',
        );
        expect(sortButton(wrapper, 'Due').text()).toBe('Due, sorted ascending');
        expect(sortButton(wrapper, 'Date').text()).toBe('Date');
    });

    it('keeps the tab and status when sorting, and the sort when changing tab', async () => {
        const wrapper = mountWith({ type: 'invoice', status: 'sent' });

        await sortButton(wrapper, 'Due').trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { type: 'invoice', status: 'sent', sort: 'due', direction: 'asc' },
            expect.any(Object),
        );

        await wrapper
            .findAll('button')
            .find((b) => b.text() === 'All')!
            .trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { status: 'sent', sort: 'due', direction: 'asc' },
            expect.any(Object),
        );
    });

    it('keeps a chosen page size when sorting, back on page one', async () => {
        const wrapper = mountWith({ per_page: 10 });

        await sortButton(wrapper, 'Total').trigger('click');

        // The query is rebuilt whole, so no page number comes along.
        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { sort: 'total', direction: 'desc', per_page: '10' },
            expect.any(Object),
        );
    });

    it('keeps the sort when the page size changes', async () => {
        const wrapper = mountWith({ sort: 'due', direction: 'asc' });

        await wrapper.setProps({
            invoices: {
                data: [makeInvoice({ id: 1 })],
                current_page: 1,
                last_page: 2,
                per_page: 25,
                total: 30,
                links: [],
            },
        });
        await wrapper.get('select#per-page').setValue('50');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { sort: 'due', direction: 'asc', per_page: '50' },
            expect.any(Object),
        );
    });

    it('offers the same orders as a select for a phone, where headers are hidden', async () => {
        const wrapper = mountWith();
        const select = wrapper.get<HTMLSelectElement>('select#sort-order');

        expect(wrapper.get('label[for="sort-order"]').text()).toBe('Sort by');
        expect(select.element.value).toBe('');
        expect(select.findAll('option').map((o) => o.text())).toContain(
            'Total, highest first',
        );

        await select.setValue('issued:asc');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { sort: 'issued', direction: 'asc' },
            expect.any(Object),
        );

        await select.setValue('');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            {},
            expect.any(Object),
        );
    });

    it('keeps the sort when a filter changes and when filters are cleared', async () => {
        const wrapper = mountWith({
            status: 'sent',
            sort: 'total',
            direction: 'desc',
        });
        const button = (label: string) =>
            wrapper.findAll('button').find((b) => b.text() === label)!;

        await button('Overdue').trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { status: 'sent', overdue: '1', sort: 'total', direction: 'desc' },
            expect.any(Object),
        );

        // Like the page size, the sort is how the list is read, not which
        // documents are in it.
        await button('Clear filters').trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { sort: 'total', direction: 'desc' },
            expect.any(Object),
        );
    });

    it('does not count a sort as a filter', async () => {
        const wrapper = mountWith({ sort: 'total', direction: 'desc' });

        expect(
            wrapper.findAll('button').some((b) => b.text() === 'Clear filters'),
        ).toBe(false);

        await wrapper.setProps({
            invoices: {
                data: [],
                current_page: 1,
                last_page: 1,
                per_page: 10,
                total: 0,
                links: [],
            },
        });

        expect(wrapper.text()).toContain('No documents yet');
        expect(wrapper.text()).not.toContain('No documents match');
    });

    it('follows Back to an unsorted list', async () => {
        const wrapper = mountWith({ sort: 'number', direction: 'desc' });

        expect(
            wrapper.get<HTMLSelectElement>('select#sort-order').element.value,
        ).toBe('number:desc');

        await wrapper.setProps({ filters: unsorted });

        expect(
            wrapper.get<HTMLSelectElement>('select#sort-order').element.value,
        ).toBe('');
        expect(wrapper.findAll('thead th[aria-sort]')).toHaveLength(0);
    });
});
