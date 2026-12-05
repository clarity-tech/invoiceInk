/**
 * The methods the payment dialog offers, by the value it stores. Words like
 * UPI and PayPal do not survive turning `snake_case` into title case, so the
 * known ones are spelled out.
 */
const LABELS: Record<string, string> = {
    bank_transfer: 'Bank Transfer',
    cash: 'Cash',
    cheque: 'Cheque',
    upi: 'UPI',
    credit_card: 'Credit Card',
    paypal: 'PayPal',
    other: 'Other',
};

/**
 * How a payment was made, for display. A method stored before this list, or
 * typed in some other way, reads as its words in title case.
 */
export function paymentMethodLabel(method: string | null | undefined): string {
    if (!method) {
        return 'Method not recorded';
    }

    return (
        LABELS[method] ??
        method
            .replace(/_/g, ' ')
            .replace(/\b\w/g, (letter: string) => letter.toUpperCase())
    );
}
