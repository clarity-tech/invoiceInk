import { enableAutoUnmount, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { makeInvoice } from '../../helpers';

const { permissions, mockRouterGet } = vi.hoisted(() => ({
    permissions: { list: ['*'] as string[] },
    mockRouterGet: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    Link: { template: '<a><slot /></a>' },
    router: { get: mockRouterGet },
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

enableAutoUnmount(afterEach);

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

const estimate = () =>
    makeInvoice({
        id: 3,
        type: 'estimate',
        invoice_number: 'EST-0001',
        status: 'sent',
        can_remind: false,
    });

function mountWith(invoices: ReturnType<typeof makeInvoice>[]) {
    return mount(InvoicesIndex, {
        attachTo: document.body,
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
                teleport: true,
            },
        },
    });
}

/** The action group of each row, as the slots it lays out. */
function slots(wrapper: ReturnType<typeof mountWith>) {
    return (
        wrapper
            .findAll('tbody tr')
            .map(
                (row) => row.findAll('td').at(-1)!.find('div').element.children,
            )
            // The teleport stub stands where a real <Teleport> leaves only a
            // comment, so it is not a slot.
            .map((children) =>
                (Array.from(children) as HTMLElement[]).filter(
                    (el) => el.tagName !== 'TELEPORT-STUB',
                ),
            )
    );
}

function rowOf(wrapper: ReturnType<typeof mountWith>, number: string) {
    return wrapper
        .findAll('tbody tr')
        .find((row) => row.text().includes(number))!;
}

describe('Invoices/Index row actions (PDF, a "⋯" menu, and Remind)', () => {
    beforeEach(() => {
        permissions.list = ['*'];
        mockRouterGet.mockClear();
        document.body.innerHTML = '';
    });

    it('keeps PDF a visible word on the signed-in download route', () => {
        const wrapper = mountWith([estimate()]);
        const pdf = rowOf(wrapper, 'EST-0001')
            .findAll('a')
            .find((a) => a.text() === 'PDF')!;

        expect(pdf.attributes('href')).toBe('/invoices/3/download');
        expect(pdf.attributes('aria-label')).toBe(
            'Download PDF of estimate EST-0001',
        );
    });

    it('moves Duplicate behind "⋯", and the menu stays closed until asked', async () => {
        const wrapper = mountWith([estimate()]);
        const row = rowOf(wrapper, 'EST-0001');
        const trigger = row.find(
            'button[aria-label="More actions for estimate EST-0001"]',
        );

        expect(trigger.attributes('aria-haspopup')).toBe('menu');
        expect(trigger.attributes('aria-expanded')).toBe('false');
        expect(wrapper.find('[role="menu"]').exists()).toBe(false);
        expect(row.text()).not.toContain('Duplicate');

        await trigger.trigger('click');

        const items = wrapper.findAll('[role="menuitem"]');

        // An estimate cannot be reminded about.
        expect(items.map((item) => item.text())).toEqual(['Duplicate']);

        // A real link to the duplicate form, as on the row before, so it can
        // be opened in a new tab; nothing is posted.
        expect(items[0].element.tagName).toBe('A');
        expect(items[0].attributes('href')).toBe('/invoices/3/duplicate');
    });

    it('offers a reminder in the menu before the invoice is late, but the button only once it is', async () => {
        const wrapper = mountWith([overdue(), onTime()]);

        expect(
            rowOf(wrapper, 'INV-0001')
                .find('a[aria-label="Remind invoice INV-0001"]')
                .exists(),
        ).toBe(true);
        expect(rowOf(wrapper, 'INV-0002').text()).not.toContain('Remind');

        await rowOf(wrapper, 'INV-0002')
            .find('button[aria-haspopup="menu"]')
            .trigger('click');

        const reminder = wrapper
            .findAll('[role="menuitem"]')
            .find((item) => item.text() === 'Send a reminder')!;

        expect(reminder.element.tagName).toBe('A');
        expect(reminder.attributes('href')).toBe('/invoices/2?remind=1');
    });

    it('keeps the Remind slot on a row with nothing to chase, so PDF and "⋯" line up', () => {
        const [late, current] = slots(mountWith([overdue(), onTime()]));

        expect(late).toHaveLength(3);
        expect(current).toHaveLength(3);
        expect(late[2].getAttribute('aria-label')).toBe(
            'Remind invoice INV-0001',
        );
        expect(current[2].dataset.slot).toBe('remind-placeholder');
        // The same width as the button it stands in for.
        expect(current[2].classList).toContain('w-20');
        expect(late[2].classList).toContain('w-20');
        // Reserved on a desktop only: on a phone nothing comes after it.
        expect(current[2].classList).toContain('hidden');
        expect(current[2].classList).toContain('md:block');
    });

    it('leaves out the menu and the slot for someone who can only read', () => {
        permissions.list = ['read'];

        const rows = slots(mountWith([overdue(), estimate()]));

        // Just the PDF on every row.
        expect(
            rows.map((row) => row.map((el) => el.textContent?.trim())),
        ).toEqual([['PDF'], ['PDF']]);
    });
});
