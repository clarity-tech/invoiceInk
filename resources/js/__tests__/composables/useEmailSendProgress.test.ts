import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick, ref } from 'vue';

type CheckOptions = {
    onSuccess?: (answer: { sending: boolean }) => void;
    onNetworkError?: () => boolean;
};

const { checks, reload } = vi.hoisted(() => ({
    /** Each status check waits here until the test answers it. */
    checks: [] as { url: string; options: CheckOptions }[],
    reload: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    router: { reload },
    useHttp: () => ({
        get: (url: string, options: CheckOptions) => {
            checks.push({ url, options });

            return Promise.resolve();
        },
    }),
}));

import {
    SEND_CHECK_INTERVAL_MS,
    SEND_FAST_CHECKS_FOR_MS,
    SEND_SLOW_CHECK_INTERVAL_MS,
    useEmailSendProgress,
} from '@/composables/useEmailSendProgress';

function setUp(initiallySending: boolean) {
    const sending = ref(initiallySending);
    const onSettled = vi.fn();
    let progress!: ReturnType<typeof useEmailSendProgress>;

    const wrapper = mount(
        defineComponent({
            setup() {
                progress = useEmailSendProgress({
                    invoiceId: 7,
                    sending,
                    reload: ['invoice', 'emailSending'],
                    onSettled,
                });

                return () => null;
            },
        }),
    );

    return { sending, onSettled, progress, wrapper };
}

beforeEach(() => {
    vi.useFakeTimers();
    checks.length = 0;
    reload.mockReset();
});

afterEach(() => {
    vi.useRealTimers();
});

describe('useEmailSendProgress', () => {
    it('asks nothing while no send is in progress', () => {
        setUp(false);

        vi.advanceTimersByTime(SEND_FAST_CHECKS_FOR_MS);

        expect(checks).toHaveLength(0);
    });

    it('asks every few seconds, then reloads once the send settles', () => {
        const { onSettled, progress } = setUp(true);

        vi.advanceTimersByTime(SEND_CHECK_INTERVAL_MS);
        expect(checks[0].url).toBe('/invoices/7/email-status');

        checks[0].options.onSuccess?.({ sending: true });
        vi.advanceTimersByTime(SEND_CHECK_INTERVAL_MS);
        expect(checks).toHaveLength(2);

        checks[1].options.onSuccess?.({ sending: false });

        expect(reload).toHaveBeenCalledWith(
            expect.objectContaining({ only: ['invoice', 'emailSending'] }),
        );

        // Both wait for the reloaded props, so the page never shows a moment
        // with neither the send nor its outcome.
        expect(progress.sending.value).toBe(true);
        expect(onSettled).not.toHaveBeenCalled();
        reload.mock.calls[0][0].onSuccess();
        reload.mock.calls[0][0].onFinish();
        expect(onSettled).toHaveBeenCalledTimes(1);
        expect(progress.sending.value).toBe(false);

        vi.advanceTimersByTime(SEND_SLOW_CHECK_INTERVAL_MS);
        expect(checks).toHaveLength(2);
    });

    it('slows down after the first minute, and says so', () => {
        const { progress } = setUp(true);

        let elapsed = 0;

        while (elapsed < SEND_FAST_CHECKS_FOR_MS) {
            vi.advanceTimersByTime(SEND_CHECK_INTERVAL_MS);
            elapsed += SEND_CHECK_INTERVAL_MS;
            checks.at(-1)!.options.onSuccess?.({ sending: true });
        }

        const asked = checks.length;

        expect(progress.slow.value).toBe(true);

        vi.advanceTimersByTime(SEND_CHECK_INTERVAL_MS);
        expect(checks).toHaveLength(asked);

        vi.advanceTimersByTime(
            SEND_SLOW_CHECK_INTERVAL_MS - SEND_CHECK_INTERVAL_MS,
        );
        expect(checks).toHaveLength(asked + 1);
    });

    it('asks again after a failed check', () => {
        setUp(true);

        vi.advanceTimersByTime(SEND_CHECK_INTERVAL_MS);
        checks[0].options.onNetworkError?.();
        vi.advanceTimersByTime(SEND_CHECK_INTERVAL_MS);

        expect(checks).toHaveLength(2);
    });

    it('starts following a send that arrives later as a prop', async () => {
        const { sending, progress } = setUp(false);

        sending.value = true;
        await nextTick();
        vi.advanceTimersByTime(SEND_CHECK_INTERVAL_MS);

        expect(progress.sending.value).toBe(true);
        expect(checks).toHaveLength(1);
    });

    it('stops asking when the page goes away', () => {
        const { wrapper } = setUp(true);

        wrapper.unmount();
        vi.advanceTimersByTime(SEND_CHECK_INTERVAL_MS);

        expect(checks).toHaveLength(0);
    });
});
