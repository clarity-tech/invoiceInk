import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { makeInvoice } from '../../helpers';

const permissions = vi.hoisted(() => ({ list: ['*'] as string[] }));

vi.mock('@inertiajs/vue3', () => ({
    Link: { template: '<a><slot /></a>' },
    router: { get: vi.fn() },
    usePage: () => ({
        props: {
            auth: {
                currentTeam: {
                    id: 1,
                    role: 'owner',
                    permissions: permissions.list,
                },
            },
            flash: {},
        },
    }),
}));

import InvoicesIndex from '@/Pages/Invoices/Index.vue';

const overdue = () =>
    makeInvoice({
        id: 1,
        invoice_number: 'INV-0001',
        status: 'sent',
        is_overdue: true,
        days_overdue: 12,
        can_remind: true,
    });

const onTime = () =>
    makeInvoice({
        id: 2,
        invoice_number: 'INV-0002',
        status: 'sent',
        is_overdue: false,
        can_remind: true,
    });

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

/** The action group of each row, as the slots it lays out. */
function slots(wrapper: ReturnType<typeof mountWith>) {
    return wrapper
        .findAll('tbody tr')
        .map((row) => row.findAll('td').at(-1)!.find('div').element.children)
        .map((children) => Array.from(children) as HTMLElement[]);
}

describe('Invoices/Index row actions (icons in fixed slots)', () => {
    beforeEach(() => {
        permissions.list = ['*'];
    });

    it('draws each action as an icon that keeps its document in its name', () => {
        const wrapper = mountWith([overdue()]);
        const cell = wrapper.find('tbody tr').findAll('td').at(-1)!;

        const actions = cell.findAll('a').map((a) => ({
            label: a.attributes('aria-label'),
            href: a.attributes('href'),
            icon: a.find('svg').exists(),
        }));

        expect(actions).toEqual([
            {
                label: 'Download PDF of invoice INV-0001',
                href: '/invoices/1/download',
                icon: true,
            },
            {
                label: 'Duplicate invoice INV-0001',
                href: '/invoices/1/duplicate',
                icon: true,
            },
            {
                label: 'Remind invoice INV-0001',
                href: '/invoices/1?remind=1',
                icon: true,
            },
        ]);
    });

    it('names each icon in a tooltip that screen readers skip', () => {
        const wrapper = mountWith([overdue()]);
        const tips = wrapper
            .find('tbody tr')
            .findAll('[aria-hidden="true"]')
            .filter((el) => el.element.tagName === 'SPAN')
            .map((el) => el.text())
            .filter(Boolean);

        expect(tips).toEqual(['Download PDF', 'Duplicate', 'Send a reminder']);
    });

    it('keeps the reminder slot on a row with nothing to chase, so the icons line up', () => {
        // An invoice that is not yet overdue can be reminded from its own
        // page, but the list only offers the shortcut once it is late.
        const [late, current] = slots(mountWith([overdue(), onTime()]));

        expect(late).toHaveLength(3);
        expect(current).toHaveLength(3);
        expect(late[2].querySelector('a[aria-label^="Remind"]')).not.toBeNull();
        expect(current[2].dataset.slot).toBe('remind-placeholder');
        // Reserved on a desktop only: a phone card lists its actions from the
        // left, where an empty first-or-last slot would just be a gap.
        expect(current[2].classList).toContain('hidden');
        expect(current[2].classList).toContain('md:block');
    });

    it('reserves no slot for someone who could never remind', () => {
        permissions.list = ['read', 'create'];

        const rows = slots(mountWith([overdue(), onTime()]));

        expect(rows.map((row) => row.length)).toEqual([2, 2]);
        expect(
            rows.flat().some((el) => el.dataset.slot === 'remind-placeholder'),
        ).toBe(false);
    });

    it('keeps the words beside the icons on a phone, where there is no hover', () => {
        const wrapper = mountWith([overdue()]);
        const words = wrapper
            .find('tbody tr')
            .findAll('a span.md\\:hidden')
            .map((el) => el.text());

        expect(words).toEqual(['PDF', 'Duplicate', 'Remind']);
    });
});
