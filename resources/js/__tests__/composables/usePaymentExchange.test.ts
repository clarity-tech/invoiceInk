import { describe, expect, it } from 'vitest';
import {
    MAX_RECEIVED_AMOUNT,
    convertAtRate,
    formatRate,
    hasComparableRate,
    isForeignInvoice,
    paymentDifference,
    rateToMicro,
    realisedRateMicro,
    summarisePayments,
    valueAtIssueRate,
} from '@/composables/usePaymentExchange';
import { makeInvoice, makeOrganization, makePayment } from '../helpers';
import type { Currency, Payment } from '@/types';

/*
 * The browser's twin of the PHP helpers, so every figure here is the one the
 * PHP tests pin (tests/Unit/Models/PaymentValuationTest.php): a seller whose
 * own currency is INR, a USD invoice raised at 82.50, and ₹6,64,400.00
 * credited for USD 8,000.00. Amounts are minor units.
 */

function usdInvoice(
    payments: Partial<Payment>[] = [],
    rate: string | number = '82.500000',
    currency: Currency = 'USD',
    home: Currency = 'INR',
) {
    return makeInvoice({
        currency,
        // The server sends the rate as the "82.500000" the cast presents.
        exchange_rate: rate as unknown as number,
        organization: makeOrganization({ currency: home }),
        payments: payments.map((payment, index) =>
            makePayment({ id: index + 1, ...payment }),
        ),
    });
}

describe('rateToMicro', () => {
    it.each([
        ['82.500000', 82_500_000n],
        [82.5, 82_500_000n],
        ['83.123457', 83_123_457n],
        [1, 1_000_000n],
        ['0.000001', 1n],
        // Never given more than six places, but not read past them.
        ['83.1234567', 83_123_456n],
        [null, 1_000_000n],
    ])('reads %s as %s micro-units', (rate, micro) => {
        expect(rateToMicro(rate)).toBe(micro);
    });
});

describe('convertAtRate', () => {
    it('values the worked example', () => {
        expect(convertAtRate(800_000, '82.500000')).toBe(66_000_000);
    });

    it.each([
        ['0.5', 1, 1],
        ['0.499999', 1, 0],
        ['0.500001', 1, 1],
        ['0.333333', 1, 0],
        ['82.5', 0, 0],
        ['83.123457', 100_000_000, 8_312_345_700],
        ['96.123456', 12_345, 1_186_644],
        ['82.500001', 99_999, 8_249_918],
        ['0.552341', 100_000_000, 55_234_100],
    ])('at %s, %i rounds half up to %i', (rate, amount, expected) => {
        expect(convertAtRate(amount, rate)).toBe(expected);
    });

    it('does not pass through a float for a very large amount', () => {
        expect(convertAtRate(100_000_000_000_000, '82.5')).toBe(
            8_250_000_000_000_000,
        );
    });
});

describe('realisedRateMicro and formatRate', () => {
    it('works out the rate the bank gave', () => {
        expect(realisedRateMicro(800_000, 66_440_000)).toBe(83_050_000n);
    });

    it.each([
        [800_000, 66_440_001, 83_050_001n],
        [3, 1, 333_333n],
        [3, 2, 666_667n],
        [300_000, 100, 333n],
        [1, MAX_RECEIVED_AMOUNT, 9_000_000_000_000_000_000n],
    ])('%i credited as %i is rounded half up', (amount, received, micro) => {
        expect(realisedRateMicro(amount, received)).toBe(micro);
    });

    it('has none without an amount credited, without cash, or past the limit', () => {
        expect(realisedRateMicro(800_000, null)).toBeNull();
        expect(realisedRateMicro(800_000, undefined)).toBeNull();
        expect(realisedRateMicro(0, 100)).toBeNull();
        expect(realisedRateMicro(800_000, MAX_RECEIVED_AMOUNT + 1)).toBeNull();
    });

    it.each([
        [83_050_000n, '83.05'],
        [83_051_200n, '83.0512'],
        [83_123_457n, '83.123457'],
        [82_000_000n, '82.00'],
        [5_000n, '0.005'],
        [12_000n, '0.012'],
        [1_000_000n, '1.00'],
    ])('shows %s as %s', (micro, text) => {
        expect(formatRate(micro)).toBe(text);
    });
});

describe('which invoices are foreign', () => {
    it.each([
        ['USD', 'INR', true],
        ['INR', 'USD', true],
        ['INR', 'INR', false],
    ] as const)(
        '%s in a %s organization is foreign: %s',
        (invoice, home, foreign) => {
            expect(
                isForeignInvoice(usdInvoice([], '82.5', invoice, home)),
            ).toBe(foreign);
        },
    );

    it('is not foreign when the page does not carry the organization', () => {
        expect(isForeignInvoice(makeInvoice({ currency: 'USD' }))).toBe(false);
    });

    it('does not compare against the 1.0 placeholder rate', () => {
        expect(hasComparableRate(usdInvoice([], '82.500000'))).toBe(true);
        expect(hasComparableRate(usdInvoice([], '1.000000'))).toBe(false);
        expect(hasComparableRate(usdInvoice([], 1, 'INR', 'INR'))).toBe(false);
    });
});

describe('one payment', () => {
    it('values the cash at the issue-date rate', () => {
        expect(valueAtIssueRate(usdInvoice(), 800_000)).toBe(66_000_000);
    });

    it('is a gain or a loss against it, and nothing without an amount credited', () => {
        const invoice = usdInvoice();

        expect(
            paymentDifference(invoice, {
                amount: 800_000,
                received_amount: 66_440_000,
            }),
        ).toBe(440_000);
        expect(
            paymentDifference(invoice, {
                amount: 800_000,
                received_amount: 65_880_000,
            }),
        ).toBe(-120_000);
        expect(
            paymentDifference(invoice, {
                amount: 800_000,
                received_amount: null,
            }),
        ).toBeNull();
        expect(paymentDifference(invoice, { amount: 800_000 })).toBeNull();
    });

    it('withholds the gain when the invoice rate is the 1.0 placeholder', () => {
        expect(
            paymentDifference(usdInvoice([], '1.000000'), {
                amount: 800_000,
                received_amount: 66_440_000,
            }),
        ).toBeNull();
    });
});

describe('summarisePayments', () => {
    it('adds up part payments, each with its own amount credited', () => {
        const summary = summarisePayments(
            usdInvoice([
                { amount: 300_000, received_amount: 24_930_000 },
                { amount: 500_000, received_amount: 41_500_000 },
            ]),
        );

        expect(summary).toEqual({
            received: 66_430_000,
            atIssueRate: 66_000_000,
            difference: 430_000,
            recordedCount: 2,
            unrecordedCount: 0,
        });
    });

    it('values a payment with nothing recorded at the invoice rate, and counts it', () => {
        const summary = summarisePayments(
            usdInvoice([
                { amount: 300_000, received_amount: 24_930_000 },
                { amount: 500_000, received_amount: null },
                // A payment from before the column: the key is not there at all.
                { amount: 0, tds_amount: 5_000 },
            ]),
        );

        expect(summary.received).toBe(24_930_000 + 41_250_000);
        expect(summary.atIssueRate).toBe(66_000_000);
        expect(summary.difference).toBe(180_000);
        expect(summary.recordedCount).toBe(1);
        // The TDS-only payment has no cash to be credited, so it is not "missing".
        expect(summary.unrecordedCount).toBe(1);
    });

    it('rounds each payment on its own', () => {
        const summary = summarisePayments(
            usdInvoice([{ amount: 1 }, { amount: 1 }, { amount: 1 }], '0.5'),
        );

        expect(summary.atIssueRate).toBe(3);
    });

    it('has no difference on the 1.0 placeholder rate, but still adds up what was credited', () => {
        const summary = summarisePayments(
            usdInvoice(
                [{ amount: 800_000, received_amount: 66_440_000 }],
                '1.000000',
            ),
        );

        expect(summary.received).toBe(66_440_000);
        expect(summary.atIssueRate).toBe(0);
        expect(summary.difference).toBeNull();
    });

    it('cannot value a payment with nothing recorded on the 1.0 placeholder rate', () => {
        // At 1.0, USD 5,000.00 would count as 5,000.00 rupees.
        const summary = summarisePayments(
            usdInvoice(
                [
                    { amount: 300_000, received_amount: 24_930_000 },
                    { amount: 500_000, received_amount: null },
                ],
                '1.000000',
            ),
        );

        expect(summary).toEqual({
            received: 24_930_000,
            atIssueRate: 0,
            difference: null,
            recordedCount: 1,
            unrecordedCount: 1,
        });
    });
});
