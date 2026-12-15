import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PaymentReceivedNote from '@/Components/Invoice/PaymentReceivedNote.vue';
import { makeInvoice, makeOrganization, makePayment } from '../../helpers';
import type { Currency, Payment } from '@/types';

function note(
    payment: Partial<Payment>,
    currency: Currency = 'USD',
    home: Currency = 'INR',
) {
    return mount(PaymentReceivedNote, {
        props: {
            invoice: makeInvoice({
                currency,
                exchange_rate: '82.500000' as unknown as number,
                organization: makeOrganization({ currency: home }),
            }),
            payment: makePayment({ amount: 800_000, ...payment }),
        },
    });
}

describe('PaymentReceivedNote', () => {
    it('shows what the bank credited for a payment and the rate it was at', () => {
        const wrapper = note({ received_amount: 66_440_000 });

        expect(wrapper.text()).toContain('₹6,64,400.00 @ 83.05');
        expect(wrapper.text()).toContain('Credited as');
    });

    it('shows the gain against the issue-date rate in the success colour', () => {
        const wrapper = note({ received_amount: 66_440_000 });
        const difference = wrapper.get('.text-success');

        expect(difference.text()).toBe('(+₹4,400.00)');
        expect(difference.attributes('title')).toBe('Exchange gain');
    });

    it('shows a loss in the destructive colour', () => {
        const wrapper = note({ received_amount: 65_880_000 });
        const difference = wrapper.get('.text-destructive');

        expect(difference.text()).toBe('(−₹1,200.00)');
        expect(difference.attributes('title')).toBe('Exchange loss');
        expect(wrapper.text()).toContain('₹6,58,800.00 @ 82.35');
    });

    it('shows no difference when it is exactly the issue-date value', () => {
        const wrapper = note({ received_amount: 66_000_000 });

        expect(wrapper.text()).toContain('₹6,60,000.00 @ 82.50');
        expect(wrapper.find('.text-success, .text-destructive').exists()).toBe(
            false,
        );
    });

    it('shows nothing for a payment with no amount credited recorded', () => {
        expect(note({ received_amount: null }).html()).toBe('<!--v-if-->');
        // A payment from before the column has no key at all.
        expect(note({}).html()).toBe('<!--v-if-->');
    });

    it("shows nothing on an invoice in the organization's own currency", () => {
        expect(note({ received_amount: 800_000 }, 'INR', 'INR').html()).toBe(
            '<!--v-if-->',
        );
    });

    it('shows nothing for a payment of TDS alone', () => {
        expect(
            note({
                amount: 0,
                tds_amount: 5_000,
                received_amount: null,
            }).html(),
        ).toBe('<!--v-if-->');
    });
});
