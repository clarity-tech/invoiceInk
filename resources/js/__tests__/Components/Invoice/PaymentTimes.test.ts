import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import PaymentTimes from '@/Components/Invoice/PaymentTimes.vue';

function mountTimes(createdAt: string, updatedAt: string = createdAt) {
    return mount(PaymentTimes, {
        props: { payment: { created_at: createdAt, updated_at: updatedAt } },
    });
}

describe('PaymentTimes', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-12T12:00:00.000Z'));
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('says when a payment was recorded, and only that if it was never changed', () => {
        const wrapper = mountTimes('2026-12-09T12:00:00.000000Z');

        expect(wrapper.text()).toBe('Recorded 3 days ago');
    });

    it('adds when it was last edited once it was', () => {
        const wrapper = mountTimes(
            '2026-12-09T12:00:00.000000Z',
            '2026-12-12T10:00:00.000000Z',
        );

        const lines = wrapper.findAll('span');

        expect(lines[0].text()).toBe('Recorded 3 days ago');
        expect(lines[1].text()).toBe('Edited 2 hours ago');
    });

    it('does not call a fraction of a second an edit, but a whole second is one', () => {
        const created = '2026-12-09T12:00:00.000000Z';

        expect(mountTimes(created, '2026-12-09T12:00:00.400000Z').text()).toBe(
            'Recorded 3 days ago',
        );
        expect(
            mountTimes(created, '2026-12-09T12:00:01.000000Z').text(),
        ).toContain('Edited');
    });

    it('keeps the exact moments in the tooltips', () => {
        const wrapper = mountTimes(
            '2026-12-09T12:00:00.000000Z',
            '2026-12-12T10:00:00.000000Z',
        );

        const times = wrapper.findAll('time');

        expect(times[0].attributes('datetime')).toBe(
            '2026-12-09T12:00:00.000000Z',
        );
        expect(times[0].attributes('title')).toMatch(/Dec 2026, \d{2}:\d{2}/);
        expect(times[1].attributes('title')).toMatch(/Dec 2026, \d{2}:\d{2}/);
    });

    it('moves on while the page stays open', async () => {
        const wrapper = mountTimes('2026-12-12T11:58:30.000000Z');

        expect(wrapper.text()).toBe('Recorded 1 minute ago');

        await vi.advanceTimersByTimeAsync(60 * 1000);

        expect(wrapper.text()).toBe('Recorded 2 minutes ago');

        wrapper.unmount();
    });
});
