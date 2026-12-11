import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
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
    search: string | null;
    overdue?: boolean;
    sort?: 'number' | 'total' | 'issued' | 'due' | null;
    direction?: 'asc' | 'desc' | null;
    per_page: number;
};

function mountWith(
    filters: Partial<Filters> = {},
    rows = [makeInvoice({ id: 1 })],
) {
    return mount(InvoicesIndex, {
        props: {
            invoices: {
                data: rows,
                current_page: 1,
                last_page: 1,
                per_page: 10,
                total: rows.length,
                links: [],
            },
            filters: {
                type: null,
                status: null,
                search: null,
                per_page: 25,
                ...filters,
            },
            pageSizes: { options: [10, 25, 50], default: 25 },
            statusOptionsByTab: {
                all: { sent: 'Sent', paid: 'Paid', accepted: 'Accepted' },
                invoice: { sent: 'Sent', paid: 'Paid' },
                estimate: { sent: 'Sent', accepted: 'Accepted' },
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

function searchBox(wrapper: ReturnType<typeof mountWith>) {
    return wrapper.get<HTMLInputElement>('input#invoice-search');
}

describe('Invoices/Index search', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        mockRouterGet.mockClear();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('has a labelled search box holding the current term', () => {
        const wrapper = mountWith({ search: 'Northwind' });

        expect(wrapper.get('label[for="invoice-search"]').text()).toBe(
            'Search invoices and estimates',
        );
        expect(searchBox(wrapper).element.value).toBe('Northwind');
    });

    it('asks the server once typing pauses, not on every key', async () => {
        const wrapper = mountWith();

        await searchBox(wrapper).setValue('North');
        await searchBox(wrapper).setValue('Northwind');
        vi.advanceTimersByTime(299);

        expect(mockRouterGet).not.toHaveBeenCalled();

        vi.advanceTimersByTime(1);

        expect(mockRouterGet).toHaveBeenCalledTimes(1);
        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { search: 'Northwind' },
            expect.objectContaining({ preserveState: true, replace: true }),
        );
    });

    it('keeps the tab and status, and sends the term trimmed', async () => {
        const wrapper = mountWith({ type: 'invoice', status: 'paid' });

        await searchBox(wrapper).setValue('  1,18,000 ');
        vi.advanceTimersByTime(300);

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { type: 'invoice', status: 'paid', search: '1,18,000' },
            expect.any(Object),
        );
    });

    it('keeps a chosen page size, and starts again from page one', async () => {
        const wrapper = mountWith({ per_page: 50 });

        await searchBox(wrapper).setValue('refit');
        vi.advanceTimersByTime(300);

        // The whole query is rebuilt, so no page number comes along.
        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { search: 'refit', per_page: '50' },
            expect.any(Object),
        );
    });

    it('keeps the sort while searching', async () => {
        const wrapper = mountWith({ sort: 'total', direction: 'desc' });

        await searchBox(wrapper).setValue('refit');
        vi.advanceTimersByTime(300);

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { search: 'refit', sort: 'total', direction: 'desc' },
            expect.any(Object),
        );
    });

    it('keeps the search when the page size changes', async () => {
        const wrapper = mountWith({ search: 'refit' }, [
            makeInvoice({ id: 1 }),
        ]);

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
        await wrapper.get('select#per-page').setValue('10');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { search: 'refit', per_page: '10' },
            expect.any(Object),
        );
    });

    it('sends a pending term with a tab change, in one request', async () => {
        const wrapper = mountWith();

        await searchBox(wrapper).setValue('refit');
        await wrapper
            .findAll('button')
            .find((b) => b.text() === 'Estimates')!
            .trigger('click');
        vi.advanceTimersByTime(300);

        expect(mockRouterGet).toHaveBeenCalledTimes(1);
        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { type: 'estimate', search: 'refit' },
            expect.any(Object),
        );
    });

    it('keeps the term when the status changes', async () => {
        const wrapper = mountWith({ search: 'refit' });

        await wrapper.get('select#status-filter').setValue('sent');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { status: 'sent', search: 'refit' },
            expect.any(Object),
        );
    });

    it('keeps the term when a filter in the bar changes', async () => {
        const wrapper = mountWith({ search: 'refit' });

        await wrapper
            .findAll('button')
            .find((b) => b.text() === 'Overdue')!
            .trigger('click');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { overdue: '1', search: 'refit' },
            expect.any(Object),
        );
    });

    it('drops the term with the other filters on Clear filters', async () => {
        const wrapper = mountWith({ search: 'refit', overdue: true });

        await wrapper
            .findAll('button')
            .find((b) => b.text() === 'Clear filters')!
            .trigger('click');
        vi.advanceTimersByTime(300);

        expect(mockRouterGet).toHaveBeenCalledTimes(1);
        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            {},
            expect.any(Object),
        );
        expect(searchBox(wrapper).element.value).toBe('');
    });

    it('drops the search from the query once the box is emptied', async () => {
        const wrapper = mountWith({ search: 'refit' });

        await searchBox(wrapper).setValue('');
        vi.advanceTimersByTime(300);

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            {},
            expect.any(Object),
        );
    });

    it('sends nothing when the box is typed back to the current term', async () => {
        const wrapper = mountWith({ search: 'refit' });

        await searchBox(wrapper).setValue('refi');
        await searchBox(wrapper).setValue('refit');
        vi.advanceTimersByTime(300);

        expect(mockRouterGet).not.toHaveBeenCalled();
    });

    it('follows the server when Back lands on another term', async () => {
        const wrapper = mountWith({ search: 'refit' });

        await wrapper.setProps({
            filters: { type: null, status: null, search: null },
        });

        expect(searchBox(wrapper).element.value).toBe('');
    });

    it('does not undo typing when the results for an earlier term arrive', async () => {
        const wrapper = mountWith();

        await searchBox(wrapper).setValue('Lakeside');
        vi.advanceTimersByTime(300);
        await searchBox(wrapper).setValue('Lakeside C');
        await wrapper.setProps({
            filters: { type: null, status: null, search: 'Lakeside' },
        });

        expect(searchBox(wrapper).element.value).toBe('Lakeside C');

        vi.advanceTimersByTime(300);

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { search: 'Lakeside C' },
            expect.any(Object),
        );
    });

    it('sends one request when Clear search is used', async () => {
        const wrapper = mountWith({ search: 'Zephyr' }, []);

        await wrapper
            .findAll('button')
            .find((b) => b.text() === 'Clear search')!
            .trigger('click');
        vi.advanceTimersByTime(300);

        expect(mockRouterGet).toHaveBeenCalledTimes(1);
    });

    it('says nothing matched, rather than "no documents yet", and offers to clear', async () => {
        const wrapper = mountWith({ search: 'Zephyr' }, []);

        expect(wrapper.text()).toContain('No documents match');
        expect(wrapper.text()).toContain('Nothing matches “Zephyr”');
        expect(wrapper.text()).not.toContain('No documents yet');

        await wrapper
            .findAll('button')
            .find((b) => b.text() === 'Clear search')!
            .trigger('click');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            {},
            expect.any(Object),
        );
        expect(searchBox(wrapper).element.value).toBe('');
    });

    it('with a filter as well, offers to clear the search alone', async () => {
        const wrapper = mountWith({ search: 'Zephyr', overdue: true }, []);

        expect(wrapper.text()).toContain('No documents match these filters');
        expect(wrapper.text()).toContain('Nothing matches “Zephyr”');

        await wrapper
            .findAll('button')
            .find((b) => b.text() === 'Clear search')!
            .trigger('click');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { overdue: '1' },
            expect.any(Object),
        );
    });

    it('still says "no documents yet" when nothing narrows the list', () => {
        const wrapper = mountWith({}, []);

        expect(wrapper.text()).toContain('No documents yet');
        expect(wrapper.text()).not.toContain('No documents match');
    });
});
