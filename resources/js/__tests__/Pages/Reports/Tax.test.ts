import { mount } from '@vue/test-utils';
import { describe, it, expect, vi, beforeEach } from 'vitest';

const { mockRouterGet } = vi.hoisted(() => ({ mockRouterGet: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    router: { get: mockRouterGet },
    usePage: () => ({ props: { errors: {} } }),
}));

vi.mock('@/Layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot name="header" /><slot /></div>' },
}));

import Tax from '@/Pages/Reports/Tax.vue';

const inr = {
    currency: 'INR' as const,
    invoiceCount: 2,
    taxable: 2000000,
    tax: 360000,
    components: [{ label: 'CGST @ (9%)', amount: 180000 }],
    tcs: 0,
    tdsOnInvoices: 0,
    tdsWithheld: 100000,
};

function page(overrides = {}) {
    return mount(Tax, {
        props: {
            period: 'last_month',
            periods: [
                { value: 'last_month', label: 'Last month' },
                { value: 'this_quarter', label: 'This quarter' },
                { value: 'custom', label: 'Custom range' },
            ],
            from: '2026-11-01',
            to: '2026-11-30',
            totals: [inr],
            counts: { sales: 2, items: 3, payments: 0 },
            ...overrides,
        },
    });
}

beforeEach(() => mockRouterGet.mockClear());

describe('Tax report', () => {
    it('lists the totals of each currency and leaves out the lines that are nil', () => {
        const text = page().get('section[aria-label="INR totals"]').text();

        expect(text).toContain('2 invoices');
        expect(text).toContain('₹20,000.00');
        expect(text).toContain('CGST @ (9%)');
        expect(text).toContain('TDS withheld on payments');
        expect(text).not.toContain('TCS added');
        expect(text).not.toContain('TDS expected');
    });

    it('lists the GST split in the order a return does', () => {
        const components = ['IGST @ (18%)', 'SGST @ (9%)', 'CGST @ (9%)'].map(
            (label) => ({ label, amount: 100 }),
        );

        const text = page({ totals: [{ ...inr, components }] }).text();

        expect(text.indexOf('CGST')).toBeLessThan(text.indexOf('SGST'));
        expect(text.indexOf('SGST')).toBeLessThan(text.indexOf('IGST'));
    });

    it('says so when there is nothing in the period', () => {
        expect(page({ totals: [] }).text()).toContain(
            'Nothing was billed or withheld in this period.',
        );
    });

    it('downloads the period on screen, and nothing where a file would be empty', () => {
        const wrapper = page();

        expect(
            wrapper.get('[data-file="sales"] a').attributes('href'),
        ).toContain('/reports/tax/sales?period=last_month');
        expect(wrapper.find('[data-file="payments"] a').exists()).toBe(false);
        expect(
            wrapper.get('[data-file="payments"] button').attributes('disabled'),
        ).toBeDefined();
    });

    it('carries a custom range into the download links', () => {
        const href = page({ period: 'custom' })
            .get('[data-file="items"] a')
            .attributes('href');

        expect(href).toContain('period=custom');
        expect(href).toContain('from=2026-11-01');
        expect(href).toContain('to=2026-11-30');
    });

    it('asks for another period as soon as it is picked', async () => {
        await page().get('select[name="period"]').setValue('this_quarter');

        expect(mockRouterGet).toHaveBeenCalledOnce();
        expect(mockRouterGet.mock.calls[0][0]).toBe(
            '/reports/tax?period=this_quarter',
        );
    });

    it('waits for both dates of a custom range', async () => {
        const wrapper = page();

        await wrapper.get('select[name="period"]').setValue('custom');
        expect(mockRouterGet).not.toHaveBeenCalled();

        await wrapper.get('input[name="from"]').setValue('2026-10-01');
        await wrapper.get('form').trigger('submit');

        expect(mockRouterGet.mock.calls[0][0]).toBe(
            '/reports/tax?period=custom&from=2026-10-01&to=2026-11-30',
        );
    });
});
