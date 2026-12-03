import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import StatementAction from '@/Pages/Customers/Partials/StatementAction.vue';
import type { Currency, CustomerStatementOptions } from '@/types';

function options(currencies: Currency[] = ['INR']): CustomerStatementOptions {
    return {
        currencies,
        periods: {
            this_year: { from: '2026-04-01', to: '2026-12-04' },
            last_year: { from: '2025-04-01', to: '2026-03-31' },
        },
    };
}

async function openDialog(currencies?: Currency[]) {
    const wrapper = mount(StatementAction, {
        props: { customerId: 42, options: options(currencies) },
        attachTo: document.body,
    });

    await wrapper.find('button').trigger('click');

    return wrapper;
}

function downloadHref(wrapper: Awaited<ReturnType<typeof openDialog>>) {
    return wrapper.find('a[download]').attributes('href');
}

describe('StatementAction', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('opens on the financial year to date, in the customer’s own currency', async () => {
        const wrapper = await openDialog();

        expect(wrapper.text()).toContain('Statement of account');
        expect(
            (wrapper.find('input[name="from"]').element as HTMLInputElement)
                .value,
        ).toBe('2026-04-01');
        expect(
            (wrapper.find('input[name="to"]').element as HTMLInputElement)
                .value,
        ).toBe('2026-12-04');
        expect(downloadHref(wrapper)).toBe(
            '/customers/42/statement?from=2026-04-01&to=2026-12-04&currency=INR',
        );
    });

    it('switches to last financial year in one click', async () => {
        const wrapper = await openDialog();

        const lastYear = wrapper
            .findAll('button')
            .find((b) => b.text() === 'Last financial year')!;
        await lastYear.trigger('click');

        expect(lastYear.attributes('aria-pressed')).toBe('true');
        expect(downloadHref(wrapper)).toBe(
            '/customers/42/statement?from=2025-04-01&to=2026-03-31&currency=INR',
        );
    });

    it('asks for the currency only when the customer was billed in several', async () => {
        expect((await openDialog()).find('select').exists()).toBe(false);

        const wrapper = await openDialog(['INR', 'USD']);
        await wrapper.find('select').setValue('USD');

        expect(downloadHref(wrapper)).toContain('currency=USD');
    });

    it('will not download a period that ends before it starts', async () => {
        const wrapper = await openDialog();

        await wrapper.find('input[name="to"]').setValue('2026-03-01');

        expect(wrapper.text()).toContain(
            'The end date must be on or after the start date.',
        );
        expect(wrapper.find('a[download]').exists()).toBe(false);
        expect(
            wrapper
                .findAll('button')
                .find((b) => b.text() === 'Download PDF')
                ?.attributes('disabled'),
        ).toBeDefined();
    });
});
