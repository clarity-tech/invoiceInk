import { describe, expect, it } from 'vitest';
import { relativeTime } from '@/composables/useRelativeTime';

const NOW = new Date('2026-12-12T12:00:00.000Z').getTime();

function ago(ms: number): string {
    return new Date(NOW - ms).toISOString();
}

const MINUTE = 60 * 1000;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;

describe('relativeTime', () => {
    it.each([
        [0, 'just now'],
        [59 * 1000, 'just now'],
        [MINUTE, '1 minute ago'],
        [5 * MINUTE, '5 minutes ago'],
        [59 * MINUTE + 59 * 1000, '59 minutes ago'],
        [HOUR, '1 hour ago'],
        [23 * HOUR + 59 * MINUTE, '23 hours ago'],
        [DAY, 'yesterday'],
        [3 * DAY, '3 days ago'],
        [7 * DAY, 'last week'],
        [21 * DAY, '3 weeks ago'],
        [30 * DAY, 'last month'],
        [95 * DAY, '3 months ago'],
        [365 * DAY, 'last year'],
        [800 * DAY, '2 years ago'],
    ])('reads %d ms as %s', (elapsed, expected) => {
        expect(relativeTime(ago(elapsed), NOW)).toBe(expected);
    });

    it('reads a time ahead of this clock as just now', () => {
        expect(relativeTime(ago(-10 * MINUTE), NOW)).toBe('just now');
    });

    it('reads nothing, or something that is not a date, as nothing', () => {
        expect(relativeTime(null, NOW)).toBe('');
        expect(relativeTime(undefined, NOW)).toBe('');
        expect(relativeTime('', NOW)).toBe('');
        expect(relativeTime('not a date', NOW)).toBe('');
    });
});
