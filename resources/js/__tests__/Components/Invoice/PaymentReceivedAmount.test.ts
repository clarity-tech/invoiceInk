import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PaymentReceivedAmount from '@/Components/Invoice/PaymentReceivedAmount.vue';
import { makeInvoice, makeOrganization } from '../../helpers';
import type { Currency } from '@/types';

// A seller whose own currency is INR, and a USD invoice raised at 82.50:
// USD 8,000.00 is worth ₹6,60,000.00 at issue.
function usdInvoice(rate = '82.500000', home: Currency = 'INR') {
    return makeInvoice({
        currency: 'USD',
        exchange_rate: rate as unknown as number,
        organization: makeOrganization({ currency: home }),
    });
}

function mountField(
    props: Partial<InstanceType<typeof PaymentReceivedAmount>['$props']> = {},
) {
    const wrapper = mount(PaymentReceivedAmount, {
        props: {
            invoice: usdInvoice(),
            amount: 800_000,
            modelValue: null,
            'onUpdate:modelValue': (value: number | null) =>
                wrapper.setProps({ modelValue: value }),
            ...props,
        },
    });

    return wrapper;
}

describe('PaymentReceivedAmount', () => {
    it("is offered in the organization's currency for an invoice in another", () => {
        const wrapper = mountField();

        expect(wrapper.text()).toContain('Received in INR');
        expect(wrapper.text()).toContain('(optional)');
        expect(wrapper.find('#payment-received-amount').exists()).toBe(true);
        expect(wrapper.find('label').attributes('for')).toBe(
            'payment-received-amount',
        );
    });

    it("names the organization's actual currency, not a fixed one", () => {
        const wrapper = mountField({
            invoice: makeInvoice({
                currency: 'INR',
                exchange_rate: '0.012000' as unknown as number,
                organization: makeOrganization({ currency: 'AED' }),
            }),
            amount: 800_000,
        });

        expect(wrapper.text()).toContain('Received in AED');
        expect(wrapper.text()).not.toContain('Received in INR');
    });

    it('keeps a currency code apart from the rate it prefixes, as the money figures do', async () => {
        // A UAE seller whose books are in AED, and a USD invoice raised at
        // 3.6725: USD 8,000.00 is AED 29,380.00 at issue. The bank credits
        // AED 29,400.00, a rate of 3.675.
        const wrapper = mountField({
            invoice: usdInvoice('3.672500', 'AED'),
        });

        await wrapper.find('#payment-received-amount').setValue('29400');

        expect(
            wrapper.get('[data-testid="received-amount-rate"]').text(),
        ).toContain('1 USD = AED 3.675');
        expect(
            wrapper.get('[data-testid="received-amount-difference"]').text(),
        ).toBe('Exchange gain: AED 20.00 more than at issue');
    });

    it.each([
        [
            "an invoice in the organization's own currency",
            makeInvoice({
                currency: 'INR',
                organization: makeOrganization({ currency: 'INR' }),
            }),
        ],
        [
            'a page that does not carry the organization',
            makeInvoice({ currency: 'USD' }),
        ],
    ])('is not offered for %s', (_name, invoice) => {
        const wrapper = mountField({ invoice });

        expect(wrapper.find('#payment-received-amount').exists()).toBe(false);
        expect(wrapper.text()).toBe('');
    });

    it('is not offered for a payment of TDS alone, which has no cash', () => {
        const wrapper = mountField({ amount: 0 });

        expect(wrapper.find('#payment-received-amount').exists()).toBe(false);
    });

    it('clears itself when the cash goes, so the server is never sent what nobody can see', async () => {
        const wrapper = mountField({ modelValue: 66_440_000 });

        await wrapper.setProps({ amount: 0 });

        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([null]);
    });

    it('leaves a blank field alone when the cash goes', async () => {
        const wrapper = mountField();

        await wrapper.setProps({ amount: 0 });

        expect(wrapper.emitted('update:modelValue')).toBeUndefined();
    });

    it('suggests the issue-date value as its placeholder, and says blank means it', () => {
        const wrapper = mountField();

        expect(
            wrapper.find('#payment-received-amount').attributes('placeholder'),
        ).toBe('6,60,000.00');
        expect(wrapper.text()).toContain("invoice's rate, ₹6,60,000.00");
    });

    it('binds in minor units with v-model', async () => {
        const wrapper = mountField();

        await wrapper.find('#payment-received-amount').setValue('664400');

        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([
            66_440_000,
        ]);
        expect(
            (
                wrapper.find('#payment-received-amount')
                    .element as HTMLInputElement
            ).value,
        ).toBe('664400');
    });

    it('emits null, not zero, for a blank field', async () => {
        const wrapper = mountField({ modelValue: 66_440_000 });

        await wrapper.find('#payment-received-amount').setValue('');

        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([null]);
    });

    it('shows the rate it realises and the gain against the issue-date rate as it is typed', async () => {
        const wrapper = mountField();

        await wrapper.find('#payment-received-amount').setValue('664400');

        const rate = wrapper.get('[data-testid="received-amount-rate"]');
        expect(rate.text()).toContain('1 USD = ₹83.05');

        const gain = wrapper.get('[data-testid="received-amount-difference"]');
        expect(gain.text()).toBe('Exchange gain: ₹4,400.00 more than at issue');
        expect(gain.classes()).toContain('text-success');
    });

    it('labels a loss as one, in the destructive colour', async () => {
        const wrapper = mountField();

        // ₹6,58,800.00: 82.35 against 82.50.
        await wrapper.find('#payment-received-amount').setValue('658800');

        const loss = wrapper.get('[data-testid="received-amount-difference"]');
        expect(wrapper.text()).toContain('1 USD = ₹82.35');
        expect(loss.text()).toBe('Exchange loss: ₹1,200.00 less than at issue');
        expect(loss.classes()).toContain('text-destructive');
    });

    it('says so when it is exactly the issue-date value', async () => {
        const wrapper = mountField();

        await wrapper.find('#payment-received-amount').setValue('660000');

        expect(wrapper.text()).toContain('The same as at issue.');
        expect(
            wrapper.find('[data-testid="received-amount-difference"]').exists(),
        ).toBe(false);
    });

    it('follows the cash when it changes', async () => {
        const wrapper = mountField({ modelValue: 24_930_000, amount: 300_000 });

        expect(wrapper.text()).toContain('1 USD = ₹83.10');

        await wrapper.setProps({ amount: 500_000, modelValue: 41_500_000 });

        expect(wrapper.text()).toContain('1 USD = ₹83.00');
    });

    it('shows the rate it realises but no gain or loss on the 1.0 placeholder rate', async () => {
        const wrapper = mountField({ invoice: usdInvoice('1.000000') });

        await wrapper.find('#payment-received-amount').setValue('664400');

        expect(wrapper.text()).toContain('1 USD = ₹83.05');
        expect(
            wrapper.find('[data-testid="received-amount-difference"]').exists(),
        ).toBe(false);
        expect(wrapper.text()).not.toContain('The same as at issue');
    });

    it('suggests no value, and promises none, when the invoice has no real issue-date rate', () => {
        const wrapper = mountField({ invoice: usdInvoice('1.000000') });

        expect(
            wrapper.find('#payment-received-amount').attributes('placeholder'),
        ).toBeUndefined();
        expect(wrapper.text()).toContain('What your bank actually credited.');
        expect(wrapper.text()).not.toContain("invoice's rate");
        expect(wrapper.text()).not.toContain('₹8,000.00');
    });

    it("shows the server's error beside the field", () => {
        const wrapper = mountField({
            error: 'The amount received in INR is too large.',
        });

        expect(wrapper.text()).toContain(
            'The amount received in INR is too large.',
        );
        expect(wrapper.find('.text-destructive').exists()).toBe(true);
    });
});
