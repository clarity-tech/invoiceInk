import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import PaymentActivity from '@/Components/Invoice/PaymentActivity.vue';
import type { PaymentActivityEntry } from '@/types';

function entry(
    overrides: Partial<PaymentActivityEntry> = {},
): PaymentActivityEntry {
    return {
        id: 1,
        event: 'edited',
        actor_name: 'Priya Nair',
        description:
            'Priya Nair edited a payment: Amount ₹500.00 → ₹700.00, Reference TXN-1 → TXN-2',
        created_at: '2026-12-11T09:30:00.000000Z',
        ...overrides,
    };
}

describe('PaymentActivity', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-11T11:30:00.000000Z'));
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('renders nothing until there is an entry', () => {
        const wrapper = mount(PaymentActivity, { props: { entries: [] } });

        expect(wrapper.find('[data-testid="payment-activity"]').exists()).toBe(
            false,
        );
        expect(wrapper.text()).not.toContain('Activity');
    });

    it('lists each entry as the line the server wrote, in the order given', () => {
        const wrapper = mount(PaymentActivity, {
            props: {
                entries: [
                    entry({ id: 3 }),
                    entry({
                        id: 2,
                        event: 'deleted',
                        description:
                            'System deleted a payment: Amount ₹100.00, Payment date 1 Dec 2026',
                    }),
                    entry({
                        id: 1,
                        event: 'recorded',
                        description:
                            'Arjun Mehta recorded a payment: Amount ₹500.00',
                    }),
                ],
            },
        });

        const lines = wrapper.findAll('li');

        expect(wrapper.text()).toContain('Activity');
        expect(lines).toHaveLength(3);
        expect(lines[0].text()).toContain(
            'Priya Nair edited a payment: Amount ₹500.00 → ₹700.00, Reference TXN-1 → TXN-2',
        );
        expect(lines[1].text()).toContain('System deleted a payment');
        expect(lines[2].text()).toContain('Arjun Mehta recorded a payment');
    });

    it('gives each entry a machine-readable time', () => {
        const wrapper = mount(PaymentActivity, {
            props: { entries: [entry()] },
        });

        expect(wrapper.find('time').attributes('datetime')).toBe(
            '2026-12-11T09:30:00.000000Z',
        );
    });

    it('says how long ago it happened, and keeps the exact moment on the line', () => {
        const wrapper = mount(PaymentActivity, {
            props: { entries: [entry()] },
        });

        expect(wrapper.find('time').text()).toBe('2 hours ago');
        expect(wrapper.find('li').text()).toMatch(/Dec 2026, \d{2}:\d{2}/);
    });

    it('shows markup typed into a reference as text, never as elements', () => {
        const hostile = '<img src=x onerror=alert(1)><b>bold</b>';
        const wrapper = mount(PaymentActivity, {
            props: {
                entries: [
                    entry({
                        description: `Priya Nair recorded a payment: Reference ${hostile}`,
                    }),
                ],
            },
        });

        expect(wrapper.find('img').exists()).toBe(false);
        expect(wrapper.find('b').exists()).toBe(false);
        expect(wrapper.find('li').text()).toContain(hostile);
    });

    it('copes with an entry that has no time', () => {
        const wrapper = mount(PaymentActivity, {
            props: { entries: [entry({ created_at: null })] },
        });

        expect(wrapper.find('time').attributes('datetime')).toBeUndefined();
        expect(wrapper.find('time').text()).toBe('');
        expect(wrapper.find('li').text()).toContain('Priya Nair edited');
        expect(wrapper.find('li').text()).not.toContain('·');
    });
});
