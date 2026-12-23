import { flushPromises, mount } from '@vue/test-utils';
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { reactive } from 'vue';
import type { PaymentSuggestion } from '@/types';
import { makeInvoice } from '../../helpers';

const mockPost = vi.fn();
let mockErrors: Record<string, string> = {};
let lastHttp: Record<string, unknown> = {};

vi.mock('@inertiajs/vue3', () => ({
    useHttp: (initial: Record<string, unknown>) => {
        lastHttp = reactive({
            ...initial,
            errors: mockErrors,
            processing: false,
            post: mockPost,
        });

        return lastHttp;
    },
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
}));

vi.mock('@/actions/App/Http/Controllers/PaymentSuggestionController', () => ({
    store: { url: (id: number) => `/invoices/${id}/payment-suggestion` },
}));

import PaymentFromDocument from '@/Components/Invoice/PaymentFromDocument.vue';

const invoice = makeInvoice({ id: 5, currency: 'INR' });

function suggestion(
    overrides: Partial<PaymentSuggestion> = {},
): PaymentSuggestion {
    return {
        payment: {
            amount: 11800000,
            tds_amount: 0,
            tds_section: null,
            payment_date: '2026-12-05',
            payment_method: 'bank_transfer',
            reference: 'UTR9001',
            notes: 'NEFT-NORTHWIND-INV 26001',
        },
        reason: 'The document names INV-26001.',
        warnings: [],
        also: [],
        read: 1,
        source: 'statement.pdf',
        ...overrides,
    };
}

/** What the server answers, handed to onSuccess as useHttp does. */
function answer(response: PaymentSuggestion) {
    mockPost.mockImplementation((_url, options) => {
        options.onSuccess({ suggestion: response });

        return Promise.resolve();
    });
}

async function mountOpen() {
    const wrapper = mount(PaymentFromDocument, { props: { invoice } });
    await wrapper.find('button[aria-controls]').trigger('click');

    return wrapper;
}

function readButton(wrapper: ReturnType<typeof mount>) {
    return wrapper.findAll('button').find((b) => b.text().includes('Read'))!;
}

describe('PaymentFromDocument', () => {
    beforeEach(() => {
        mockErrors = {};
        mockPost.mockReset();
    });

    it('is closed until asked for, and says what happens to the file', async () => {
        const wrapper = mount(PaymentFromDocument, { props: { invoice } });

        expect(wrapper.find('textarea').exists()).toBe(false);
        expect(
            wrapper.find('button[aria-controls]').attributes('aria-expanded'),
        ).toBe('false');

        await wrapper.find('button[aria-controls]').trigger('click');

        expect(wrapper.find('textarea').exists()).toBe(true);
        expect(wrapper.text()).toContain('sent to the AI service');
        expect(wrapper.text()).toContain(
            'nothing is recorded until you press Record Payment',
        );
    });

    it('cannot read until there is a message or a file', async () => {
        const wrapper = await mountOpen();

        expect(readButton(wrapper).attributes('disabled')).toBeDefined();

        await wrapper.find('textarea').setValue('Received 1,18,000 from Acme');

        expect(readButton(wrapper).attributes('disabled')).toBeUndefined();
    });

    it('asks the invoice endpoint and hands the payment to the form', async () => {
        answer(suggestion());
        const wrapper = await mountOpen();

        await wrapper.find('textarea').setValue('Received 1,18,000 from Acme');
        await readButton(wrapper).trigger('click');
        await flushPromises();

        expect(mockPost).toHaveBeenCalledWith(
            '/invoices/5/payment-suggestion',
            expect.any(Object),
        );
        expect(lastHttp.text).toBe('Received 1,18,000 from Acme');
        expect(wrapper.emitted('apply')).toEqual([[suggestion().payment]]);
        expect(wrapper.text()).toContain('Filled in from statement.pdf.');
        expect(wrapper.text()).toContain('The document names INV-26001.');
    });

    it('shows what to check, and the other invoices the document pays', async () => {
        answer(
            suggestion({
                warnings: ['A payment with the reference UTR9001 is recorded.'],
                also: [
                    {
                        invoice_id: 6,
                        invoice_number: 'INV-26002',
                        amount: 4000000,
                        currency: 'INR',
                        url: '/invoices/6',
                        reason: 'The document names it.',
                    },
                ],
            }),
        );
        const wrapper = await mountOpen();

        await wrapper.find('textarea').setValue('Paid');
        await readButton(wrapper).trigger('click');
        await flushPromises();

        expect(
            wrapper.find('[data-testid="payment-suggestion-warnings"]').text(),
        ).toContain('UTR9001');

        const also = wrapper.find('[data-testid="payment-suggestion-also"]');
        expect(also.find('a').attributes('href')).toBe('/invoices/6');
        expect(also.text()).toContain('INV-26002');
        expect(also.text()).toContain('40,000.00');
    });

    it('leaves the form alone when nothing in the document fits the invoice', async () => {
        answer(
            suggestion({
                payment: null,
                reason: null,
                read: 3,
                warnings: ["None of the document's 3 payments matches."],
            }),
        );
        const wrapper = await mountOpen();

        await wrapper.find('textarea').setValue('Paid');
        await readButton(wrapper).trigger('click');
        await flushPromises();

        expect(wrapper.emitted('apply')).toBeUndefined();
        expect(wrapper.text()).toContain('Nothing in statement.pdf fits');
        expect(wrapper.text()).toContain('3 payments were read');
    });

    it('shows a refusal from the server', async () => {
        mockErrors = {
            suggestion: 'You have read a lot of payment documents.',
        };
        const wrapper = await mountOpen();

        expect(wrapper.find('[role="alert"]').text()).toBe(
            'You have read a lot of payment documents.',
        );
    });

    it('says so when the request fails outright', async () => {
        mockPost.mockImplementation((_url, options) => {
            options.onHttpException();

            return Promise.reject(new Error('Server error'));
        });
        const wrapper = await mountOpen();

        await wrapper.find('textarea').setValue('Paid');
        await readButton(wrapper).trigger('click');
        await flushPromises();

        expect(wrapper.find('[role="alert"]').text()).toContain(
            'could not be read just now',
        );
    });
});
