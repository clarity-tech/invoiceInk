import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { makeInvoice } from '../../helpers';
import type { InvoiceListSummaryData } from '@/Components/Invoice/InvoiceListSummary.vue';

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
    customer: number | null;
    period: string | null;
    from: string | null;
    to: string | null;
    currency: string | null;
    overdue: boolean;
    outstanding: boolean;
    paid: string | null;
    search?: string | null;
    sort?: 'number' | 'total' | 'issued' | 'due' | null;
    direction?: 'asc' | 'desc' | null;
    per_page?: number;
};

const noFilters: Filters = {
    type: null,
    status: null,
    customer: null,
    period: null,
    from: null,
    to: null,
    currency: null,
    overdue: false,
    outstanding: false,
    paid: null,
};

const summary: InvoiceListSummaryData = {
    outstanding: [
        { currency: 'INR', amount: 47200000, count: 7 },
        { currency: 'AED', amount: 6300000, count: 3 },
    ],
    overdue: [{ currency: 'INR', amount: 12000000, count: 2 }],
    paid_this_month: [],
};

function mountWith(
    filters: Partial<Filters> = {},
    summaryProp: InvoiceListSummaryData | null = summary,
) {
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
            filters: { ...noFilters, ...filters },
            filterOptions: {
                customers: [
                    { id: 7, name: 'Lakeside Clinic', archived: false },
                ],
                periods: [{ value: 'this_month', label: 'This month' }],
                currencies: ['AED', 'INR'],
            },
            summary: summaryProp,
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

function figure(wrapper: ReturnType<typeof mountWith>, key: string) {
    return wrapper.get(`[data-figure="${key}"]`);
}

describe('Invoices/Index summary strip', () => {
    beforeEach(() => {
        mockRouterGet.mockClear();
    });

    it('is hidden for an organization with no invoices', () => {
        const wrapper = mountWith({}, null);

        expect(wrapper.find('#invoice-summary-heading').exists()).toBe(false);
    });

    it('shows each currency on its own line, never one sum', () => {
        const outstanding = figure(mountWith(), 'outstanding');

        expect(outstanding.text()).toContain('Outstanding');
        expect(outstanding.text()).toContain('₹4,72,000.00');
        expect(outstanding.text()).toContain('63,000.00');
        expect(outstanding.text()).toContain('AED');
        // Counts are not money, so they can be added up.
        expect(outstanding.text()).toContain('10 invoices');
    });

    it('says so, without a link, when a figure has nothing in it', () => {
        const paid = figure(mountWith(), 'paid');

        expect(paid.element.tagName).toBe('DIV');
        expect(paid.text()).toContain('Nothing yet this month');
    });

    it('opens the Invoices tab on what each figure adds up, clearing other filters', async () => {
        const wrapper = mountWith({
            type: 'estimate',
            status: 'sent',
            customer: 7,
            period: 'this_month',
            currency: 'AED',
        });

        await figure(wrapper, 'outstanding').trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { type: 'invoice', outstanding: '1' },
            expect.any(Object),
        );

        await figure(wrapper, 'overdue').trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { type: 'invoice', overdue: '1' },
            expect.any(Object),
        );
    });

    it('keeps a chosen page size when opening a figure', async () => {
        const wrapper = mountWith({ customer: 7, per_page: 50 });

        await figure(wrapper, 'overdue').trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { type: 'invoice', overdue: '1', per_page: '50' },
            expect.any(Object),
        );
    });

    it('keeps the sort when opening a figure, and still marks it', async () => {
        // Like the page size, a sort changes how the rows read, not which.
        const sorted = { sort: 'total', direction: 'desc' } as const;
        const wrapper = mountWith({ customer: 7, ...sorted });

        await figure(wrapper, 'overdue').trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { type: 'invoice', overdue: '1', sort: 'total', direction: 'desc' },
            expect.any(Object),
        );

        expect(
            figure(
                mountWith({ type: 'invoice', overdue: true, ...sorted }),
                'overdue',
            ).attributes('aria-current'),
        ).toBe('true');
    });

    it('clears a search when opening a figure, and does not mark one under a search', async () => {
        const wrapper = mountWith({ customer: 7, search: 'northwind' });

        await figure(wrapper, 'overdue').trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { type: 'invoice', overdue: '1' },
            expect.any(Object),
        );
        expect(
            (wrapper.find('#invoice-search').element as HTMLInputElement).value,
        ).toBe('');

        expect(
            figure(
                mountWith({
                    type: 'invoice',
                    overdue: true,
                    search: 'northwind',
                }),
                'overdue',
            ).attributes('aria-current'),
        ).toBeUndefined();
    });

    it('keeps the toggles when the page size changes', async () => {
        const wrapper = mountWith({
            type: 'invoice',
            outstanding: true,
            paid: 'this_month',
        });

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

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            {
                type: 'invoice',
                outstanding: '1',
                paid: 'this_month',
                per_page: '10',
            },
            expect.any(Object),
        );
    });

    it('opens the invoices paid this month', async () => {
        const wrapper = mountWith(
            {},
            {
                ...summary,
                paid_this_month: [
                    { currency: 'INR', amount: 5000000, count: 2 },
                ],
            },
        );

        await figure(wrapper, 'paid').trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { type: 'invoice', paid: 'this_month' },
            expect.any(Object),
        );
    });

    it('marks the figure the list is showing, and only then', () => {
        expect(
            figure(
                mountWith({ type: 'invoice', overdue: true }),
                'overdue',
            ).attributes('aria-current'),
        ).toBe('true');

        expect(
            figure(
                mountWith({ type: 'invoice', overdue: true, customer: 7 }),
                'overdue',
            ).attributes('aria-current'),
        ).toBeUndefined();
    });

    it('puts Outstanding and Paid this month in the filter bar as toggles', async () => {
        const wrapper = mountWith({ outstanding: true });

        expect(
            wrapper.get('#outstanding-filter').attributes('aria-pressed'),
        ).toBe('true');
        expect(wrapper.get('#paid-filter').attributes('aria-pressed')).toBe(
            'false',
        );

        await wrapper.get('#paid-filter').trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { outstanding: '1', paid: 'this_month' },
            expect.any(Object),
        );
    });

    it('clears them with the other filters', async () => {
        const wrapper = mountWith({
            type: 'invoice',
            outstanding: true,
            paid: 'this_month',
        });

        await wrapper
            .findAll('button')
            .find((b) => b.text() === 'Clear filters')!
            .trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { type: 'invoice' },
            expect.any(Object),
        );
    });
});
