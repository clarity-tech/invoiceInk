import type { Currency, Invoice, Payment } from '@/types';

/**
 * What a payment on an invoice in another currency is worth in the
 * organization's own, and what the exchange gained or lost. The browser's twin
 * of Invoice::toOrganizationCurrency(), Payment::realisedRateMicro() and
 * Invoice::paymentValuation(): the pages work these out from the payments
 * already on them rather than being handed a second copy, so the arithmetic is
 * the same integers and the same rounding, written the same way, and the tests
 * on both sides use the same worked example.
 *
 * Every amount is in minor units. A rate is held as an integer of micro-units
 * (1.0 is 1,000,000), the way the invoices table stores it. BigInt does the
 * multiplying, so no step passes through a float.
 */

const SCALE = 1_000_000n;

/** The most the server takes for an amount received, in minor units. */
export const MAX_RECEIVED_AMOUNT = 9_000_000_000_000;

/**
 * An invoice's `exchange_rate` as micro-units. The server sends "82.500000"
 * although the type says number, and a test may pass 82.5; both read the same.
 */
export function rateToMicro(rate: string | number | null | undefined): bigint {
    const text = String(rate ?? '1').trim();
    const match = /^(\d+)(?:\.(\d*))?$/.exec(text);

    if (!match) {
        return BigInt(Math.round(Number(text) * 1_000_000) || 0);
    }

    const fraction = (match[2] ?? '').padEnd(6, '0').slice(0, 6);

    return BigInt(match[1]) * SCALE + BigInt(fraction);
}

/** An amount in the invoice's currency, in the organization's at `rate`, rounded half up. */
export function convertAtRate(
    minorUnits: number,
    rate: string | number | null | undefined,
): number {
    return Number(
        (BigInt(minorUnits) * rateToMicro(rate) + SCALE / 2n) / SCALE,
    );
}

/**
 * The rate the bank gave: units of the organization's currency for one of the
 * invoice's, in micro-units, rounded half up. Null without cash to compare
 * the amount credited with.
 */
export function realisedRateMicro(
    amount: number,
    received: number | null | undefined,
): bigint | null {
    if (
        received === null ||
        received === undefined ||
        amount <= 0 ||
        received > MAX_RECEIVED_AMOUNT
    ) {
        return null;
    }

    const divisor = BigInt(amount);
    const scaled = BigInt(received) * SCALE;
    const quotient = scaled / divisor;
    const remainder = scaled % divisor;

    return remainder >= divisor - remainder ? quotient + 1n : quotient;
}

/**
 * A rate for people: the whole digits it has, at least two decimals, at most
 * the six it is kept to. 83.05, 83.0512, 0.0120.
 */
export function formatRate(micro: bigint): string {
    const whole = micro / SCALE;
    const fraction = (micro % SCALE)
        .toString()
        .padStart(6, '0')
        .replace(/0+$/, '')
        .padEnd(2, '0');

    return `${whole}.${fraction}`;
}

/** The organization's own currency, which `invoice.organization` carries on both invoice pages. */
export function organizationCurrency(invoice: Invoice): Currency | null {
    return invoice.organization?.currency ?? null;
}

/** Whether the invoice is in a currency other than the organization's. Invoice::isForeignCurrency(). */
export function isForeignInvoice(invoice: Invoice): boolean {
    const home = organizationCurrency(invoice);

    return home !== null && !!invoice.currency && invoice.currency !== home;
}

/**
 * Whether the invoice's rate is one to compare a payment with. A foreign
 * invoice stored at exactly 1.0 got that as a placeholder while the rate feed
 * was down. Invoice::hasComparableExchangeRate().
 */
export function hasComparableRate(invoice: Invoice): boolean {
    return (
        isForeignInvoice(invoice) &&
        rateToMicro(invoice.exchange_rate) !== SCALE
    );
}

/** The cash at the invoice's issue-date rate. Payment::valueAtIssueRate(). */
export function valueAtIssueRate(invoice: Invoice, amount: number): number {
    return convertAtRate(amount, invoice.exchange_rate);
}

/** Gain (positive) or loss (negative) on one payment, or null when there is nothing to compare. */
export function paymentDifference(
    invoice: Invoice,
    payment: Pick<Payment, 'amount' | 'received_amount'>,
): number | null {
    if (
        payment.received_amount === null ||
        payment.received_amount === undefined ||
        !hasComparableRate(invoice)
    ) {
        return null;
    }

    return payment.received_amount - valueAtIssueRate(invoice, payment.amount);
}

export interface PaymentSummary {
    /** What the payments came to: the amount credited where recorded, else the cash at the invoice's rate (nothing, with no comparable rate). */
    received: number;
    /** The same payments, every one valued at the invoice's rate; zero with no comparable rate. */
    atIssueRate: number;
    /** Gain (positive) or loss (negative), or null when the invoice's rate is not one to compare with. */
    difference: number | null;
    recordedCount: number;
    unrecordedCount: number;
}

/**
 * The cash payments in the organization's currency. Each is rounded on its
 * own and the figures summed, so the total is the sum of what the rows show.
 * A payment of TDS alone has no cash for a bank to have credited and is
 * skipped. Where the invoice has no real rate, a payment with nothing recorded
 * adds nothing and `atIssueRate` stays zero. Invoice::paymentValuation().
 */
export function summarisePayments(invoice: Invoice): PaymentSummary {
    const comparable = hasComparableRate(invoice);
    const summary: PaymentSummary = {
        received: 0,
        atIssueRate: 0,
        difference: null,
        recordedCount: 0,
        unrecordedCount: 0,
    };

    for (const payment of invoice.payments ?? []) {
        if (payment.amount <= 0) {
            continue;
        }

        const atIssue = valueAtIssueRate(invoice, payment.amount);
        const recorded =
            payment.received_amount !== null &&
            payment.received_amount !== undefined;

        if (recorded) {
            summary.recordedCount++;
            summary.received += payment.received_amount as number;
        } else {
            summary.unrecordedCount++;

            // With no real rate the stand-in would be the 1.0 placeholder, so
            // a payment with nothing recorded cannot be valued at all.
            if (comparable) {
                summary.received += atIssue;
            }
        }

        if (comparable) {
            summary.atIssueRate += atIssue;
        }
    }

    summary.difference = comparable
        ? summary.received - summary.atIssueRate
        : null;

    return summary;
}
