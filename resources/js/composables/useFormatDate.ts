/** How the app writes a day: "11 Dec 2026". */
const DAY: Intl.DateTimeFormatOptions = {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
};

/**
 * Format a date string for display in Indian locale (DD Mon YYYY).
 */
export function formatDate(dateStr: string | null | undefined): string {
    if (!dateStr) {
        return '-';
    }

    return new Date(dateStr).toLocaleDateString('en-IN', DAY);
}

/**
 * Built once rather than per call: the payment Activity card prints it for
 * every line and again in each line's tooltip, and a fresh formatter costs
 * about twenty-five times a reused one.
 */
const dateTime = new Intl.DateTimeFormat('en-IN', {
    ...DAY,
    hour: '2-digit',
    minute: '2-digit',
});

/**
 * The exact moment, for a tooltip or an audit line: "11 Dec 2026, 09:30 am".
 * Nothing, or something that is not a date, gives an empty string rather than
 * a dash, so a caller can leave out what would sit beside it.
 */
export function formatDateTime(dateStr: string | null | undefined): string {
    const date = dateStr ? new Date(dateStr) : null;

    if (!date || Number.isNaN(date.getTime())) {
        return '';
    }

    return dateTime.format(date);
}

export function useFormatDate() {
    return { formatDate };
}
