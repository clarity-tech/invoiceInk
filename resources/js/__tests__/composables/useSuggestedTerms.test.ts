import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick, reactive, ref } from 'vue';

type GetOptions = { onSuccess?: (answer: SuggestedTerms) => void };

/** Each lookup waits here until the test answers it. */
let pending: { url: string; options: GetOptions }[] = [];

vi.mock('@inertiajs/vue3', () => ({
    useHttp: () => ({
        get: (url: string, options: GetOptions) => {
            pending.push({ url, options });

            return Promise.resolve();
        },
    }),
}));

import {
    useSuggestedTerms,
    type SuggestedTerms,
} from '@/composables/useSuggestedTerms';

function setUp(
    options: {
        terms?: string;
        from?: string | null;
        enabled?: boolean;
        type?: 'invoice' | 'estimate';
    } = {},
) {
    const form = reactive({ terms: options.terms ?? 'Net 30.' });
    const customerId = ref<number | null>(null);
    let suggested!: ReturnType<typeof useSuggestedTerms>;

    mount(
        defineComponent({
            setup() {
                suggested = useSuggestedTerms(form, {
                    type: options.type ?? 'invoice',
                    enabled: options.enabled ?? true,
                    selectedCustomerId: customerId,
                    initialFrom: options.from ?? null,
                });

                return () => null;
            },
        }),
    );

    async function pick(id: number | null) {
        customerId.value = id;
        await nextTick();
    }

    return { form, pick, hint: () => suggested.hint.value };
}

function answer(index: number, terms: string, from: string | null) {
    pending[index].options.onSuccess?.({ terms, terms_from: from });
}

beforeEach(() => {
    pending = [];
});

describe('useSuggestedTerms', () => {
    it("fills in the picked customer's terms, and says where they came from", async () => {
        const { form, pick, hint } = setUp({ type: 'estimate' });

        expect(hint()).toBe(
            'Your default terms, set under Organization settings › Terms.',
        );

        await pick(7);
        expect(pending[0].url).toBe('/customers/7/terms?type=estimate');

        answer(0, 'Valid for 15 days.', 'EST-26004');
        expect(form.terms).toBe('Valid for 15 days.');
        expect(hint()).toBe('Taken from EST-26004.');
    });

    it('keeps terms the person has edited, whoever they pick', async () => {
        const { form, pick, hint } = setUp();

        form.terms = 'Our own wording.';
        await pick(7);

        expect(pending).toHaveLength(0);
        expect(form.terms).toBe('Our own wording.');
        expect(hint()).toBeUndefined();
    });

    it('drops an answer that arrives after the person started typing', async () => {
        const { form, pick } = setUp();

        await pick(7);
        form.terms = 'Typed while waiting.';
        answer(0, 'Due on receipt.', 'INV-26009');

        expect(form.terms).toBe('Typed while waiting.');
    });

    it('drops a slower answer for a customer since changed', async () => {
        const { form, pick, hint } = setUp();

        await pick(7);
        await pick(9);
        answer(1, 'Due in 15 days.', 'INV-26011');
        answer(0, 'Due on receipt.', 'INV-26009');

        expect(form.terms).toBe('Due in 15 days.');
        expect(hint()).toBe('Taken from INV-26011.');
    });

    it('follows each customer picked while the terms stay untouched', async () => {
        const { form, pick, hint } = setUp();

        await pick(7);
        answer(0, 'Due on receipt.', 'INV-26009');
        await pick(9);
        answer(1, '', null);

        expect(form.terms).toBe('');
        expect(hint()).toBeUndefined();
    });

    it('leaves a saved document alone', async () => {
        const { form, pick, hint } = setUp({ enabled: false });

        await pick(7);

        expect(pending).toHaveLength(0);
        expect(form.terms).toBe('Net 30.');
        expect(hint()).toBeUndefined();
    });
});
