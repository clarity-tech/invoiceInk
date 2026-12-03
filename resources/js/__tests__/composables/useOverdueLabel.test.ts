import { describe, it, expect } from 'vitest';
import { overdueLabel } from '@/composables/useOverdueLabel';

describe('overdueLabel', () => {
    it('counts the days a document is late', () => {
        expect(overdueLabel({ days_overdue: 87 })).toBe('Overdue by 87 days');
    });

    it('says day rather than days at one', () => {
        expect(overdueLabel({ days_overdue: 1 })).toBe('Overdue by 1 day');
    });

    // On its due date a document is not late yet. This used to read "Overdue
    // today", in red, from 05:30 in India on the day the payment was due.
    it('says due today on the due date, not overdue', () => {
        expect(overdueLabel({ days_overdue: null, is_due_today: true })).toBe(
            'Due today',
        );
    });

    it('never calls nought days late overdue', () => {
        expect(overdueLabel({ days_overdue: 0, is_due_today: true })).toBe(
            'Due today',
        );
        expect(overdueLabel({ days_overdue: 0 })).not.toMatch(/overdue/i);
    });

    it('says nothing for a document neither late nor due today', () => {
        expect(overdueLabel({ days_overdue: null, is_due_today: false })).toBe(
            '',
        );
        expect(overdueLabel({})).toBe('');
    });

    it('lets lateness win over a stale due-today flag', () => {
        expect(overdueLabel({ days_overdue: 2, is_due_today: true })).toBe(
            'Overdue by 2 days',
        );
    });
});
