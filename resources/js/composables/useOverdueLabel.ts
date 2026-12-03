import type { Invoice } from '@/types';

/**
 * How late a document is, in the plainest form, or that today is its due date.
 * "Overdue" is not a status — it is derived from `due_at` — so a document
 * months late reads as plainly "Sent" unless the page says otherwise itself.
 *
 * Shared by the listing, the detail page and the customer reminder lists so
 * they cannot phrase it differently.
 *
 * A document is overdue from the day after its due date, so the server never
 * reports nought days late. On the due date itself it sends `is_due_today`
 * instead, and this reads "Due today" — it used to read "Overdue today", in
 * red, from 05:30 in India on the day the payment was still on time.
 */
export function overdueLabel(
    invoice: Pick<Invoice, 'days_overdue' | 'is_due_today'>,
): string {
    const days = invoice.days_overdue ?? 0;

    if (days >= 1) {
        return days === 1 ? 'Overdue by 1 day' : `Overdue by ${days} days`;
    }

    return invoice.is_due_today ? 'Due today' : '';
}
