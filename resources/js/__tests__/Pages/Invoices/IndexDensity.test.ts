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

function mountWith({
    total = 30,
    perPage = 25,
    filters = {},
}: {
    total?: number;
    perPage?: number;
    filters?: {
        type?: 'invoice' | 'estimate' | null;
        status?: string | null;
    };
} = {}) {
    const lastPage = Math.max(1, Math.ceil(total / perPage));

    return mount(InvoicesIndex, {
        props: {
            invoices: {
                data: [makeInvoice({ id: 1 })],
                current_page: 1,
                last_page: lastPage,
                per_page: perPage,
                total,
                links: [],
            },
            filters: {
                type: filters.type ?? null,
                status: filters.status ?? null,
                per_page: perPage,
            },
            pageSizes: { options: [10, 25, 50], default: 25 },
            statusOptionsByTab: {
                all: { paid: 'Paid' },
                invoice: { paid: 'Paid' },
                estimate: {},
            },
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

describe('Invoices/Index page size', () => {
    beforeEach(() => {
        mockRouterGet.mockClear();
    });

    it('offers 10, 25 and 50 rows a page, with the current size chosen', () => {
        const wrapper = mountWith({ perPage: 50 });
        const select = wrapper.get<HTMLSelectElement>('select#per-page');

        expect(wrapper.get('label[for="per-page"]').text()).toBe(
            'Rows per page',
        );
        expect(select.findAll('option').map((o) => o.text())).toEqual([
            '10',
            '25',
            '50',
        ]);
        expect(select.element.value).toBe('50');
    });

    it('asks for the new size and keeps the other filters, back on page one', async () => {
        const wrapper = mountWith({
            filters: { type: 'invoice', status: 'paid' },
        });

        await wrapper.get('select#per-page').setValue('50');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { type: 'invoice', status: 'paid', per_page: '50' },
            expect.any(Object),
        );
    });

    it('leaves the default size out of the URL', async () => {
        const wrapper = mountWith({ perPage: 10 });

        await wrapper.get('select#per-page').setValue('25');

        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            {},
            expect.any(Object),
        );
    });

    it('keeps a chosen size when the tab or status filter changes', async () => {
        const wrapper = mountWith({ perPage: 10 });

        await wrapper
            .findAll('button')
            .find((b) => b.text() === 'Invoices')!
            .trigger('click');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { type: 'invoice', per_page: '10' },
            expect.any(Object),
        );

        await wrapper.get('select#status-filter').setValue('paid');

        expect(mockRouterGet).toHaveBeenLastCalledWith(
            '/invoices',
            { type: 'invoice', status: 'paid', per_page: '10' },
            expect.any(Object),
        );
    });

    it('shows the picker on a single page once a smaller size would split it', () => {
        // 14 documents at 25 a page: no page links, but 10 a page would page.
        const wrapper = mountWith({ total: 14 });

        expect(wrapper.find('select#per-page').exists()).toBe(true);
        expect(wrapper.find('nav[aria-label="Pagination"] a').exists()).toBe(
            false,
        );
    });

    it('has no footer at all when every size shows the same page', () => {
        expect(mountWith({ total: 8 }).find('select#per-page').exists()).toBe(
            false,
        );
    });

    it('pads desktop rows less than the cells ask for, and leaves the phone card alone', () => {
        const tbody = mountWith().get('tbody');

        // One rule on the body beats every cell's own md:py-4, so no cell's
        // classes have to change.
        expect(tbody.classes()).toContain('md:[&>tr>td]:py-2.5');
        expect(tbody.get('tr').classes()).toContain('py-3');
    });
});
