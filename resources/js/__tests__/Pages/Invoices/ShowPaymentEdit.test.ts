import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { makeInvoice, makePayment } from '../../helpers';

const { team } = vi.hoisted(() => ({
    team: {
        role: 'owner',
        permissions: ['*'] as string[],
        ai: false,
    },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { get: vi.fn(), post: vi.fn(), delete: vi.fn(), reload: vi.fn() },
    useHttp: () => ({ get: () => Promise.resolve() }),
    usePage: () => ({
        props: {
            auth: {
                user: { id: 1, name: 'Test', email: 'test@test.test' },
                currentTeam: team,
            },
            flash: {},
        },
    }),
}));

vi.mock('@/composables/useFormatMoney', () => ({
    formatMoney: (amount: number, currency: string) =>
        `${currency} ${(amount / 100).toFixed(2)}`,
    formatAmount: (amount: number) => (amount / 100).toFixed(2),
    currencySymbol: (currency: string) => currency,
    useFormatMoney: () => ({
        formatMoney: (amount: number, currency: string) =>
            `${currency} ${(amount / 100).toFixed(2)}`,
        formatAmount: (amount: number) => (amount / 100).toFixed(2),
        currencySymbol: (currency: string) => currency,
    }),
}));

import ShowPage from '@/Pages/Invoices/Show.vue';
import type { PaymentActivityEntry } from '@/types';

const activity: PaymentActivityEntry[] = [
    {
        id: 2,
        event: 'edited',
        actor_name: 'Priya Nair',
        description:
            'Priya Nair edited a payment: Amount ₹400.00 → ₹700.00, Reference TXN-1 → TXN-2',
        created_at: '2026-12-11T09:30:00.000000Z',
    },
    {
        id: 1,
        event: 'recorded',
        actor_name: 'Priya Nair',
        description: 'Priya Nair recorded a payment: Amount ₹400.00',
        created_at: '2026-12-10T09:30:00.000000Z',
    },
];

function mountShow(
    invoiceOverrides = {},
    propsOverride: Record<string, unknown> = {},
) {
    return mount(ShowPage, {
        props: {
            invoice: makeInvoice({
                id: 5,
                type: 'invoice',
                status: 'partially_paid',
                total: 10000000,
                amount_paid: 3000000,
                remaining_balance: 7000000,
                items: [],
                payments: [
                    makePayment({ id: 11, reference: 'PAY-A' }),
                    makePayment({ id: 12, reference: 'PAY-B' }),
                ],
                ...invoiceOverrides,
            }),
            attachments: [],
            shareLink: { url: 'https://invoiceink.test/x', expires_at: '' },
            shareLinkDays: 30,
            customerReminder: null,
            hasShippingAddress: false,
            paymentTermsLabel: null,
            placeOfSupplyLabel: null,
            placeOfSupplyApplies: false,
            tdsLabel: null,
            tcsLabel: null,
            tdsPresets: [],
            taxLabels: {},
            countryNames: {},
            emailSending: false,
            acceptsPayments: true,
            paymentActivity: activity,
            ...propsOverride,
        },
        global: {
            stubs: {
                AppLayout: {
                    template: '<div><slot name="header" /><slot /></div>',
                },
                DocumentOpenActions: true,
                RemindAction: true,
                AiDraftButton: true,
                ConfirmationModal: true,
                PaymentModal: {
                    template:
                        '<div v-if="show" data-testid="payment-modal">{{ payment ? `edit ${payment.id}` : "record" }}</div>',
                    props: ['show', 'invoice', 'payment'],
                },
            },
        },
    });
}

const buttons = (wrapper: ReturnType<typeof mountShow>, label: string) =>
    wrapper.findAll('button').filter((b) => b.text() === label);

describe('Invoices/Show payment edits', () => {
    beforeEach(() => {
        team.permissions = ['*'];
    });

    it('offers Edit on each payment and opens the dialog on that payment', async () => {
        const wrapper = mountShow();

        const edits = buttons(wrapper, 'Edit');
        expect(edits).toHaveLength(2);

        await edits[1].trigger('click');

        expect(wrapper.find('[data-testid="payment-modal"]').text()).toBe(
            'edit 12',
        );
    });

    it('records a new payment, not an edit, after one was edited', async () => {
        const wrapper = mountShow();
        await buttons(wrapper, 'Edit')[0].trigger('click');

        await wrapper
            .findAll('button')
            .find((b) => b.text().toLowerCase().includes('record payment'))!
            .trigger('click');

        expect(wrapper.find('[data-testid="payment-modal"]').text()).toBe(
            'record',
        );
    });

    it('still offers Edit when no new payment can be recorded', () => {
        const wrapper = mountShow(
            { status: 'void' },
            { acceptsPayments: false },
        );

        expect(buttons(wrapper, 'Edit')).toHaveLength(2);
        expect(
            wrapper
                .findAll('button')
                .some((b) => b.text().toLowerCase().includes('record payment')),
        ).toBe(false);
    });

    it('hides Edit from a member who cannot update, as it hides Delete', () => {
        team.permissions = ['read'];
        const wrapper = mountShow();

        expect(buttons(wrapper, 'Edit')).toHaveLength(0);
        expect(buttons(wrapper, 'Delete')).toHaveLength(0);
    });

    it('lists the payment activity', () => {
        const wrapper = mountShow();
        const card = wrapper.find('[data-testid="payment-activity"]');

        expect(card.exists()).toBe(true);
        expect(card.findAll('li')).toHaveLength(2);
        expect(card.text()).toContain('Priya Nair edited a payment');
    });

    it('says when each payment was recorded, and when it was last edited', () => {
        // Only the date is frozen: the page mounts with its own timers.
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(new Date('2026-12-12T12:00:00.000Z'));

        try {
            const wrapper = mountShow({
                payments: [
                    makePayment({
                        id: 11,
                        created_at: '2026-12-09T09:30:00.000000Z',
                        updated_at: '2026-12-09T09:30:00.000000Z',
                    }),
                    makePayment({
                        id: 12,
                        created_at: '2026-12-09T09:30:00.000000Z',
                        updated_at: '2026-12-11T09:30:00.000000Z',
                    }),
                ],
            });

            const lines = wrapper
                .findAll('[data-testid="payment-times"]')
                .map((times) => times.findAll('span').map((s) => s.text()));

            expect(lines).toEqual([
                ['Recorded 3 days ago'],
                ['Recorded 3 days ago', 'Edited yesterday'],
            ]);
        } finally {
            vi.useRealTimers();
        }
    });

    it('keeps the activity once the last payment has been deleted', () => {
        const wrapper = mountShow({ payments: [], amount_paid: 0 });

        // The Payments table is gone with its last row.
        expect(buttons(wrapper, 'Edit')).toHaveLength(0);
        expect(wrapper.find('[data-testid="payment-activity"]').exists()).toBe(
            true,
        );
    });

    it('shows no activity card before anything has happened', () => {
        const wrapper = mountShow({}, { paymentActivity: [] });

        expect(wrapper.find('[data-testid="payment-activity"]').exists()).toBe(
            false,
        );
    });
});
