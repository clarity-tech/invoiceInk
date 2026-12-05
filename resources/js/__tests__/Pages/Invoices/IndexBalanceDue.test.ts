import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { makeInvoice } from '../../helpers';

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

function totalCell(invoice: ReturnType<typeof makeInvoice>) {
    const wrapper = mount(InvoicesIndex, {
        props: {
            invoices: {
                data: [invoice],
                current_page: 1,
                last_page: 1,
                per_page: 10,
                total: 1,
                links: [],
            },
            filters: { type: null, status: null },
            statusOptionsByTab: { all: {}, invoice: {}, estimate: {} },
            aiDrafting: false,
        },
        global: {
            stubs: {
                AppLayout: { template: '<div><slot /></div>' },
                // Currency first, so a test can tell which one each figure
                // was formatted in.
                MoneyDisplay: {
                    template: '<span>{{ currency }} {{ amount }}</span>',
                    props: ['amount', 'currency'],
                },
                StatusBadge: { template: '<span />' },
            },
        },
    });

    return wrapper.get('tbody tr').findAll('td')[2];
}

const taxed = {
    subtotal: 10000000,
    tax: 1800000,
    total: 11800000,
};

describe('Invoices/Index amount owed', () => {
    it('says the whole total is due on a sent invoice with nothing paid', () => {
        const cell = totalCell(
            makeInvoice({
                ...taxed,
                status: 'sent',
                amount_paid: 0,
                remaining_balance: 11800000,
            }),
        );

        expect(cell.text()).toBe('INR 11800000 Due INR 11800000');
    });

    it('says what is left on a part-paid invoice, in its own currency', () => {
        const cell = totalCell(
            makeInvoice({
                currency: 'AED',
                subtotal: 9000000,
                tax: 450000,
                total: 9450000,
                status: 'partially_paid',
                amount_paid: 3000000,
                remaining_balance: 6450000,
            }),
        );

        expect(cell.text()).toBe('AED 9450000 Due AED 6450000');
    });

    it('no longer shows the tax', () => {
        const cell = totalCell(
            makeInvoice({
                ...taxed,
                status: 'sent',
                remaining_balance: 11800000,
            }),
        );

        // The tax (1800000) is nowhere in the cell: just the total and what
        // is owed.
        expect(cell.text()).not.toContain('Tax');
        expect(cell.text()).toBe('INR 11800000 Due INR 11800000');
    });

    it.each([
        ['a draft, which is not owed yet', { status: 'draft' as const }],
        ['a paid invoice', { status: 'paid' as const, remaining_balance: 0 }],
        ['a void invoice', { status: 'void' as const }],
        [
            'an estimate, which is never owed',
            { type: 'estimate' as const, status: 'sent' as const },
        ],
        [
            'an accepted estimate',
            { type: 'estimate' as const, status: 'accepted' as const },
        ],
    ])('shows only the total for %s', (_, overrides) => {
        const cell = totalCell(
            makeInvoice({
                ...taxed,
                remaining_balance: 11800000,
                ...overrides,
            }),
        );

        expect(cell.text()).toBe('INR 11800000');
    });
});
