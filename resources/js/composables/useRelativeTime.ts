import { onBeforeUnmount, onMounted, ref, type Ref } from 'vue';

/**
 * How long ago something happened, in the words a person would use: "just
 * now", "5 minutes ago", "yesterday", "3 weeks ago".
 *
 * Intl does the wording, so "yesterday" and "last week" come out right and the
 * plural is never ours to get wrong. The count is rounded down: 59 minutes is
 * "59 minutes ago", never "60 minutes ago".
 */

const SECOND = 1000;
const MINUTE = 60 * SECOND;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;

/** Largest first; a month is 30 days and a year 365, which is close enough to read. */
const UNITS: Array<[Intl.RelativeTimeFormatUnit, number]> = [
    ['year', 365 * DAY],
    ['month', 30 * DAY],
    ['week', 7 * DAY],
    ['day', DAY],
    ['hour', HOUR],
    ['minute', MINUTE],
];

const words = new Intl.RelativeTimeFormat('en-IN', { numeric: 'auto' });

/**
 * `iso` against `now` (epoch milliseconds). Under a minute reads "just now",
 * since counting seconds says nothing a person could use. So does a time in
 * the future: it is a browser clock a little behind the server's, not
 * something that has not happened yet. Nothing, or something that is not a
 * date, reads as nothing.
 */
export function relativeTime(
    iso: string | null | undefined,
    now: number,
): string {
    const then = iso ? new Date(iso).getTime() : NaN;

    if (Number.isNaN(then)) {
        return '';
    }

    const elapsed = now - then;

    for (const [unit, size] of UNITS) {
        if (elapsed >= size) {
            return words.format(-Math.floor(elapsed / size), unit);
        }
    }

    // Smaller than the smallest unit, or negative.
    return 'just now';
}

/**
 * A clock for one time on the page, so what it says does not go stale while
 * the page stays open: "just now" turns into "2 minutes ago" without a reload.
 *
 * Each time keeps its own, created as it appears, rather than all of them
 * sharing one: a shared clock sits still while nothing is on screen, so the
 * next time to appear would paint with an old "now" before the first tick.
 * A page has a handful of times, so a handful of timers.
 */
export function useNow(): Ref<number> {
    const now = ref(Date.now());
    let timer: ReturnType<typeof setInterval> | undefined;

    onMounted(() => {
        timer = setInterval(() => {
            now.value = Date.now();
        }, 30 * SECOND);
    });

    onBeforeUnmount(() => {
        clearInterval(timer);
    });

    return now;
}
