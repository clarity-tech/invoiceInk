import { mount } from '@vue/test-utils';
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { defineComponent, h } from 'vue';
import { makeInvoice, makeOrganization, makePayment } from '../../helpers';

const mockPost = vi.fn();
const mockPut = vi.fn();
const mockClearErrors = vi.fn();
let formState: Record<string, unknown> = {};
let aiOn = false;

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: { auth: { currentTeam: { id: 1, ai: aiOn } } },
    }),
    useForm: (initial: Record<string, unknown>) => {
        formState = { ...initial };
        return new Proxy(formState, {
            get(target, prop) {
                if (prop === 'post') return mockPost;
                if (prop === 'put') return mockPut;
                if (prop === 'clearErrors') return mockClearErrors;
                if (prop === 'reset') return vi.fn();
                if (prop === 'errors') return {};
                if (prop === 'processing') return false;
                return target[prop as string];
            },
            set(target, prop, value) {
                target[prop as string] = value;
                return true;
            },
        });
    },
}));

vi.mock('@/composables/useFormatMoney', async (importOriginal) => ({
    // The received-amount field also formats bare figures and symbols, which
    // are not what this file stubs.
    ...(await importOriginal<typeof import('@/composables/useFormatMoney')>()),
    formatMoney: (amount: number, currency: string) => {
        const val = (amount / 100).toFixed(2);
        const symbols: Record<string, string> = {
            INR: '₹',
            USD: '$',
            AED: 'AED',
        };
        return `${symbols[currency] ?? currency}${val}`;
    },
}));

import PaymentModal from '@/Components/Invoice/PaymentModal.vue';

const defaultInvoice = makeInvoice({
    total: 10000000,
    amount_paid: 3000000,
    currency: 'INR',
    invoice_number: 'INV-2026-03-0001',
});

describe('PaymentModal', () => {
    beforeEach(() => {
        formState = {};
        aiOn = false;
        vi.clearAllMocks();
    });

    it('does not render when show is false', () => {
        const wrapper = mount(PaymentModal, {
            props: { show: false, invoice: defaultInvoice },
        });
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
    });

    it('renders when show is true', () => {
        const wrapper = mount(PaymentModal, {
            props: { show: true, invoice: defaultInvoice },
        });
        expect(wrapper.find('[role="dialog"]').exists()).toBe(true);
    });

    it('displays invoice number in header', () => {
        const wrapper = mount(PaymentModal, {
            props: { show: true, invoice: defaultInvoice },
        });
        expect(wrapper.text()).toContain('INV-2026-03-0001');
    });

    it('shows Record Payment title', () => {
        const wrapper = mount(PaymentModal, {
            props: { show: true, invoice: defaultInvoice },
        });
        expect(wrapper.text()).toContain('Record Payment');
    });

    it('displays balance summary (total, paid, balance due)', () => {
        const wrapper = mount(PaymentModal, {
            props: { show: true, invoice: defaultInvoice },
        });
        const text = wrapper.text();
        expect(text).toContain('Total');
        expect(text).toContain('Paid');
        expect(text).toContain('Balance Due');
    });

    it.each([
        ['IN', 'Subtotal (before GST)', true],
        ['AE', 'Subtotal', false],
    ] as const)(
        'labels the subtotal for an organization in %s',
        (country, label, mentionsGst) => {
            const wrapper = mount(PaymentModal, {
                props: {
                    show: true,
                    invoice: makeInvoice({
                        organization: makeOrganization({
                            country_code: country,
                        }),
                    }),
                },
            });
            const text = wrapper.text();

            expect(text).toContain(label);
            expect(text).toContain('₹100000.00');
            expect(text.includes('GST')).toBe(mentionsGst);
        },
    );

    it('leaves the subtotal out when it is the total', () => {
        const wrapper = mount(PaymentModal, {
            props: {
                show: true,
                invoice: makeInvoice({ subtotal: 10000000, total: 10000000 }),
            },
        });
        expect(wrapper.text()).not.toContain('Subtotal');
    });

    it('renders payment method dropdown with all options', () => {
        const wrapper = mount(PaymentModal, {
            props: { show: true, invoice: defaultInvoice },
        });
        const options = wrapper.find('select').findAll('option');
        // "Select method" + 7 payment methods
        expect(options).toHaveLength(8);
        expect(wrapper.text()).toContain('Bank Transfer');
        expect(wrapper.text()).toContain('UPI');
        expect(wrapper.text()).toContain('Cash');
    });

    it('renders reference and notes fields', () => {
        const wrapper = mount(PaymentModal, {
            props: { show: true, invoice: defaultInvoice },
        });
        expect(
            wrapper.find('input[placeholder="e.g. TXN-12345"]').exists(),
        ).toBe(true);
        expect(wrapper.find('textarea').exists()).toBe(true);
    });

    it('calls form.post() on submit', async () => {
        const invoice = makeInvoice({ id: 42 });
        const wrapper = mount(PaymentModal, {
            props: { show: true, invoice },
        });
        await wrapper.find('form').trigger('submit');
        expect(mockPost).toHaveBeenCalledWith(
            '/invoices/42/payments',
            expect.any(Object),
        );
    });

    it('emits close on cancel button click', async () => {
        const wrapper = mount(PaymentModal, {
            props: { show: true, invoice: defaultInvoice },
        });
        const cancelBtn = wrapper
            .findAll('button')
            .find((b) => b.text() === 'Cancel');
        await cancelBtn!.trigger('click');
        expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('emits close on X button click', async () => {
        const wrapper = mount(PaymentModal, {
            props: { show: true, invoice: defaultInvoice },
        });
        // X button is the first button with an SVG
        const closeBtn = wrapper.find('.text-faint-foreground');
        await closeBtn.trigger('click');
        expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('shows payment date field with date type', () => {
        const wrapper = mount(PaymentModal, {
            props: { show: true, invoice: defaultInvoice },
        });
        expect(wrapper.find('input[type="date"]').exists()).toBe(true);
    });

    it('shows amount field with number type', () => {
        const wrapper = mount(PaymentModal, {
            props: { show: true, invoice: defaultInvoice },
        });
        expect(wrapper.find('input[type="number"]').exists()).toBe(true);
    });

    it('displays currency prefix on amount field', () => {
        const wrapper = mount(PaymentModal, {
            props: { show: true, invoice: defaultInvoice },
        });
        expect(wrapper.text()).toContain('INR');
    });

    it('offers the TDS field only when TDS applies', () => {
        const without = mount(PaymentModal, {
            props: { show: true, invoice: defaultInvoice },
        });
        expect(without.find('#payment-tds-amount').exists()).toBe(false);

        const withTds = mount(PaymentModal, {
            props: { show: true, invoice: defaultInvoice, tdsApplies: true },
        });
        expect(withTds.find('#payment-tds-amount').exists()).toBe(true);
    });

    it('takes the TDS off the prefilled amount until the amount is typed over', async () => {
        const wrapper = mount(PaymentModal, {
            props: { show: false, invoice: defaultInvoice, tdsApplies: true },
        });
        await wrapper.setProps({ show: true });
        expect(formState.amount).toBe(7000000);

        await wrapper.find('#payment-tds-amount').setValue('1400');
        expect(formState.tds_amount).toBe(140000);
        expect(formState.amount).toBe(6860000);

        await wrapper.find('input[type="number"]').setValue('50000');
        await wrapper.find('#payment-tds-amount').setValue('1000');
        expect(formState.amount).toBe(5000000);
    });

    it('fills the TDS and its section from a rate on the subtotal', async () => {
        const wrapper = mount(PaymentModal, {
            props: {
                show: false,
                invoice: defaultInvoice,
                tdsApplies: true,
                tdsPresets: [
                    { section: '194C', label: 'Contract', rate: 200 },
                    { section: '194J', label: 'Professional', rate: 1000 },
                ],
            },
        });
        await wrapper.setProps({ show: true });

        await wrapper
            .findAll('button[type="button"]')
            .filter((b) => b.text().includes('194C'))[0]
            .trigger('click');

        // 2% of the 1,00,000.00 subtotal, off the 70,000.00 balance.
        expect(formState.tds_amount).toBe(200000);
        expect(formState.tds_section).toBe('194C');
        expect(formState.amount).toBe(6800000);
    });

    it('gives only the TDS not yet withheld, never more than the balance', async () => {
        const invoice = makeInvoice({
            subtotal: 10000000,
            total: 10000000,
            amount_paid: 9850000,
            payments: [makePayment({ amount: 9700000, tds_amount: 150000 })],
        });
        const wrapper = mount(PaymentModal, {
            props: {
                show: false,
                invoice,
                tdsApplies: true,
                tdsPresets: [
                    { section: '194J', label: 'Technical', rate: 200 },
                    { section: '194J', label: 'Professional', rate: 1000 },
                ],
            },
        });
        await wrapper.setProps({ show: true });
        const presets = wrapper
            .findAll('button[type="button"]')
            .filter((b) => b.text().includes('194J'));

        await presets[0].trigger('click');
        expect(formState.tds_amount).toBe(50000);
        expect(formState.amount).toBe(100000);

        await presets[1].trigger('click');
        expect(formState.tds_amount).toBe(150000);
        expect(formState.amount).toBe(0);
    });
    describe("the amount received in the organization's currency", () => {
        // USD 8,000.00 outstanding on an invoice raised at 82.50 by a seller
        // whose own currency is INR.
        const usdInvoice = makeInvoice({
            currency: 'USD',
            exchange_rate: '82.500000' as unknown as number,
            total: 800000,
            amount_paid: 0,
            organization: makeOrganization({ currency: 'INR' }),
        });

        async function openOn(invoice: typeof usdInvoice) {
            const wrapper = mount(PaymentModal, {
                props: { show: false, invoice },
            });
            await wrapper.setProps({ show: true });

            return wrapper;
        }

        it('is offered, beside the amount, only for an invoice in another currency', async () => {
            const foreign = await openOn(usdInvoice);
            const home = await openOn(defaultInvoice);

            expect(foreign.find('#payment-received-amount').exists()).toBe(
                true,
            );
            expect(foreign.text()).toContain('Received in INR');
            expect(home.find('#payment-received-amount').exists()).toBe(false);
            expect(home.text()).not.toContain('Received in');
        });

        it('starts blank, and a blank field is sent as null', async () => {
            const wrapper = await openOn(usdInvoice);

            expect(formState.received_amount).toBeNull();

            await wrapper.find('form').trigger('submit');

            expect(mockPost).toHaveBeenCalledOnce();
            expect(formState.received_amount).toBeNull();
        });

        it('sends what was typed in minor units', async () => {
            const wrapper = await openOn(usdInvoice);

            await wrapper.find('#payment-received-amount').setValue('664400');

            expect(formState.amount).toBe(800000);
            expect(formState.received_amount).toBe(66440000);
        });

        it("is sent as null for an invoice in the organization's own currency", async () => {
            const wrapper = await openOn(defaultInvoice);

            await wrapper.find('form').trigger('submit');

            expect(formState.received_amount).toBeNull();
        });

        it('is cleared when the dialog is opened again', async () => {
            const wrapper = await openOn(usdInvoice);
            await wrapper.find('#payment-received-amount').setValue('664400');

            await wrapper.setProps({ show: false });
            await wrapper.setProps({ show: true });

            expect(formState.received_amount).toBeNull();
        });
    });

    describe('editing a recorded payment', () => {
        // 1,00,000.00 total with 30,000.00 paid: 28,000.00 cash and 2,000.00
        // TDS on the payment being edited, 10,000.00 on an earlier one.
        const earlier = makePayment({
            id: 7,
            amount: 1000000,
            payment_date: '2026-03-01',
        });
        const recorded = makePayment({
            id: 9,
            invoice_id: 42,
            amount: 2800000,
            tds_amount: 200000,
            tds_section: '194C',
            payment_date: '2026-03-15T00:00:00.000000Z',
            payment_method: 'upi',
            reference: 'TXN-9',
            notes: 'Second instalment',
        });
        const invoice = makeInvoice({
            id: 42,
            subtotal: 10000000,
            total: 10000000,
            amount_paid: 4000000,
            currency: 'INR',
            payments: [earlier, recorded],
        });

        function mountEditing(props = {}) {
            return mount(PaymentModal, {
                props: {
                    show: false,
                    invoice,
                    payment: recorded,
                    tdsApplies: true,
                    ...props,
                },
            });
        }

        it('says it is editing', async () => {
            const wrapper = mountEditing();
            await wrapper.setProps({ show: true });

            expect(wrapper.find('h2').text()).toBe('Edit Payment');
            expect(wrapper.find('button[type="submit"]').text()).toBe(
                'Save changes',
            );
            expect(wrapper.text()).not.toContain('Record Payment');
        });

        it('opens on the stored figures, not on the balance due', async () => {
            const wrapper = mountEditing();
            await wrapper.setProps({ show: true });

            expect(formState.amount).toBe(2800000);
            expect(formState.tds_amount).toBe(200000);
            expect(formState.tds_section).toBe('194C');
            expect(formState.payment_date).toBe('2026-03-15');
            expect(formState.payment_method).toBe('upi');
            expect(formState.reference).toBe('TXN-9');
            expect(formState.notes).toBe('Second instalment');
            expect(
                (
                    wrapper.find('input[type="number"]')
                        .element as HTMLInputElement
                ).value,
            ).toBe('28000');
            expect(
                (wrapper.find('input[type="date"]').element as HTMLInputElement)
                    .value,
            ).toBe('2026-03-15');
        });

        it('shows nulls as empty fields', async () => {
            const wrapper = mountEditing({
                payment: makePayment({
                    id: 9,
                    payment_method: null,
                    reference: null,
                    notes: null,
                    tds_section: null,
                }),
            });
            await wrapper.setProps({ show: true });

            expect(formState.payment_method).toBe('');
            expect(formState.reference).toBe('');
            expect(formState.notes).toBe('');
            expect(formState.tds_section).toBe('');
        });

        describe('the amount the bank credited', () => {
            // USD 8,000.00 settled at once, credited as INR 6,64,400.00.
            const usdInvoice = makeInvoice({
                id: 42,
                currency: 'USD',
                exchange_rate: '82.500000' as unknown as number,
                total: 800000,
                amount_paid: 800000,
                organization: makeOrganization({ currency: 'INR' }),
            });
            const credited = makePayment({
                id: 9,
                invoice_id: 42,
                currency: 'USD',
                amount: 800000,
                received_amount: 66440000,
            });

            it('opens on it, and sends it back on save, so an edit does not clear it', async () => {
                const wrapper = mountEditing({
                    invoice: usdInvoice,
                    payment: credited,
                });
                await wrapper.setProps({ show: true });

                expect(formState.received_amount).toBe(66440000);
                expect(
                    Number(
                        (
                            wrapper.find('#payment-received-amount')
                                .element as HTMLInputElement
                        ).value,
                    ),
                ).toBe(664400);

                await wrapper.find('form').trigger('submit');

                expect(mockPut).toHaveBeenCalledOnce();
                expect(formState.received_amount).toBe(66440000);
            });

            it("opens blank on a payment that never had one, not on the last payment's", async () => {
                const wrapper = mountEditing({
                    invoice: usdInvoice,
                    payment: credited,
                });
                await wrapper.setProps({ show: true });
                await wrapper.setProps({ show: false });

                await wrapper.setProps({
                    payment: makePayment({
                        id: 10,
                        invoice_id: 42,
                        currency: 'USD',
                        amount: 800000,
                        received_amount: null,
                    }),
                });
                await wrapper.setProps({ show: true });

                expect(formState.received_amount).toBeNull();
            });
        });

        it('weighs the payment against what the others leave, not what it has already settled', async () => {
            const wrapper = mountEditing();
            await wrapper.setProps({ show: true });
            const text = wrapper.text();

            // 1,00,000.00 total, 10,000.00 on the other payment.
            expect(text).toContain('Paid on other payments');
            expect(text).toContain('₹10000.00');
            expect(text).toContain('₹90000.00');
            expect(text).toContain('Settles ₹30000.00 of the ₹90000.00 due.');
        });

        it('keeps the amount when TDS is changed', async () => {
            const wrapper = mountEditing();
            await wrapper.setProps({ show: true });

            await wrapper.find('#payment-tds-amount').setValue('1000');

            expect(formState.tds_amount).toBe(100000);
            expect(formState.amount).toBe(2800000);
        });

        it("leaves this payment's own TDS out of what a preset subtracts", async () => {
            const wrapper = mountEditing({
                tdsPresets: [{ section: '194C', label: 'Contract', rate: 200 }],
            });
            await wrapper.setProps({ show: true });

            await wrapper
                .findAll('button[type="button"]')
                .filter((b) => b.text().includes('194C'))[0]
                .trigger('click');

            // 2% of the 1,00,000.00 subtotal; the earlier payment withheld none.
            expect(formState.tds_amount).toBe(200000);
            expect(formState.tds_section).toBe('194C');
            expect(formState.amount).toBe(2800000);
        });

        it('offers the TDS field on a payment that has TDS, even where it would not be offered', async () => {
            const wrapper = mountEditing({ tdsApplies: false });
            await wrapper.setProps({ show: true });
            expect(wrapper.find('#payment-tds-amount').exists()).toBe(true);

            const without = mountEditing({
                tdsApplies: false,
                payment: makePayment({ id: 9, tds_amount: 0 }),
            });
            await without.setProps({ show: true });
            expect(without.find('#payment-tds-amount').exists()).toBe(false);
        });

        it('saves with PUT to the payment, never POST', async () => {
            const wrapper = mountEditing();
            await wrapper.setProps({ show: true });

            await wrapper.find('form').trigger('submit');

            expect(mockPut).toHaveBeenCalledWith(
                '/invoices/42/payments/9',
                expect.objectContaining({ preserveScroll: true }),
            );
            expect(mockPost).not.toHaveBeenCalled();
        });

        it('closes once saved', async () => {
            const wrapper = mountEditing();
            await wrapper.setProps({ show: true });
            await wrapper.find('form').trigger('submit');

            const options = mockPut.mock.calls[0][1] as {
                onSuccess: () => void;
            };
            options.onSuccess();

            expect(wrapper.emitted('close')).toHaveLength(1);
        });

        it('goes back to recording when the payment is cleared', async () => {
            const wrapper = mountEditing();
            await wrapper.setProps({ show: true });
            await wrapper.setProps({ show: false });
            await wrapper.setProps({ payment: null });
            await wrapper.setProps({ show: true });

            expect(wrapper.find('h2').text()).toBe('Record Payment');
            // The 60,000.00 balance, not the stored 28,000.00.
            expect(formState.amount).toBe(6000000);
            expect(formState.tds_amount).toBe(0);
            expect(formState.reference).toBe('');

            await wrapper.find('form').trigger('submit');
            expect(mockPost).toHaveBeenCalledWith(
                '/invoices/42/payments',
                expect.any(Object),
            );
        });
    });

    describe('filling the form from a document', () => {
        const suggestion = {
            amount: 6000000,
            tds_amount: 100000,
            tds_section: '194J',
            payment_date: '2026-12-05',
            payment_method: 'bank_transfer',
            reference: 'UTR9001',
            notes: 'NEFT-NORTHWIND-INV 26001',
        };

        // Stands in for the section, which has its own tests: it only says
        // what it read.
        const DocumentStub = defineComponent({
            emits: ['apply'],
            setup:
                (_, { emit }) =>
                () =>
                    h('button', {
                        'data-testid': 'document-stub',
                        onClick: () => emit('apply', suggestion),
                    }),
        });

        async function openModal(props: Record<string, unknown> = {}) {
            const wrapper = mount(PaymentModal, {
                props: {
                    show: false,
                    invoice: defaultInvoice,
                    tdsApplies: true,
                    ...props,
                },
                global: { stubs: { PaymentFromDocument: DocumentStub } },
            });
            await wrapper.setProps({ show: true });

            return wrapper;
        }

        it('is offered only when AI is on for the organization', async () => {
            expect(
                (await openModal())
                    .find('[data-testid="document-stub"]')
                    .exists(),
            ).toBe(false);

            aiOn = true;

            expect(
                (await openModal())
                    .find('[data-testid="document-stub"]')
                    .exists(),
            ).toBe(true);
        });

        it('puts what it read in the form, and a later TDS change leaves the amount alone', async () => {
            aiOn = true;
            const wrapper = await openModal();

            await wrapper
                .find('[data-testid="document-stub"]')
                .trigger('click');

            expect(formState).toMatchObject({
                amount: 6000000,
                tds_amount: 100000,
                tds_section: '194J',
                payment_date: '2026-12-05',
                payment_method: 'bank_transfer',
                reference: 'UTR9001',
                notes: 'NEFT-NORTHWIND-INV 26001',
            });

            await wrapper.find('#payment-tds-amount').setValue('500');

            expect(formState.tds_amount).toBe(50000);
            expect(formState.amount).toBe(6000000);
        });

        it('leaves out TDS where the dialog does not offer it', async () => {
            aiOn = true;
            const wrapper = await openModal({ tdsApplies: false });

            await wrapper
                .find('[data-testid="document-stub"]')
                .trigger('click');

            expect(formState.tds_amount).toBe(0);
            expect(formState.tds_section).toBe('');
            expect(formState.amount).toBe(6000000);
        });

        it('fills a payment being edited too, and keeps the amount received', async () => {
            aiOn = true;
            const wrapper = await openModal({
                tdsApplies: false,
                payment: makePayment({
                    id: 9,
                    amount: 100000,
                    tds_amount: 0,
                    received_amount: 66440000,
                }),
            });

            await wrapper
                .find('[data-testid="document-stub"]')
                .trigger('click');

            expect(formState.amount).toBe(6000000);
            expect(formState.reference).toBe('UTR9001');
            // The document says nothing about what the bank credited, so
            // the figure already on the payment stays.
            expect(formState.received_amount).toBe(66440000);
        });
    });
});
