import { useHttp } from '@inertiajs/vue3';
import { computed, ref, toValue, watch, type MaybeRefOrGetter } from 'vue';
import { show as customerTerms } from '@/actions/App/Http/Controllers/CustomerTermsController';

export interface SuggestedTerms {
    terms: string;
    /** The document they were taken from; null for the saved default. */
    terms_from: string | null;
}

export interface SuggestedTermsOptions {
    type: 'invoice' | 'estimate';
    /** Only a new document follows its customer; a saved one keeps its terms. */
    enabled: boolean;
    selectedCustomerId: MaybeRefOrGetter<number | null>;
    initialFrom?: string | null;
}

/**
 * Keeps a new document's terms in step with the customer picked: the terms
 * last used with them, otherwise the organization's default. Only while the
 * field still holds what was filled in for the person; once they edit it,
 * their text stays whoever they pick.
 *
 * The watcher is not immediate, so terms the page opened with (a saved
 * default, a duplicate's, a draft's) stay until the customer changes.
 */
export function useSuggestedTerms(
    form: { terms: string },
    options: SuggestedTermsOptions,
) {
    if (!options.enabled) {
        return { hint: computed<string | undefined>(() => undefined) };
    }

    const filledIn = ref(form.terms);
    const from = ref(options.initialFrom ?? null);
    const lookup = useHttp<Record<string, never>, SuggestedTerms>({});

    const untouched = computed(() => form.terms === filledIn.value);

    watch(
        () => toValue(options.selectedCustomerId),
        (customerId) => {
            if (!customerId || !untouched.value) {
                return;
            }

            lookup
                .get(
                    customerTerms.url(customerId, {
                        query: { type: options.type },
                    }),
                    {
                        onSuccess: (suggested) => {
                            // A slower answer for a customer since changed, or
                            // one arriving after the person started typing, is
                            // dropped.
                            if (
                                toValue(options.selectedCustomerId) !==
                                    customerId ||
                                !untouched.value
                            ) {
                                return;
                            }

                            form.terms = suggested.terms;
                            filledIn.value = suggested.terms;
                            from.value = suggested.terms_from;
                        },
                        // Without an answer the terms stay as they are.
                        onHttpException: () => false,
                        onNetworkError: () => false,
                    },
                )
                .catch(() => {});
        },
    );

    /** Where the terms came from, while they are still the filled-in ones. */
    const hint = computed<string | undefined>(() => {
        if (!untouched.value || form.terms === '') {
            return undefined;
        }

        return from.value
            ? `Taken from ${from.value}.`
            : 'Your default terms, set under Organization settings › Terms.';
    });

    return { hint };
}
