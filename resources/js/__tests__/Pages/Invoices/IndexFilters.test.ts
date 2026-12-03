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
    customer: number | null;
    period: string | null;
    from: string | null;
    to: string | null;
    currency: string | null;
    overdue: boolean;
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
};

const filterOptions = {
    customers: [
        { id: 7, name: 'Lakeside Clinic', archived: false },
        { id: 9, name: 'Northwind Traders', archived: true },
    ],
    periods: [
        { value: 'this_month', label: 'This month' },
        { value: 'last_month', label: 'Last month' },
        { value: 'this_fy_quarter', label: 'This quarter (Q3, Oct–Dec)' },
        { value: 'this_fy', label: 'This financial year (2026-27)' },
        { value: 'custom', label: 'Custom dates' },
    ],
    currencies: ['AED', 'INR'],
};

function mountWith(
    filters: Partial<Filters> = {},
    {
        rows = [makeInvoice({ id: 1 })],
        currencies = filterOptions.currencies,
    }: { rows?: ReturnType<typeof makeInvoice>[]; currencies?: string[] } = {},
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
            filters: { ...noFilters, ...filters },
            filterOptions: { ...filterOptions, currencies },
            statusOptionsByTab: {
                all: { sent: 'Sent', paid: 'Paid' },
                invoice: { sent: 'Sent', paid: 'Paid' },
                estimate: { sent: 'Sent' },
            },
            aiDrafting: false,
        },
        attachTo: document.body,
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

function button(wrapper: ReturnType<typeof mountWith>, label: string) {
    return wrapper.findAll('button').find((b) => b.text() === label);
}

describe('Invoices/Index filter bar', () => {
    beforeEach(() => {
        mockRouterGet.mockClear();
    });

    it('labels every control for a screen reader', () => {
        const wrapper = mountWith();

        for (const [id, label] of [
            ['customer-filter', 'Filter by customer'],
            ['period-filter', 'Filter by issue date'],
            ['currency-filter', 'Filter by currency'],
        ]) {
            expect(wrapper.find(`#${id}`).exists()).toBe(true);
            expect(wrapper.get(`label[for="${id}"]`).text()).toBe(label);
        }
    });

    it('filters by a customer picked from the search box', async () => {
        const wrapper = mountWith({ type: 'invoice' });
        const customer = wrapper.get('#customer-filter');

        await customer.setValue('north');
        await customer.trigger('keydown', { key: 'Enter' });

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { type: 'invoice', customer: '9' },
            expect.objectContaining({ preserveState: true, replace: true }),
        );
    });

    it('shows the applied customer by name', () => {
        const wrapper = mountWith({ customer: 7 });

        expect(
            wrapper.get<HTMLInputElement>('#customer-filter').element.value,
        ).toBe('Lakeside Clinic');
    });

    it('filters by a named period', async () => {
        const wrapper = mountWith();

        await wrapper.get('#period-filter').setValue('this_fy_quarter');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { period: 'this_fy_quarter' },
            expect.any(Object),
        );
    });

    it('asks for dates only for a custom period', async () => {
        const wrapper = mountWith();

        expect(wrapper.find('#period-from').exists()).toBe(false);

        await wrapper.setProps({
            filters: { ...noFilters, period: 'custom' },
        });

        expect(wrapper.get('label[for="period-from"]').text()).toBe('From');
        expect(wrapper.get('label[for="period-to"]').text()).toBe('to');
    });

    it('sends a custom range once a full date is in', async () => {
        const wrapper = mountWith({ period: 'custom', to: '2026-11-30' });
        const from = wrapper.get<HTMLInputElement>('#period-from');

        // What Chrome reports while the year is still being typed.
        from.element.value = '0202-11-01';
        await from.trigger('change');

        expect(mockRouterGet).not.toHaveBeenCalled();

        from.element.value = '2026-11-01';
        await from.trigger('change');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { period: 'custom', from: '2026-11-01', to: '2026-11-30' },
            expect.any(Object),
        );
    });

    it('drops the dates when leaving the custom period', async () => {
        const wrapper = mountWith({
            period: 'custom',
            from: '2026-11-01',
            to: '2026-11-30',
        });

        await wrapper.get('#period-filter').setValue('last_month');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { period: 'last_month' },
            expect.any(Object),
        );
    });

    it('offers currencies only when there is more than one', () => {
        expect(
            mountWith({}, { currencies: ['INR'] })
                .find('#currency-filter')
                .exists(),
        ).toBe(false);

        const wrapper = mountWith();
        const labels = wrapper
            .get('#currency-filter')
            .findAll('option')
            .map((option) => option.text());

        expect(labels).toEqual(['All currencies', 'AED', 'INR']);
    });

    it('filters by currency', async () => {
        const wrapper = mountWith();

        await wrapper.get('#currency-filter').setValue('AED');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { currency: 'AED' },
            expect.any(Object),
        );
    });

    it('toggles overdue, saying whether it is on', async () => {
        const wrapper = mountWith({ status: 'sent' });
        const overdue = button(wrapper, 'Overdue')!;

        expect(overdue.attributes('aria-pressed')).toBe('false');

        await overdue.trigger('click');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { status: 'sent', overdue: '1' },
            expect.any(Object),
        );

        await wrapper.setProps({
            filters: { ...noFilters, status: 'sent', overdue: true },
        });

        expect(button(wrapper, 'Overdue')!.attributes('aria-pressed')).toBe(
            'true',
        );
    });

    it('keeps every filter when the tab changes', async () => {
        const wrapper = mountWith({
            customer: 7,
            period: 'this_month',
            currency: 'AED',
            overdue: true,
        });

        await button(wrapper, 'Estimates')!.trigger('click');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            {
                type: 'estimate',
                customer: '7',
                period: 'this_month',
                currency: 'AED',
                overdue: '1',
            },
            expect.any(Object),
        );
    });

    it('keeps a chosen page size when a filter changes, back on page one', async () => {
        const wrapper = mountWith({ per_page: 10 });

        await wrapper.get('#currency-filter').setValue('AED');

        // The query is rebuilt whole, so no page number comes along.
        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { currency: 'AED', per_page: '10' },
            expect.any(Object),
        );
    });

    it('keeps the filters when the page size changes', async () => {
        const wrapper = mountWith({ customer: 7, overdue: true });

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

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { customer: '7', overdue: '1', per_page: '50' },
            expect.any(Object),
        );
    });

    it('clears every filter but the tab and the page size', async () => {
        const wrapper = mountWith({
            type: 'invoice',
            status: 'sent',
            customer: 7,
            period: 'custom',
            from: '2026-11-01',
            currency: 'AED',
            overdue: true,
            per_page: 50,
        });

        await button(wrapper, 'Clear filters')!.trigger('click');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { type: 'invoice', per_page: '50' },
            expect.any(Object),
        );
        expect(
            (wrapper.get('#status-filter').element as HTMLSelectElement).value,
        ).toBe('');
    });

    it('offers Clear filters only when something is filtered', () => {
        expect(button(mountWith(), 'Clear filters')).toBeUndefined();
        expect(
            button(mountWith({ overdue: true }), 'Clear filters'),
        ).toBeTruthy();
    });

    it('follows Back to an unfiltered list', async () => {
        const wrapper = mountWith({ customer: 7, overdue: true });

        await wrapper.setProps({ filters: noFilters });

        expect(
            wrapper.get<HTMLInputElement>('#customer-filter').element.value,
        ).toBe('');
        expect(button(wrapper, 'Overdue')!.attributes('aria-pressed')).toBe(
            'false',
        );
    });

    it('says nothing matched, rather than "no documents yet"', async () => {
        const wrapper = mountWith({ overdue: true }, { rows: [] });

        expect(wrapper.text()).toContain('No documents match these filters');
        expect(wrapper.text()).not.toContain('No documents yet');
    });
});
