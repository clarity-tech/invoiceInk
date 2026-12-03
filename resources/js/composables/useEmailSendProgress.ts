import { router, useHttp } from '@inertiajs/vue3';
import {
    onBeforeUnmount,
    readonly,
    ref,
    toValue,
    watch,
    type MaybeRefOrGetter,
} from 'vue';
import { show as emailStatus } from '@/actions/App/Http/Controllers/InvoiceEmailStatusController';

/** How often to ask while a send would normally still be settling. */
export const SEND_CHECK_INTERVAL_MS = 3000;

/** How long to ask that often; a send settles well inside this when warm. */
export const SEND_FAST_CHECKS_FOR_MS = 60_000;

/** How often to ask after that, while a slow start or a retry plays out. */
export const SEND_SLOW_CHECK_INTERVAL_MS = 10_000;

export interface EmailSendProgressOptions {
    invoiceId: MaybeRefOrGetter<number>;
    /** The page's `emailSending` prop: the server's word, never a guess. */
    sending: MaybeRefOrGetter<boolean>;
    /** Props to reload once the send settles; include `emailSending`. */
    reload: string[];
    /** Called after that reload, with the settled props in place. */
    onSettled?: () => void;
}

/**
 * Follows an email the worker is still sending. The send is queued, so the
 * request that started it returns before anything has gone out. While the
 * server says one is in progress this asks InvoiceEmailStatusController (one
 * query a check), and reloads the page's props once when it settles.
 *
 * It stops on its own: the server stops counting a send as in progress after
 * EmailDelivery::IN_PROGRESS_MINUTES. A hidden tab skips its checks.
 */
export function useEmailSendProgress(options: EmailSendProgressOptions) {
    const sending = ref(toValue(options.sending));
    /** Past the first minute, so the page can say it is taking a while. */
    const slow = ref(false);
    const status = useHttp<Record<string, never>, { sending: boolean }>({});

    let timer: ReturnType<typeof setTimeout> | undefined;
    let startedAt = 0;

    function schedule() {
        clearTimeout(timer);
        slow.value = Date.now() - startedAt >= SEND_FAST_CHECKS_FOR_MS;
        timer = setTimeout(
            check,
            slow.value ? SEND_SLOW_CHECK_INTERVAL_MS : SEND_CHECK_INTERVAL_MS,
        );
    }

    function check() {
        if (document.hidden) {
            schedule();

            return;
        }

        status
            .get(emailStatus.url(toValue(options.invoiceId)), {
                onSuccess: (answer) => {
                    if (answer.sending) {
                        schedule();

                        return;
                    }

                    router.reload({
                        only: options.reload,
                        onSuccess: () => options.onSettled?.(),
                        // Held until the outcome has arrived, so the page goes
                        // straight from sending to it, with no blank between.
                        onFinish: () => (sending.value = false),
                    });
                },
                // A failed check is asked again; the send itself is unaffected.
                onHttpException: () => {
                    schedule();

                    return false;
                },
                onNetworkError: () => {
                    schedule();

                    return false;
                },
            })
            .catch(() => {});
    }

    // A later send on the same page arrives as a fresh prop.
    watch(
        () => toValue(options.sending),
        (isSending) => (sending.value = isSending),
    );

    watch(
        sending,
        (isSending) => {
            clearTimeout(timer);
            slow.value = false;

            if (isSending) {
                startedAt = Date.now();
                schedule();
            }
        },
        { immediate: true },
    );

    onBeforeUnmount(() => clearTimeout(timer));

    return { sending: readonly(sending), slow: readonly(slow) };
}
