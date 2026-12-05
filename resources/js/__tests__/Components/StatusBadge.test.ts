import { mount } from '@vue/test-utils';
import { describe, it, expect } from 'vitest';
import StatusBadge from '@/Components/StatusBadge.vue';

const statuses = [
    'draft',
    'sent',
    'accepted',
    'partially_paid',
    'paid',
    'void',
] as const;
const expectedLabels: Record<string, string> = {
    draft: 'Draft',
    sent: 'Sent',
    accepted: 'Accepted',
    partially_paid: 'Partially Paid',
    paid: 'Paid',
    void: 'Void',
};

describe('StatusBadge', () => {
    for (const status of statuses) {
        it(`renders "${expectedLabels[status]}" for status "${status}"`, () => {
            const wrapper = mount(StatusBadge, { props: { status } });
            expect(wrapper.text()).toBe(expectedLabels[status]);
        });
    }

    it('applies green classes for paid status', () => {
        const wrapper = mount(StatusBadge, { props: { status: 'paid' } });
        expect(wrapper.find('span').classes()).toContain('bg-success-soft');
    });

    it('gives no status the brand tint that links and the Invoice badge use', () => {
        for (const status of statuses) {
            const classes = mount(StatusBadge, { props: { status } })
                .find('span')
                .classes();
            expect(classes, status).not.toContain('bg-primary-soft');
        }
    });

    it('gives every status a colour of its own', () => {
        const backgrounds = statuses.map((status) =>
            mount(StatusBadge, { props: { status } })
                .find('span')
                .classes()
                .find((c) => c.startsWith('bg-')),
        );
        expect(new Set(backgrounds).size).toBe(statuses.length);
    });

    it('strikes through a void document, so it differs from a draft without colour', () => {
        const voided = mount(StatusBadge, { props: { status: 'void' } });
        const draft = mount(StatusBadge, { props: { status: 'draft' } });

        expect(voided.find('span').classes()).toContain('line-through');
        expect(draft.find('span').classes()).not.toContain('line-through');
    });
});
