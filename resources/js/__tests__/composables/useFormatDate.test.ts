import { describe, it, expect } from 'vitest';
import {
    formatDate,
    formatDateTime,
    useFormatDate,
} from '@/composables/useFormatDate';

describe('formatDate', () => {
    it('formats a valid date string to DD Mon YYYY', () => {
        const result = formatDate('2026-03-15');
        expect(result).toMatch(/15.*Mar.*2026/);
    });

    it('returns dash for null', () => {
        expect(formatDate(null)).toBe('-');
    });

    it('returns dash for undefined', () => {
        expect(formatDate(undefined)).toBe('-');
    });

    it('returns dash for empty string', () => {
        expect(formatDate('')).toBe('-');
    });

    it('handles ISO datetime strings', () => {
        const result = formatDate('2026-01-05T10:30:00.000000Z');
        expect(result).toMatch(/05.*Jan.*2026/);
    });

    it('handles date-only strings', () => {
        const result = formatDate('2025-12-25');
        expect(result).toMatch(/25.*Dec.*2025/);
    });
});

describe('formatDateTime', () => {
    it('gives the day and the minute', () => {
        expect(formatDateTime('2026-12-11T09:30:00.000000Z')).toMatch(
            /Dec 2026, \d{2}:\d{2}/,
        );
    });

    it('writes the day the way formatDate does', () => {
        expect(formatDateTime('2026-12-11T09:30:00.000000Z')).toContain(
            formatDate('2026-12-11T09:30:00.000000Z'),
        );
    });

    it('gives nothing, not a dash, for nothing or for something that is not a date', () => {
        expect(formatDateTime(null)).toBe('');
        expect(formatDateTime(undefined)).toBe('');
        expect(formatDateTime('')).toBe('');
        expect(formatDateTime('not a date')).toBe('');
    });
});

describe('useFormatDate', () => {
    it('returns formatDate function', () => {
        const { formatDate: fn } = useFormatDate();
        expect(typeof fn).toBe('function');
    });
});
