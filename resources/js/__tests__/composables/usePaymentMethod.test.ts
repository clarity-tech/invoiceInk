import { describe, expect, it } from 'vitest';
import { paymentMethodLabel } from '@/composables/usePaymentMethod';

describe('paymentMethodLabel', () => {
    it.each([
        ['upi', 'UPI'],
        ['paypal', 'PayPal'],
        ['bank_transfer', 'Bank Transfer'],
    ])('spells out %s as the payment dialog does', (method, label) => {
        expect(paymentMethodLabel(method)).toBe(label);
    });

    it('title-cases a method the dialog does not offer', () => {
        expect(paymentMethodLabel('demand_draft_issued')).toBe(
            'Demand Draft Issued',
        );
    });

    it('says when no method was recorded', () => {
        expect(paymentMethodLabel(null)).toBe('Method not recorded');
    });
});
