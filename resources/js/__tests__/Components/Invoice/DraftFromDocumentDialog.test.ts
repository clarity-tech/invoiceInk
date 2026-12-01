import { flushPromises, mount } from '@vue/test-utils';
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { reactive } from 'vue';

const mockPost = vi.fn();
const mockGet = vi.fn();
let mockErrors: Record<string, string> = {};
let lastForm: Record<string, unknown> = {};
let failLookups = false;

const CUSTOMERS_URL = '/invoices/draft/customers';
const documentsUrl = (id: number) =>
    `/invoices/draft/customers/${id}/documents`;

const responses: Record<string, unknown> = {
    [CUSTOMERS_URL]: {
        customers: [
            { id: 7, name: 'Northwind Traders', currency: 'INR' },
            { id: 9, name: 'Globex Corporation', currency: 'USD' },
        ],
    },
    [documentsUrl(7)]: {
        documents: [
            {
                id: 41,
                type: 'invoice',
                invoice_number: 'INV-26012',
                subject: null,
                issued_at: '2026-09-30',
                total: 9440000,
                currency: 'INR',
            },
        ],
    },
    [documentsUrl(9)]: { documents: [] },
};

type GetOptions = {
    onSuccess?: (response: unknown) => void;
    onHttpException?: () => boolean | void;
};

vi.mock('@inertiajs/vue3', () => ({
    useForm: (initial: Record<string, unknown>) => {
        lastForm = reactive({
            ...initial,
            errors: mockErrors,
            processing: false,
            post: mockPost,
        });

        return lastForm;
    },
    useHttp: () =>
        reactive({
            processing: false,
            get: (url: string, options: GetOptions = {}) => {
                mockGet(url);

                if (failLookups) {
                    options.onHttpException?.();

                    return Promise.reject(new Error('Server error'));
                }

                options.onSuccess?.(responses[url]);

                return Promise.resolve(responses[url]);
            },
        }),
}));

vi.mock('@/actions/App/Http/Controllers/InvoiceDraftContextController', () => ({
    customers: { url: () => CUSTOMERS_URL },
    documents: { url: (id: number) => documentsUrl(id) },
}));

import DraftFromDocumentDialog from '@/Components/Invoice/DraftFromDocumentDialog.vue';

function draftButton(wrapper: ReturnType<typeof mount>) {
    return wrapper
        .findAll('button')
        .find((button) => button.text().includes('Draft invoice'))!;
}

function optionTexts(wrapper: ReturnType<typeof mount>, selector: string) {
    return wrapper
        .find(selector)
        .findAll('option')
        .map((option) => option.text());
}

function selectedText(wrapper: ReturnType<typeof mount>, selector: string) {
    const select = wrapper.find(selector).element as HTMLSelectElement;

    return select.options[select.selectedIndex]?.text.trim();
}

describe('DraftFromDocumentDialog', () => {
    beforeEach(() => {
        mockErrors = {};
        failLookups = false;
        vi.clearAllMocks();
    });

    it('drafts only once there is something to read', async () => {
        const wrapper = mount(DraftFromDocumentDialog, {
            props: { show: true },
        });

        expect(draftButton(wrapper).attributes('disabled')).toBeDefined();

        await wrapper
            .find('#draft-text')
            .setValue('Invoice Acme for 40 hours at ₹2,000.');

        expect(draftButton(wrapper).attributes('disabled')).toBeUndefined();
    });

    it('sends the document as form data and stays open on an error', async () => {
        const wrapper = mount(DraftFromDocumentDialog, {
            props: { show: true },
        });

        await wrapper.find('#draft-text').setValue('Invoice Acme.');
        await draftButton(wrapper).trigger('click');

        expect(mockPost).toHaveBeenCalledWith(
            '/invoices/draft',
            expect.objectContaining({
                forceFormData: true,
                preserveState: 'errors',
            }),
        );
        expect(lastForm.customer_id).toBeNull();
        expect(lastForm.template_invoice_id).toBeNull();
    });

    it('drafts an estimate when opened from the estimate form', () => {
        const wrapper = mount(DraftFromDocumentDialog, {
            props: { show: true, type: 'estimate' },
        });

        expect(wrapper.text()).toContain('AI fills in the estimate');
        expect(wrapper.text()).toContain(
            'Nothing is saved until you save the estimate.',
        );
        expect(wrapper.text()).toContain('Draft estimate');
    });

    it('shows why a draft failed', () => {
        mockErrors = { draft: 'The document could not be read just now.' };

        const wrapper = mount(DraftFromDocumentDialog, {
            props: { show: true },
        });

        expect(wrapper.find('[role="alert"]').text()).toBe(
            'The document could not be read just now.',
        );
    });

    it('loads the customers only once the dialog opens', async () => {
        const wrapper = mount(DraftFromDocumentDialog, {
            props: { show: false },
        });

        expect(mockGet).not.toHaveBeenCalled();

        await wrapper.setProps({ show: true });

        expect(mockGet).toHaveBeenCalledWith(CUSTOMERS_URL);
        expect(optionTexts(wrapper, '#draft-customer')).toEqual([
            'Work it out from the document',
            'Northwind Traders',
            'Globex Corporation',
        ]);
        expect(
            (wrapper.find('#draft-template').element as HTMLSelectElement)
                .disabled,
        ).toBe(true);
    });

    it("offers the chosen customer's documents to start from, and sends both", async () => {
        const wrapper = mount(DraftFromDocumentDialog, {
            props: { show: true },
        });

        await wrapper.find('#draft-customer').setValue('7');
        await flushPromises();

        expect(mockGet).toHaveBeenCalledWith(documentsUrl(7));
        expect(wrapper.text()).toContain(
            "AI sees this customer's recent documents and may reuse their rates",
        );
        const [none, document] = optionTexts(wrapper, '#draft-template');
        expect(none).toBe('Nothing, just their history');
        // The month's abbreviation varies with the ICU data: Sep or Sept.
        expect(document).toMatch(/^INV-26012 · 30 Sept? 2026 · ₹94,400\.00$/);

        await wrapper.find('#draft-template').setValue('41');

        expect(wrapper.text()).toContain(
            'AI starts from INV-26012 and changes only what you describe.',
        );
        expect(wrapper.find('#draft-text').attributes('placeholder')).toContain(
            'Same as INV-26012, but 25 hours',
        );

        await wrapper.find('#draft-text').setValue('Same, but 25 hours.');
        await draftButton(wrapper).trigger('click');

        expect(mockPost).toHaveBeenCalled();
        expect(lastForm.customer_id).toBe(7);
        expect(lastForm.template_invoice_id).toBe(41);
    });

    it('forgets the document when the customer changes', async () => {
        const wrapper = mount(DraftFromDocumentDialog, {
            props: { show: true },
        });

        await wrapper.find('#draft-customer').setValue('7');
        await wrapper.find('#draft-template').setValue('41');
        await wrapper.find('#draft-customer').setValue('9');

        expect(lastForm.customer_id).toBe(9);
        expect(lastForm.template_invoice_id).toBeNull();
        expect(optionTexts(wrapper, '#draft-template')).toEqual([
            'No earlier documents',
        ]);
    });

    it("opens with a shortcut's customer and document already chosen", async () => {
        const wrapper = mount(DraftFromDocumentDialog, {
            props: {
                show: true,
                customer: { id: 7, name: 'Northwind Traders' },
                template: { id: 12, invoice_number: 'INV-25001' },
            },
        });
        await flushPromises();

        expect(mockGet).toHaveBeenCalledWith(documentsUrl(7));
        expect(selectedText(wrapper, '#draft-customer')).toBe(
            'Northwind Traders',
        );
        // Older than the latest documents, and offered all the same.
        expect(selectedText(wrapper, '#draft-template')).toBe('INV-25001');
        expect(lastForm.customer_id).toBe(7);
        expect(lastForm.template_invoice_id).toBe(12);
    });

    it('shows a validation error about the customer or document', () => {
        mockErrors = {
            template_invoice_id:
                'INV-25001 is in INR, but Northwind Traders is now billed in USD.',
        };

        const wrapper = mount(DraftFromDocumentDialog, {
            props: { show: true },
        });

        expect(wrapper.find('[role="alert"]').text()).toContain(
            'is now billed in USD',
        );
    });

    it('still drafts without a customer when the lists cannot load', async () => {
        failLookups = true;

        const wrapper = mount(DraftFromDocumentDialog, {
            props: { show: true },
        });
        await flushPromises();

        expect(wrapper.find('[data-testid="draft-context-hint"]').text()).toBe(
            'Customers and their documents could not be loaded just now. You can still draft without them.',
        );

        await wrapper.find('#draft-text').setValue('Invoice Acme.');

        expect(draftButton(wrapper).attributes('disabled')).toBeUndefined();
    });
});
