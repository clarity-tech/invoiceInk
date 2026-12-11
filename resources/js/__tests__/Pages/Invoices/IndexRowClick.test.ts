import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { makeInvoice } from '../../helpers';

vi.mock('@inertiajs/vue3', () => ({
    // A real anchor with its href, as Inertia's Link renders.
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
    router: { get: vi.fn() },
    usePage: () => ({
        props: {
            auth: { currentTeam: { id: 1, role: 'owner', permissions: ['*'] } },
            flash: {},
        },
    }),
}));

import InvoicesIndex from '@/Pages/Invoices/Index.vue';

function firstRow() {
    return mount(InvoicesIndex, {
        props: {
            invoices: {
                data: [
                    makeInvoice({
                        id: 7,
                        invoice_number: 'INV-0007',
                        status: 'sent',
                        is_overdue: true,
                        days_overdue: 3,
                        can_remind: true,
                    }),
                ],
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
                MoneyDisplay: { template: '<span />' },
                StatusBadge: { template: '<span />' },
            },
        },
    }).get('tbody tr');
}

describe('Invoices/Index whole-row link', () => {
    it("stretches the number's real link over the whole row", () => {
        const row = firstRow();
        const link = row.get('a[aria-label="Open invoice INV-0007"]');

        // The row is the box the link's ::after fills.
        expect(row.classes()).toContain('relative');
        expect(link.attributes('href')).toBe('/invoices/7');
        expect(link.classes()).toEqual(
            expect.arrayContaining(['after:absolute', 'after:inset-0']),
        );
    });

    it('outlines the whole row when the link has keyboard focus', () => {
        const row = firstRow();
        const link = row.get('a[aria-label="Open invoice INV-0007"]');

        expect(link.classes()).toEqual(
            expect.arrayContaining([
                'focus-visible:outline-none',
                'focus-visible:after:ring-2',
            ]),
        );
        expect(row.classes()).toContain('has-[:focus-visible]:bg-muted/40');
    });

    it("lifts the row's own controls above the link, and lets the gaps through", () => {
        const actions = firstRow().findAll('td').at(-1)!;

        expect(actions.classes()).toEqual(
            expect.arrayContaining([
                'relative',
                'z-10',
                'pointer-events-none',
                '[&_a]:pointer-events-auto',
                '[&_button]:pointer-events-auto',
            ]),
        );
        // Its controls are still real links of their own.
        expect(actions.find('a[href="/invoices/7/download"]').exists()).toBe(
            true,
        );
    });
});
