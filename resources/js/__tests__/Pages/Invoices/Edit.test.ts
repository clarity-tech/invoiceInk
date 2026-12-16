import { flushPromises, mount } from '@vue/test-utils';
import { describe, it, expect, vi, beforeEach } from 'vitest';
import {
    makeInvoice,
    makeCustomer,
    makeLocation,
    makeTaxOption,
    makeNumberingSeries,
    makePayment,
    makeOrganization,
} from '../../helpers';

const { mockRouterDelete } = vi.hoisted(() => ({
    mockRouterDelete: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    useHttp: () => ({ get: () => Promise.resolve() }),
    useForm: (initial: Record<string, unknown>) => {
        const data = { ...initial };
        return new Proxy(data, {
            get(target, prop) {
                if (prop === 'post') return vi.fn();
                if (prop === 'put') return vi.fn();
                if (prop === 'delete') return vi.fn();
                if (prop === 'errors') return {};
                if (prop === 'processing') return false;
                if (prop === 'reset') return vi.fn();
                if (prop === 'clearErrors') return vi.fn();
                if (prop === 'transform') return vi.fn().mockReturnThis();
                return target[prop as string];
            },
            set(target, prop, value) {
                target[prop as string] = value;
                return true;
            },
        });
    },
    Head: { template: '<div />' },
    Link: { template: '<a><slot /></a>' },
    router: {
        get: vi.fn(),
        post: vi.fn(),
        delete: mockRouterDelete,
        reload: vi.fn(),
    },
    usePage: () => ({
        props: {
            auth: {
                user: {
                    id: 1,
                    name: 'Test',
                    email: 'test@test.test',
                    profile_photo_url: '',
                    two_factor_enabled: false,
                },
                currentTeam: {
                    id: 1,
                    name: 'Team',
                    company_name: 'Co',
                    currency: 'INR',
                },
            },
            flash: { success: null, error: null, message: null },
        },
    }),
}));

import Edit from '@/Pages/Invoices/Edit.vue';

// Minted and signed by the server; the page only passes it on.
const SHARE_URL =
    'https://invoiceink.test/invoices/view/abc123?expires=1767225600&signature=abc';

function mountComponent(propsOverride = {}) {
    return mount(Edit, {
        props: {
            invoice: makeInvoice(),
            customers: [makeCustomer()],
            organizationLocations: [makeLocation()],
            taxOptions: [makeTaxOption()],
            numberingSeries: [makeNumberingSeries()],
            statusOptions: { draft: 'Draft', sent: 'Sent', paid: 'Paid' },
            statusCorrection: null,
            taxLabels: { IN: 'GSTIN', US: 'EIN' },
            attachments: [],
            shareLink: {
                url: SHARE_URL,
                expires_at: '2026-11-13T10:00:00+05:30',
            },
            indianStates: {},
            tdsPresets: [],
            reminder: null,
            emailSending: false,
            acceptsPayments: true,
            ...propsOverride,
        },
        global: {
            stubs: {
                // The header slot carries the document's identity and the
                // View public / Download PDF actions, so the stub has to
                // render it -- a bare default slot would hide all of it.
                AppLayout: {
                    template: '<div><slot name="header" /><slot /></div>',
                },
                InvoiceForm: {
                    template:
                        '<div data-testid="invoice-form">{{ mode }} {{ type }}</div>',
                    props: [
                        'mode',
                        'type',
                        'invoice',
                        'customers',
                        'organizationLocations',
                        'taxOptions',
                        'numberingSeries',
                        'statusOptions',
                    ],
                },
                PaymentModal: {
                    template:
                        '<div data-testid="payment-modal" v-if="show">Payment Modal</div>',
                    props: ['show', 'invoice'],
                    emits: ['close'],
                },
                ConfirmationModal: {
                    template:
                        '<div v-if="show" data-testid="confirm-modal"><button data-testid="confirm-btn" @click="$emit(\'confirm\')">Confirm</button><button data-testid="cancel-btn" @click="$emit(\'cancel\')">Cancel</button></div>',
                    props: [
                        'show',
                        'title',
                        'message',
                        'confirmLabel',
                        'destructive',
                    ],
                    emits: ['confirm', 'cancel'],
                },
            },
        },
    });
}

describe('Invoices/Edit', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('renders InvoiceForm in edit mode', () => {
        const wrapper = mountComponent();
        expect(wrapper.find('[data-testid="invoice-form"]').text()).toContain(
            'edit',
        );
        expect(wrapper.find('[data-testid="invoice-form"]').text()).toContain(
            'invoice',
        );
    });

    it('shows payment section for invoices', () => {
        const wrapper = mountComponent({
            invoice: makeInvoice({ type: 'invoice' }),
        });
        expect(wrapper.text()).toContain('Payments');
    });

    it('hides payment section for estimates', () => {
        const wrapper = mountComponent({
            invoice: makeInvoice({ type: 'estimate' }),
        });
        expect(wrapper.text()).not.toContain('Payments');
    });

    it('shows Record Payment button when balance is due', () => {
        const wrapper = mountComponent({
            invoice: makeInvoice({ total: 10000, amount_paid: 0 }),
        });
        expect(wrapper.text()).toContain('Record Payment');
    });

    it('hides Record Payment button when fully paid', () => {
        const wrapper = mountComponent({
            invoice: makeInvoice({ total: 10000, amount_paid: 10000 }),
        });
        expect(wrapper.text()).not.toContain('Record Payment');
    });

    // A void invoice keeps its payment history but takes no new payments;
    // the server says which through acceptsPayments.
    it('hides Record Payment when the invoice takes no payments', () => {
        const wrapper = mountComponent({
            invoice: makeInvoice({
                status: 'void',
                total: 10000,
                amount_paid: 0,
            }),
            acceptsPayments: false,
        });
        expect(wrapper.text()).toContain('Payments');
        expect(wrapper.text()).not.toContain('Record Payment');
    });

    it('opens payment modal when Record Payment is clicked', async () => {
        const wrapper = mountComponent({
            invoice: makeInvoice({ total: 10000, amount_paid: 0 }),
        });
        expect(wrapper.find('[data-testid="payment-modal"]').exists()).toBe(
            false,
        );

        const btn = wrapper
            .findAll('button')
            .find((b) => b.text() === 'Record Payment');
        await btn!.trigger('click');

        expect(wrapper.find('[data-testid="payment-modal"]').exists()).toBe(
            true,
        );
    });

    it('displays payment history table when payments exist', () => {
        const payment = makePayment({
            payment_method: 'bank_transfer',
            reference: 'TXN-123',
        });
        const wrapper = mountComponent({
            invoice: makeInvoice({ payments: [payment] }),
        });
        expect(wrapper.text()).toContain('TXN-123');
        expect(wrapper.text()).toContain('Bank Transfer');
    });

    it('shows no payments message when empty', () => {
        const wrapper = mountComponent({
            invoice: makeInvoice({ payments: [] }),
        });
        expect(wrapper.text()).toContain('No payments recorded yet');
    });

    it('opens the delete confirmation modal when Delete is clicked', async () => {
        const payment = makePayment({ id: 42 });
        const wrapper = mountComponent({
            invoice: makeInvoice({ id: 10, payments: [payment] }),
        });

        expect(wrapper.find('[data-testid="confirm-modal"]').exists()).toBe(
            false,
        );

        const deleteBtn = wrapper
            .findAll('button')
            .find((b) => b.text() === 'Delete');
        await deleteBtn!.trigger('click');

        expect(wrapper.find('[data-testid="confirm-modal"]').exists()).toBe(
            true,
        );
        expect(mockRouterDelete).not.toHaveBeenCalled();
    });

    it('calls router.delete when the deletion is confirmed', async () => {
        const payment = makePayment({ id: 42 });
        const invoice = makeInvoice({ id: 10, payments: [payment] });
        const wrapper = mountComponent({ invoice });

        const deleteBtn = wrapper
            .findAll('button')
            .find((b) => b.text() === 'Delete');
        await deleteBtn!.trigger('click');

        await wrapper.find('[data-testid="confirm-btn"]').trigger('click');

        expect(mockRouterDelete).toHaveBeenCalledWith(
            '/invoices/10/payments/42',
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('does not delete payment when the confirmation is cancelled', async () => {
        const payment = makePayment({ id: 42 });
        const wrapper = mountComponent({
            invoice: makeInvoice({ id: 10, payments: [payment] }),
        });

        const deleteBtn = wrapper
            .findAll('button')
            .find((b) => b.text() === 'Delete');
        await deleteBtn!.trigger('click');

        await wrapper.find('[data-testid="cancel-btn"]').trigger('click');

        expect(mockRouterDelete).not.toHaveBeenCalled();
        expect(wrapper.find('[data-testid="confirm-modal"]').exists()).toBe(
            false,
        );
    });

    it('shows payment summary with total, paid, and balance', () => {
        const wrapper = mountComponent({
            invoice: makeInvoice({
                total: 11800000,
                amount_paid: 5000000,
                currency: 'INR',
            }),
        });
        expect(wrapper.text()).toContain('Total');
        expect(wrapper.text()).toContain('Paid');
        expect(wrapper.text()).toContain('Balance Due');
    });

    describe('document actions in the header', () => {
        it('links to the signed share link and the signed-in PDF download', () => {
            const wrapper = mountComponent({
                invoice: makeInvoice({
                    id: 7,
                    ulid: 'abc123',
                    type: 'invoice',
                }),
            });

            expect(wrapper.text()).toContain('View public');
            expect(wrapper.text()).toContain('Download PDF');

            const hrefs = wrapper.findAll('a').map((a) => a.attributes('href'));
            expect(hrefs).toContain(SHARE_URL);
            expect(hrefs).toContain('/invoices/7/download');
        });

        // The public PDF route now needs a signed link, so the page must not
        // build one from the ULID; an estimate downloads like an invoice.
        it('downloads an estimate through the same signed-in route', () => {
            const wrapper = mountComponent({
                invoice: makeInvoice({
                    id: 7,
                    ulid: 'abc123',
                    type: 'estimate',
                }),
            });

            const hrefs = wrapper.findAll('a').map((a) => a.attributes('href'));
            expect(hrefs).toContain('/invoices/7/download');
            expect(hrefs.some((href) => href?.includes('abc123/pdf'))).toBe(
                false,
            );
        });

        describe('copying the share link', () => {
            function stubClipboard(writeText: (text: string) => Promise<void>) {
                Object.defineProperty(navigator, 'clipboard', {
                    value: { writeText },
                    configurable: true,
                });
            }

            async function clickCopy(
                wrapper: ReturnType<typeof mountComponent>,
            ) {
                const button = wrapper
                    .findAll('button')
                    .find((b) => b.text() === 'Copy link');
                await button!.trigger('click');
                await flushPromises();
            }

            it('copies the link and says how long it works', async () => {
                const writeText = vi.fn().mockResolvedValue(undefined);
                stubClipboard(writeText);
                const wrapper = mountComponent();

                await clickCopy(wrapper);

                expect(writeText).toHaveBeenCalledWith(SHARE_URL);
                expect(wrapper.find('[role="status"]').text()).toBe(
                    'Link copied. It works until 13 Nov 2026.',
                );
            });

            it('says where to find the link when the browser will not copy', async () => {
                stubClipboard(vi.fn().mockRejectedValue(new Error('denied')));
                const wrapper = mountComponent();

                await clickCopy(wrapper);

                expect(wrapper.find('[role="status"]').text()).toBe(
                    'Could not copy. Open View public and copy its address instead.',
                );
            });
        });

        // An estimate has no payments, so the card that would hold them -- and
        // the Record Payment button inside it -- must not render at all.
        it('hides the payments card for an estimate', () => {
            const wrapper = mountComponent({
                invoice: makeInvoice({ type: 'estimate' }),
            });

            expect(wrapper.text()).not.toContain('Record Payment');
        });
    });
    // A USD invoice raised at 82.50 by a seller whose own currency is INR.
    describe('payments on an invoice in another currency', () => {
        function usdInvoice(payments: ReturnType<typeof makePayment>[]) {
            return makeInvoice({
                currency: 'USD',
                exchange_rate: '82.500000' as unknown as number,
                total: 800000,
                amount_paid: 800000,
                organization: makeOrganization({ currency: 'INR' }),
                payments,
            });
        }

        it('shows what each payment credited, at what rate, and the exchange gain so far', () => {
            const wrapper = mountComponent({
                invoice: usdInvoice([
                    makePayment({
                        id: 1,
                        currency: 'USD',
                        amount: 300000,
                        received_amount: 24930000,
                    }),
                    makePayment({
                        id: 2,
                        currency: 'USD',
                        amount: 500000,
                        received_amount: 41500000,
                    }),
                ]),
            });

            const notes = wrapper.findAll(
                '[data-testid="payment-received-note"]',
            );
            expect(notes).toHaveLength(2);
            expect(notes[0].text()).toContain('₹2,49,300.00 @ 83.10');
            expect(notes[1].text()).toContain('₹4,15,000.00 @ 83.00');

            const summary = wrapper.get(
                '[data-testid="payments-received-summary"]',
            );
            expect(summary.text()).toContain('₹6,64,300.00');
            expect(summary.text()).toContain('+₹4,300.00');
        });

        it('says nothing more about payments with no amount credited recorded', () => {
            const wrapper = mountComponent({
                invoice: usdInvoice([
                    makePayment({ currency: 'USD', amount: 800000 }),
                ]),
            });

            expect(
                wrapper.find('[data-testid="payment-received-note"]').exists(),
            ).toBe(false);
            expect(
                wrapper
                    .find('[data-testid="payments-received-summary"]')
                    .exists(),
            ).toBe(false);
        });

        it("adds nothing for an invoice in the organization's own currency", () => {
            const wrapper = mountComponent({
                invoice: makeInvoice({
                    currency: 'INR',
                    organization: makeOrganization({ currency: 'INR' }),
                    payments: [makePayment({ received_amount: 5000000 })],
                }),
            });

            expect(
                wrapper.find('[data-testid="payment-received-note"]').exists(),
            ).toBe(false);
            expect(
                wrapper
                    .find('[data-testid="payments-received-summary"]')
                    .exists(),
            ).toBe(false);
        });
    });
});
