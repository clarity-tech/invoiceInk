import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { makeCustomer, makeInvoice } from '../../helpers';

vi.mock('@inertiajs/vue3', () => ({
    Link: { template: '<a><slot /></a>' },
    router: { get: vi.fn() },
    usePage: () => ({
        props: {
            auth: { currentTeam: { id: 1, role: 'owner', permissions: ['*'] } },
            flash: {},
        },
    }),
}));

import InvoicesIndex from '@/Pages/Invoices/Index.vue';

const LONG_NAME = 'Harbourview Logistics and Warehousing Company LLC';

function mountWith(invoices: ReturnType<typeof makeInvoice>[]) {
    return mount(InvoicesIndex, {
        props: {
            invoices: {
                data: invoices,
                current_page: 1,
                last_page: 1,
                per_page: 10,
                total: invoices.length,
                links: [],
            },
            filters: { type: null, status: null },
            statusOptionsByTab: { all: {}, invoice: {}, estimate: {} },
            aiDrafting: false,
        },
        global: {
            stubs: {
                AppLayout: { template: '<div><slot /></div>' },
                MoneyDisplay: { template: '<span />' },
                StatusBadge: { template: '<span />' },
            },
        },
    });
}

function rowOf(wrapper: ReturnType<typeof mountWith>, number: string) {
    return wrapper
        .findAll('tbody tr')
        .find((row) => row.text().includes(number))!;
}

describe('Invoices/Index row text', () => {
    it('marks estimates with a badge and leaves invoices to their number', () => {
        const wrapper = mountWith([
            makeInvoice({ id: 1, invoice_number: 'INV-0001' }),
            makeInvoice({
                id: 2,
                type: 'estimate',
                invoice_number: 'EST-0001',
            }),
        ]);

        const numberCell = (number: string) =>
            rowOf(wrapper, number).findAll('td')[0];

        expect(numberCell('INV-0001').text()).toBe('INV-0001');
        expect(numberCell('EST-0001').text()).toBe('EST-0001Estimate');
    });

    it('makes the customer the primary text, with the subject beneath it', () => {
        const wrapper = mountWith([
            makeInvoice({
                id: 1,
                customer: makeCustomer({ name: LONG_NAME }),
                subject: 'Warehouse racking and installation',
            }),
        ]);

        const name = wrapper.get(`[title="${LONG_NAME}"]`);
        const subject = wrapper.get('[data-slot="subject"]');

        expect(name.classes()).toContain('text-foreground');
        expect(subject.classes()).toContain('text-muted-foreground');
        expect(subject.classes()).toContain('text-xs');
    });

    it('lets a long name take two lines before it is cut, with all of it on title', () => {
        const wrapper = mountWith([
            makeInvoice({ id: 1, customer: makeCustomer({ name: LONG_NAME }) }),
        ]);

        const name = wrapper.get(`[title="${LONG_NAME}"]`);

        expect(name.text()).toBe(LONG_NAME);
        expect(name.classes()).toContain('line-clamp-2');
        expect(name.classes()).not.toContain('truncate');
        // No fixed width of its own: the column decides.
        expect(name.classes().some((c) => c.startsWith('max-w-'))).toBe(false);
    });

    it('gives the customer column the spare width on a desktop', () => {
        const cell = mountWith([makeInvoice({ id: 1 })])
            .get('tbody tr')
            .findAll('td')[1];

        expect(cell.classes()).toEqual(
            expect.arrayContaining(['md:w-full', 'md:max-w-0', 'md:min-w-48']),
        );
    });
});
