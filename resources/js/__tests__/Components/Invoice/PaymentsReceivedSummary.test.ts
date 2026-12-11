import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PaymentsReceivedSummary from '@/Components/Invoice/PaymentsReceivedSummary.vue';
import { makeInvoice, makeOrganization, makePayment } from '../../helpers';
import type { Currency, Payment } from '@/types';

function summary(
    payments: Partial<Payment>[],
    rate = '82.500000',
    currency: Currency = 'USD',
    home: Currency = 'INR',
) {
    return mount(PaymentsReceivedSummary, {
        props: {
            invoice: makeInvoice({
                currency,
                exchange_rate: rate as unknown as number,
                organization: makeOrganization({ currency: home }),
                payments: payments.map((payment, index) =>
                    makePayment({ id: index + 1, ...payment }),
                ),
            }),
        },
    });
}

const root = '[data-testid="payments-received-summary"]';

describe('PaymentsReceivedSummary', () => {
    it('sets what the bank credited against the same payments at the issue-date rate', () => {
        const wrapper = summary([
            { amount: 800_000, received_amount: 66_440_000 },
        ]);
        const text = wrapper.text();

        expect(text).toContain('Received in INR');
        expect(text).toContain('₹6,64,400.00');
        expect(text).toContain('The same at the issue-date rate (82.50)');
        expect(text).toContain('₹6,60,000.00');
        expect(text).toContain('Exchange gain');
        expect(text).toContain('+₹4,400.00');
    });

    it('adds up part payments, each with its own amount credited', () => {
        const wrapper = summary([
            { amount: 300_000, received_amount: 24_930_000 },
            { amount: 500_000, received_amount: 41_500_000 },
        ]);

        expect(wrapper.text()).toContain('₹6,64,300.00');
        expect(wrapper.text()).toContain('+₹4,300.00');
        expect(wrapper.text()).not.toContain('no INR amount recorded');
    });

    it('colours a gain as success and a loss as destructive', () => {
        const gain = summary([
            { amount: 800_000, received_amount: 66_440_000 },
        ]);
        const loss = summary([
            { amount: 800_000, received_amount: 65_880_000 },
        ]);

        expect(gain.get('dd.text-success').text()).toBe('+₹4,400.00');
        expect(loss.get('dd.text-destructive').text()).toBe('−₹1,200.00');
        expect(loss.text()).toContain('Exchange loss');
    });

    it('reads a bank rate equal to the issue-date rate as no difference', () => {
        const wrapper = summary([
            { amount: 800_000, received_amount: 66_000_000 },
        ]);

        expect(wrapper.text()).toContain('Exchange difference');
        expect(
            wrapper.find('dd.text-success, dd.text-destructive').exists(),
        ).toBe(false);
    });

    it('says how many payments have no amount recorded and how they are valued', () => {
        const wrapper = summary([
            { amount: 300_000, received_amount: 24_930_000 },
            { amount: 500_000, received_amount: null },
            { amount: 0, tds_amount: 5_000 },
        ]);
        const text = wrapper.text();

        // 24,930,000 credited + USD 5,000.00 at 82.50, against the same two at issue.
        expect(text).toContain('₹6,61,800.00');
        expect(text).toContain('+₹1,800.00');
        expect(text).toContain(
            '1 of 2 payments has no INR amount recorded. It is valued at the issue-date rate, 82.50, so it adds nothing to the gain or loss.',
        );
    });

    it('speaks of several payments in the plural', () => {
        const wrapper = summary([
            { amount: 800_000, received_amount: 66_440_000 },
            { amount: 100_000, received_amount: null },
            { amount: 200_000, received_amount: null },
        ]);

        expect(wrapper.text()).toContain(
            '2 of 3 payments have no INR amount recorded. They are valued at the issue-date rate, 82.50, so they add nothing to the gain or loss.',
        );
    });

    it('says TDS is not counted only when a payment carries some', () => {
        const without = summary([
            { amount: 800_000, received_amount: 66_440_000 },
        ]);
        const withTds = summary([
            {
                amount: 784_000,
                tds_amount: 16_000,
                received_amount: 65_000_000,
            },
        ]);

        expect(without.text()).not.toContain('TDS');
        expect(withTds.text()).toContain('TDS is withheld, not credited');
    });

    it('shows only what was credited when the invoice has no real issue-date rate', () => {
        const wrapper = summary(
            [{ amount: 800_000, received_amount: 66_440_000 }],
            '1.000000',
        );
        const text = wrapper.text();

        expect(text).toContain('₹6,64,400.00');
        expect(text).not.toContain('Exchange gain');
        expect(text).not.toContain('issue-date rate (');
        expect(text).toContain('no exchange rate from its issue date');
    });

    it('leaves a payment with nothing recorded out of the total when there is no real issue-date rate', () => {
        const wrapper = summary(
            [
                { amount: 300_000, received_amount: 24_930_000 },
                { amount: 500_000, received_amount: null },
            ],
            '1.000000',
        );
        const text = wrapper.text();

        // Not ₹2,54,300.00, which would count USD 5,000.00 as 5,000.00 rupees.
        expect(text).toContain('₹2,49,300.00');
        expect(text).not.toContain('₹2,54,300.00');
        expect(text).toContain(
            '1 of 2 payments has no INR amount recorded. It cannot be valued without an issue-date rate, so it is left out of the total.',
        );
        expect(text).not.toContain('valued at the issue-date rate');
    });

    it('is not there before any payment has an amount recorded', () => {
        expect(
            summary([{ amount: 800_000, received_amount: null }])
                .find(root)
                .exists(),
        ).toBe(false);
        expect(summary([]).find(root).exists()).toBe(false);
    });

    it("is not there on an invoice in the organization's own currency", () => {
        expect(
            summary(
                [{ amount: 800_000, received_amount: 800_000 }],
                '1.000000',
                'INR',
                'INR',
            )
                .find(root)
                .exists(),
        ).toBe(false);
    });
});
