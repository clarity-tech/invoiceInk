import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import {
    makeCustomer,
    makeInvoice,
    makeOrganization,
    makePayment,
} from '../../helpers';

vi.mock('@inertiajs/vue3', () => ({
    useHttp: () => ({ get: () => Promise.resolve() }),
    useForm: (initial: Record<string, unknown>) => ({
        ...initial,
        errors: {},
        processing: false,
        clearErrors: vi.fn(),
        post: vi.fn(),
    }),
    Head: { template: '<div />' },
    Link: { template: '<a><slot /></a>' },
    router: { get: vi.fn(), post: vi.fn(), delete: vi.fn(), reload: vi.fn() },
    usePage: () => ({
        props: {
            auth: {
                user: { id: 1, name: 'Test', email: 'test@test.test' },
                currentTeam: { id: 1, currency: 'INR' },
            },
            flash: { success: null, error: null, message: null },
        },
    }),
}));

import Show from '@/Pages/Invoices/Show.vue';

/*
 * The payments card of the detail page for a USD invoice raised at 82.50 by a
 * seller whose own currency is INR, paid in two parts. Each part names what
 * the bank credited; the summary under them adds it up.
 */
function mountShow(invoiceOverrides = {}) {
    return mount(Show, {
        props: {
            invoice: makeInvoice({
                customer: makeCustomer(),
                currency: 'USD',
                exchange_rate: '82.500000' as unknown as number,
                total: 800000,
                amount_paid: 800000,
                status: 'paid',
                organization: makeOrganization({ currency: 'INR' }),
                payments: [
                    makePayment({
                        id: 2,
                        currency: 'USD',
                        amount: 500000,
                        received_amount: 41500000,
                    }),
                    makePayment({
                        id: 1,
                        currency: 'USD',
                        amount: 300000,
                        received_amount: 24930000,
                    }),
                ],
                ...invoiceOverrides,
            }),
            attachments: [],
            shareLink: {
                url: 'https://invoiceink.test/invoices/view/abc?signature=x',
                expires_at: '2026-11-13T10:00:00+05:30',
            },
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
            paymentActivity: [],
        },
        global: {
            stubs: {
                AppLayout: {
                    template: '<div><slot name="header" /><slot /></div>',
                },
                PaymentModal: true,
                ConfirmationModal: true,
            },
        },
    });
}

describe('Invoices/Show payments', () => {
    it('shows what each payment credited and the exchange gain so far', () => {
        const wrapper = mountShow();

        const notes = wrapper.findAll('[data-testid="payment-received-note"]');
        expect(notes.map((note) => note.text())).toEqual([
            expect.stringContaining('₹4,15,000.00 @ 83.00'),
            expect.stringContaining('₹2,49,300.00 @ 83.10'),
        ]);

        const summary = wrapper.get(
            '[data-testid="payments-received-summary"]',
        );
        expect(summary.text()).toContain('Received in INR');
        expect(summary.text()).toContain('₹6,64,300.00');
        expect(summary.text()).toContain('+₹4,300.00');
    });

    it("leaves the payments as they were on an invoice in the organization's own currency", () => {
        const wrapper = mountShow({
            currency: 'INR',
            exchange_rate: '1.000000' as unknown as number,
            organization: makeOrganization({ currency: 'INR' }),
        });

        expect(
            wrapper.find('[data-testid="payment-received-note"]').exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-testid="payments-received-summary"]').exists(),
        ).toBe(false);
    });
});
