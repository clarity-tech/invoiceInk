import { flushPromises, mount } from '@vue/test-utils';
import { describe, it, expect, vi, beforeEach } from 'vitest';
import {
    makeCustomer,
    makeLocation,
    makeTaxOption,
    makeNumberingSeries,
    makeInvoice,
} from '../../helpers';

const { mockPost, mockPut, mockRouterGet, formRef } = vi.hoisted(() => ({
    // The payload the component would submit. `transform` is a no-op in this
    // mock, so the form object itself is the only place to read it from.
    formRef: { current: null as Record<string, unknown> | null },
    mockPost: vi.fn(),
    mockPut: vi.fn(),
    mockRouterGet: vi.fn(),
}));

let formProcessing = false;
let formErrors: Record<string, string> = {};

vi.mock('@inertiajs/vue3', () => {
    const { reactive } = require('vue');
    return {
        useHttp: () => ({ get: () => Promise.resolve() }),
        useForm: (initial: Record<string, unknown>) => {
            // Reactive so that `watch(() => form.field)` fires and v-model bindings
            // re-render when the component mutates a field (mirrors the real
            // useForm, whose returned object is reactive).
            const data = reactive({ ...initial });
            const form = new Proxy(data, {
                get(target, prop) {
                    if (prop === 'post') return mockPost;
                    if (prop === 'put') return mockPut;
                    if (prop === 'delete') return vi.fn();
                    if (prop === 'errors') return formErrors;
                    if (prop === 'hasErrors') {
                        return Object.keys(formErrors).length > 0;
                    }
                    if (prop === 'processing') return formProcessing;
                    if (prop === 'reset') return vi.fn();
                    if (prop === 'clearErrors') return vi.fn();
                    if (prop === 'transform') return vi.fn().mockReturnThis();
                    return target[prop as string];
                },
                set(target, prop, value) {
                    target[prop as string] = value;
                    return true;
                },
            });

            formRef.current = form as unknown as Record<string, unknown>;

            return form;
        },
        Head: { template: '<div />' },
        Link: { template: '<a :href="href"><slot /></a>', props: ['href'] },
        router: {
            get: mockRouterGet,
            post: vi.fn(),
            delete: vi.fn(),
            visit: vi.fn(),
            put: vi.fn(),
        },
        usePage: () => ({
            props: {
                auth: {
                    user: {
                        id: 1,
                        name: 'Test',
                        email: 'test@test.test',
                        profile_photo_url: '',
                        two_factor_enabled: false,
                    },
                    currentTeam: {
                        id: 1,
                        name: 'Team',
                        company_name: 'Co',
                        currency: 'INR',
                    },
                },
                flash: {
                    success: 'Invoice updated successfully.',
                    error: null,
                    message: null,
                },
            },
        }),
    };
});

vi.mock('@/composables/useFormatMoney', () => ({
    formatMoney: (amount: number, currency: string) =>
        `${currency} ${(amount / 100).toFixed(2)}`,
    // The figure without its symbol, for the columns that name the currency
    // once beside their total rather than on every line.
    formatAmount: (amount: number) => (amount / 100).toFixed(2),
    currencySymbol: (currency: string) => currency,
    useFormatMoney: () => ({
        formatMoney: (amount: number, currency: string) =>
            `${currency} ${(amount / 100).toFixed(2)}`,
        formatAmount: (amount: number) => (amount / 100).toFixed(2),
        currencySymbol: (currency: string) => currency,
    }),
}));

vi.mock('@/composables/useInvoiceCalculator', () => ({
    useInvoiceCalculator: (items: {
        value: Array<{
            quantity: number;
            unit_price: number;
            tax_rate: number;
        }>;
    }) => {
        const { computed } = require('vue');
        return {
            totals: computed(() => {
                let subtotal = 0;
                let tax = 0;
                for (const item of items.value) {
                    const line = Math.round(item.quantity * item.unit_price);
                    subtotal += line;
                    tax += Math.round((line * item.tax_rate) / 10000);
                }
                return { subtotal, tax, total: subtotal + tax };
            }),
        };
    },
}));

import InvoiceForm from '@/Components/Invoice/InvoiceForm.vue';

const orgLocation = makeLocation({
    id: 10,
    name: 'Head Office',
    city: 'Mumbai',
});
const custLocation = makeLocation({
    id: 20,
    name: 'Client Office',
    city: 'Delhi',
    locatable_type: 'App\\Models\\Customer',
    locatable_id: 1,
});
const custLocation2 = makeLocation({
    id: 21,
    name: 'Branch Office',
    city: 'Bangalore',
    locatable_type: 'App\\Models\\Customer',
    locatable_id: 1,
});
const customer = makeCustomer({
    id: 1,
    name: 'ACME Corp',
    currency: 'INR',
    primary_location_id: 20,
    primary_location: custLocation,
    locations: [custLocation, custLocation2],
});
const customer2 = makeCustomer({
    id: 2,
    name: 'Globex Inc',
    currency: 'USD',
    primary_location_id: null,
    primary_location: null as any,
    locations: [],
});

const defaultProps = () => ({
    mode: 'create' as const,
    type: 'invoice' as const,
    customers: [customer, customer2],
    organizationLocations: [orgLocation],
    taxOptions: [makeTaxOption()],
    numberingSeries: [makeNumberingSeries()],
    statusOptions: {
        draft: 'Draft',
        sent: 'Sent',
        paid: 'Paid',
        overdue: 'Overdue',
    },
    taxLabels: { IN: 'GSTIN', US: 'EIN' },
    defaults: {
        organization_id: 1,
        organization_location_id: 10,
        invoice_numbering_series_id: 1,
        issued_at: '2026-03-01',
        due_at: '2026-03-31',
        currency: 'INR',
    },
});

/** The composer loads on first use (useLazyDialog); wait for it to arrive. */
async function settleLazyDialogs() {
    await vi.dynamicImportSettled();
    await flushPromises();
}

function mountComponent(propsOverride = {}) {
    return mount(InvoiceForm, {
        props: { ...defaultProps(), ...propsOverride },
        global: {
            stubs: {
                // The Status field teleports to a slot the page header owns.
                // Stubbing Teleport renders it in place, so these tests keep
                // asserting on the field rather than on where it lands --
                // Pages/Invoices/Edit.test.ts covers the landing.
                teleport: true,
                ItemRow: {
                    template:
                        '<tr data-testid="item-row"><td>Item Row Stub</td><td><button data-testid="row-remove-btn" @click="$emit(\'remove\')">x</button></td></tr>',
                    props: [
                        'item',
                        'index',
                        'currency',
                        'taxOptions',
                        'canRemove',
                        'errors',
                    ],
                    emits: ['update', 'remove'],
                },
                EmailModal: {
                    template:
                        '<div data-testid="email-modal" :data-show="String(show)" />',
                    props: ['show'],
                },
                ConfirmationModal: {
                    template:
                        '<div v-if="show" data-testid="confirm-modal"><button data-testid="confirm-btn" @click="$emit(\'confirm\')">Confirm</button><button data-testid="cancel-btn" @click="$emit(\'cancel\')">Cancel</button></div>',
                    props: [
                        'show',
                        'title',
                        'message',
                        'confirmLabel',
                        'destructive',
                    ],
                    emits: ['confirm', 'cancel'],
                },
            },
        },
    });
}

describe('Invoice/InvoiceForm', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        formProcessing = false;
        formErrors = {};
    });

    const selectCustomer = async (
        wrapper: ReturnType<typeof mountComponent>,
        name: string,
    ) => {
        const select = wrapper
            .findAll('select')
            .find((s) => s.findAll('option').some((o) => o.text() === name))!;
        const option = select.findAll('option').find((o) => o.text() === name)!;

        await select.setValue(option.element.value);
    };

    describe('customer without a location', () => {
        // Regression: the billing and shipping blocks -- and with them the
        // `customer_location_id` error -- are hidden when the customer has no
        // location, so saving failed silently with nothing on screen.
        it('warns when the selected customer has no billing address', async () => {
            const wrapper = mountComponent();

            await selectCustomer(wrapper, 'Globex Inc');

            expect(wrapper.text()).toContain('no billing address yet');
            expect(wrapper.html()).toContain('href="/customers/2"');
        });

        it('does not warn when the customer has a location', async () => {
            const wrapper = mountComponent();

            await selectCustomer(wrapper, 'ACME Corp');

            expect(wrapper.text()).not.toContain('no billing address yet');
        });

        it('summarises validation errors that have no visible field', () => {
            formErrors = {
                customer_location_id:
                    'The customer location id field is required.',
            };

            const wrapper = mountComponent();

            expect(wrapper.text()).toContain('could not be');
            expect(wrapper.text()).toContain(
                'The customer location id field is required.',
            );
        });

        it('shows no error summary when the form is clean', () => {
            const wrapper = mountComponent();
            expect(wrapper.text()).not.toContain('could not be');
        });
    });

    describe('stored exchange rate display', () => {
        // The rate drives every converted figure in reporting and is otherwise
        // invisible -- not on the form, the public view or the PDF -- so a
        // wrong total could not be explained without a database query.
        //
        // Currency follows the selected customer, so a foreign-currency
        // document means the USD customer (id 2); the organization is INR.

        const foreignInvoice = (overrides = {}) =>
            makeInvoice({
                id: 1,
                customer_id: 2,
                currency: 'USD',
                exchange_rate: 88.4312,
                issued_at: '2026-03-01',
                ...overrides,
            });

        const dateInput = (wrapper: ReturnType<typeof mountComponent>) =>
            wrapper.findAll('input[type="date"]')[0];

        it('shows the saved rate when editing a foreign-currency document', () => {
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: foreignInvoice(),
            });

            expect(wrapper.text()).toContain('Saved rate');
            expect(wrapper.text()).toContain('1 USD =');
            expect(wrapper.text()).toContain('88.4312');
            expect(wrapper.text()).toContain('INR');
        });

        it('stays hidden when the document is already in the organization currency', () => {
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: makeInvoice({
                    id: 1,
                    customer_id: 1,
                    currency: 'INR',
                    exchange_rate: 1,
                }),
            });

            expect(wrapper.text()).not.toContain('Saved rate');
            expect(wrapper.text()).not.toContain('recalculated');
        });

        it('stays hidden while creating, where no rate exists yet', () => {
            // The rate is resolved server-side at save, so there is nothing
            // truthful to show on a new document.
            const wrapper = mountComponent({ mode: 'create' });

            expect(wrapper.text()).not.toContain('Saved rate');
        });

        it('trims trailing precision rather than printing 88.400000', () => {
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: foreignInvoice({ exchange_rate: 88.4 }),
            });

            expect(wrapper.text()).toContain('88.4');
            expect(wrapper.text()).not.toContain('88.400000');
        });

        // The server re-resolves the rate whenever the issue date or the
        // currency moves, so continuing to show the saved one would promise a
        // number that is about to be replaced.
        it('swaps the rate for a notice once the issue date changes', async () => {
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: foreignInvoice(),
            });

            expect(wrapper.text()).toContain('Saved rate');

            await dateInput(wrapper).setValue('2026-04-15');

            expect(wrapper.text()).not.toContain('Saved rate');
            expect(wrapper.text()).toContain(
                'Exchange rate will be recalculated on save',
            );
        });

        it('restores the rate when the issue date is changed back', async () => {
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: foreignInvoice(),
            });

            await dateInput(wrapper).setValue('2026-04-15');
            await dateInput(wrapper).setValue('2026-03-01');

            expect(wrapper.text()).toContain('Saved rate');
            expect(wrapper.text()).not.toContain('recalculated');
        });

        // Dashboard aggregates run through Invoice::invoices(), so an
        // estimate's rate never reaches reporting -- claiming otherwise in the
        // tooltip would be false on every estimate.
        it('explains the rate in terms of reporting on an invoice', () => {
            const wrapper = mountComponent({
                mode: 'edit',
                type: 'invoice',
                invoice: foreignInvoice(),
            });

            const hint = wrapper.find('p[title]');

            expect(hint.attributes('title')).toContain('reporting');
        });

        it('explains the rate in terms of conversion on an estimate', () => {
            const wrapper = mountComponent({
                mode: 'edit',
                type: 'estimate',
                invoice: foreignInvoice({ type: 'estimate' }),
            });

            const hint = wrapper.find('p[title]');

            expect(hint.attributes('title')).toContain(
                'carried over to the invoice',
            );
            expect(hint.attributes('title')).not.toContain('reporting');
        });

        it('swaps the rate for a notice when the customer currency no longer matches', () => {
            // The USD customer is selected while the document was saved in AED
            // -- the state left behind by switching customer.
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: foreignInvoice({ currency: 'AED' }),
            });

            expect(wrapper.text()).not.toContain('Saved rate');
            expect(wrapper.text()).toContain(
                'Exchange rate will be recalculated on save',
            );
        });
    });

    describe('subject placement', () => {
        // Subject used to be its own card between Line Items and Customer Notes.
        // It belongs with the other document metadata, so it now sits in the
        // Invoice Details card alongside Order Number.
        const detailsCard = (wrapper: ReturnType<typeof mountComponent>) =>
            wrapper
                // Card renders `rounded-xl`; the hand-rolled section wrapper
                // this replaced was `rounded-lg`. What is being asserted is
                // unchanged -- only how the card is located.
                .findAll('div.rounded-xl')
                .find((d) => d.text().includes('Invoice Details'))!;

        it('renders the subject input inside the Invoice Details card', () => {
            const wrapper = mountComponent();
            const card = detailsCard(wrapper);

            expect(card).toBeTruthy();
            expect(card.html()).toContain(
                'placeholder="e.g. Development work for April"',
            );
            // Sanity: it is the same card that holds the other metadata.
            expect(card.text()).toContain('Order Number');
        });

        it('has no subject input outside that card', () => {
            const wrapper = mountComponent();
            const card = detailsCard(wrapper);

            const allSubjectInputs = wrapper.findAll(
                'input[placeholder="e.g. Development work for April"]',
            );
            const insideCard = card.findAll(
                'input[placeholder="e.g. Development work for April"]',
            );

            expect(allSubjectInputs).toHaveLength(1);
            expect(insideCard).toHaveLength(1);
        });

        it('still binds and still surfaces its validation error', () => {
            formErrors = { subject: 'The subject field is required.' };
            const wrapper = mountComponent();

            expect(detailsCard(wrapper).text()).toContain(
                'The subject field is required.',
            );
        });
    });

    describe('create mode - invoice', () => {
        it('renders with mode=create and type=invoice', () => {
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Save & Send');
            expect(wrapper.text()).not.toContain('View public');
        });

        it('shows cancel button', () => {
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Cancel');
        });

        it('offers Save and Save & Send actions', () => {
            const wrapper = mountComponent();
            const labels = wrapper.findAll('button').map((b) => b.text());
            expect(labels).toContain('Save');
            expect(labels).toContain('Save & Send');
        });

        it('does not show edit-only buttons (View public, Download PDF)', () => {
            const wrapper = mountComponent();
            expect(wrapper.text()).not.toContain('View public');
            expect(wrapper.text()).not.toContain('Download PDF');
        });

        it('posts with send=1 when Save & Send is clicked in create mode', async () => {
            const wrapper = mountComponent();
            const btn = wrapper
                .findAll('button')
                .find((b) => b.text() === 'Save & Send');
            await btn!.trigger('click');
            expect(mockPost).toHaveBeenCalledWith(
                '/invoices?send=1',
                expect.objectContaining({ preserveScroll: true }),
            );
        });

        it('posts without the send flag on a plain Save', async () => {
            const wrapper = mountComponent();
            await wrapper.find('form').trigger('submit');
            expect(mockPost).toHaveBeenCalledWith(
                '/invoices',
                expect.objectContaining({ preserveScroll: true }),
            );
        });
    });

    describe('create mode - estimate', () => {
        it('renders with mode=create and type=estimate', () => {
            const wrapper = mountComponent({ type: 'estimate' });
            expect(wrapper.text()).toContain('Save & Send');
        });

        it('submit button says "Save"', () => {
            const wrapper = mountComponent({ type: 'estimate' });
            const submitBtn = wrapper.find('button[type="submit"]');
            expect(submitBtn.text()).toBe('Save');
        });
    });

    describe('edit mode', () => {
        const editInvoice = makeInvoice({
            id: 42,
            ulid: 'abc123',
            customer_id: 1,
            organization_id: 1,
            status: 'sent',
            issued_at: '2026-03-01',
            due_at: '2026-03-31',
            notes: 'Some notes',
            items: [
                {
                    id: 1,
                    invoice_id: 42,
                    description: 'Consulting',
                    sac_code: '9983',
                    quantity: 2,
                    unit_price: 50000,
                    tax_rate: 1800,
                    created_at: '',
                    updated_at: '',
                },
            ],
            organization_location: orgLocation,
            customer_location: custLocation,
            customer_shipping_location: custLocation,
        });

        it('renders in edit mode with invoice data', () => {
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: editInvoice,
            });
            expect(wrapper.text()).toContain('Save');
        });

        // A second send while the first is still on its way would reach the
        // customer twice, and the button looked idle while it was.
        it('holds Save & Send, spinning, while an email is still being sent', () => {
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: editInvoice,
                emailSending: true,
            });
            const button = wrapper
                .findAll('button')
                .find((b) => b.text() === 'Sending…');

            expect(button).toBeDefined();
            expect(button!.attributes('disabled')).toBeDefined();
            expect(button!.attributes('aria-busy')).toBe('true');
            // Saving other edits stays open.
            expect(
                wrapper.get('button[type="submit"]').attributes('disabled'),
            ).toBeUndefined();
        });

        // View public and Download PDF used to sit in a bare row above the
        // first card, inside this component. They open the document rather
        // than changing it, so they moved to the page header; Edit.vue owns
        // them now and Pages/Invoices/Edit.test.ts asserts they render there.
        it('shows Save & Send, and leaves the document actions to the page', () => {
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: editInvoice,
            });
            expect(wrapper.text()).toContain('Save & Send');
            expect(wrapper.text()).not.toContain('View public');
            expect(wrapper.text()).not.toContain('Download PDF');
            expect(wrapper.text()).not.toContain('Send Email');
        });

        it('submit button says "Save"', () => {
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: editInvoice,
            });
            const submitBtn = wrapper.find('button[type="submit"]');
            expect(submitBtn.text()).toBe('Save');
        });

        it('calls form.put on submit in edit mode', async () => {
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: editInvoice,
            });
            await wrapper.find('form').trigger('submit');
            expect(mockPut).toHaveBeenCalledWith(
                '/invoices/42',
                expect.any(Object),
            );
        });

        it('opens the email composer after a successful Save & Send', async () => {
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: editInvoice,
            });

            // The composer starts closed.
            expect(
                wrapper
                    .find('[data-testid="email-modal"][data-show="true"]')
                    .exists(),
            ).toBe(false);

            const btn = wrapper
                .findAll('button')
                .find((b) => b.text() === 'Save & Send');
            await btn!.trigger('click');

            expect(mockPut).toHaveBeenCalledWith(
                '/invoices/42',
                expect.any(Object),
            );

            // Simulate the server confirming the save; the composer then opens.
            const options = mockPut.mock.calls.at(-1)![1] as {
                onSuccess: () => void;
            };
            options.onSuccess();
            await settleLazyDialogs();

            expect(
                wrapper
                    .find('[data-testid="email-modal"]')
                    .attributes('data-show'),
            ).toBe('true');
        });

        it('does not open the composer on a plain Save', async () => {
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: editInvoice,
            });

            await wrapper.find('form').trigger('submit');

            const options = mockPut.mock.calls.at(-1)![1] as {
                onSuccess: () => void;
            };
            options.onSuccess();
            await settleLazyDialogs();

            expect(
                wrapper
                    .find('[data-testid="email-modal"][data-show="true"]')
                    .exists(),
            ).toBe(false);
        });

        it('pre-fills item rows from invoice data', () => {
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: editInvoice,
            });
            const rows = wrapper.findAll('[data-testid="item-row"]');
            expect(rows.length).toBe(1);
        });
    });

    describe('customer dropdown', () => {
        it('renders all customers', () => {
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('ACME Corp');
            expect(wrapper.text()).toContain('Globex Inc');
        });

        it('shows "Select customer" placeholder', () => {
            const wrapper = mountComponent();
            const options = wrapper.findAll('option');
            expect(options.some((o) => o.text() === 'Select customer')).toBe(
                true,
            );
        });

        it('shows billing/shipping address sections when customer is pre-selected in edit mode', () => {
            const invoice = makeInvoice({
                id: 1,
                customer_id: 1,
                organization_location: orgLocation,
                customer_location: custLocation,
                customer_shipping_location: custLocation,
            });
            const wrapper = mountComponent({ mode: 'edit', invoice });
            expect(wrapper.text()).toContain('Billing Address');
            expect(wrapper.text()).toContain('Shipping Address');
        });

        it('shows customer location options when customer is pre-selected in edit mode', () => {
            const invoice = makeInvoice({
                id: 1,
                customer_id: 1,
                organization_location: orgLocation,
                customer_location: custLocation,
                customer_shipping_location: custLocation,
            });
            const wrapper = mountComponent({ mode: 'edit', invoice });
            expect(wrapper.text()).toContain('Client Office - Delhi');
            expect(wrapper.text()).toContain('Branch Office - Bangalore');
        });
    });

    describe('same as billing address', () => {
        // Selects that list the customer's locations (billing + shipping share
        // the same option list). Used to tell whether the shipping dropdown is
        // rendered alongside the billing one.
        const customerLocationSelects = (
            wrapper: ReturnType<typeof mountComponent>,
        ) =>
            wrapper
                .findAll('select')
                .filter((select) =>
                    select
                        .findAll('option')
                        .some((option) =>
                            option.text().includes('Client Office - Delhi'),
                        ),
                );

        it('checks the box and hides the shipping dropdown when shipping matches billing', () => {
            const invoice = makeInvoice({
                id: 1,
                customer_id: 1,
                organization_location: orgLocation,
                customer_location: custLocation,
                customer_shipping_location: custLocation,
            });
            const wrapper = mountComponent({ mode: 'edit', invoice });

            const checkbox = wrapper.find('input[type="checkbox"]');
            expect(checkbox.exists()).toBe(true);
            expect((checkbox.element as HTMLInputElement).checked).toBe(true);
            expect(wrapper.text()).toContain(
                'Shipping address is the same as the billing address.',
            );
            // Only the billing dropdown remains; shipping one is hidden.
            expect(customerLocationSelects(wrapper).length).toBe(1);
        });

        it('unchecks the box and shows the shipping dropdown when shipping differs from billing', () => {
            const invoice = makeInvoice({
                id: 1,
                customer_id: 1,
                organization_location: orgLocation,
                customer_location: custLocation,
                customer_shipping_location: custLocation2,
            });
            const wrapper = mountComponent({ mode: 'edit', invoice });

            const checkbox = wrapper.find('input[type="checkbox"]');
            expect((checkbox.element as HTMLInputElement).checked).toBe(false);
            expect(wrapper.text()).not.toContain(
                'Shipping address is the same as the billing address.',
            );
            // Both billing and shipping dropdowns are rendered.
            expect(customerLocationSelects(wrapper).length).toBe(2);
        });

        it('mirrors shipping to billing when toggled on, and keeps it after toggling off', async () => {
            const invoice = makeInvoice({
                id: 1,
                customer_id: 1,
                organization_location: orgLocation,
                customer_location: custLocation,
                customer_shipping_location: custLocation2,
            });
            const wrapper = mountComponent({ mode: 'edit', invoice });
            const checkbox = wrapper.find('input[type="checkbox"]');

            await checkbox.setValue(true);
            expect(wrapper.text()).toContain(
                'Shipping address is the same as the billing address.',
            );
            expect(customerLocationSelects(wrapper).length).toBe(1);

            await checkbox.setValue(false);
            // Shipping dropdown reappears and now reflects the billing location
            // (id 20) it was mirrored to while the box was checked.
            const shippingSelect = customerLocationSelects(wrapper)[1];
            expect(shippingSelect).toBeDefined();
            expect((shippingSelect.element as HTMLSelectElement).value).toBe(
                '20',
            );
        });
    });

    describe('organization location dropdown', () => {
        it('renders organization locations', () => {
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Organization Location');
            expect(wrapper.text()).toContain('Head Office - Mumbai');
        });

        it('shows warning when no locations available', () => {
            const wrapper = mountComponent({ organizationLocations: [] });
            expect(wrapper.text()).toContain('No locations found');
        });
    });

    describe('status dropdown', () => {
        it('renders all status options', () => {
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Draft');
            expect(wrapper.text()).toContain('Sent');
            expect(wrapper.text()).toContain('Paid');
            expect(wrapper.text()).toContain('Overdue');
        });

        it('mirrors the server status onto the dropdown when the invoice prop changes (draft -> sent after sending email)', async () => {
            const draftInvoice = makeInvoice({
                id: 99,
                customer_id: 1,
                organization_id: 1,
                status: 'draft',
                organization_location: orgLocation,
                customer_location: custLocation,
                customer_shipping_location: custLocation,
            });

            const wrapper = mountComponent({
                mode: 'edit',
                invoice: draftInvoice,
            });

            const statusSelect = wrapper
                .findAll('select')
                .find((select) =>
                    select
                        .findAll('option')
                        .some(
                            (option) => option.attributes('value') === 'draft',
                        ),
                );

            expect(statusSelect).toBeDefined();
            expect((statusSelect!.element as HTMLSelectElement).value).toBe(
                'draft',
            );

            // Simulate the server redirect returning the invoice with the
            // backend-promoted status. The frontend must reflect it, not decide it.
            await wrapper.setProps({
                invoice: { ...draftInvoice, status: 'sent' },
            });

            expect((statusSelect!.element as HTMLSelectElement).value).toBe(
                'sent',
            );
        });

        it('does not change the dropdown when the server status is unchanged', async () => {
            const sentInvoice = makeInvoice({
                id: 100,
                customer_id: 1,
                organization_id: 1,
                status: 'sent',
                organization_location: orgLocation,
                customer_location: custLocation,
                customer_shipping_location: custLocation,
            });

            const wrapper = mountComponent({
                mode: 'edit',
                invoice: sentInvoice,
            });

            const statusSelect = wrapper
                .findAll('select')
                .find((select) =>
                    select
                        .findAll('option')
                        .some(
                            (option) => option.attributes('value') === 'draft',
                        ),
                );

            expect((statusSelect!.element as HTMLSelectElement).value).toBe(
                'sent',
            );

            // A re-render that does not touch status (e.g. unrelated prop update)
            // must leave the dropdown untouched.
            await wrapper.setProps({
                invoice: { ...sentInvoice, notes: 'Updated notes' },
            });

            expect((statusSelect!.element as HTMLSelectElement).value).toBe(
                'sent',
            );
        });
    });

    // Invoices saved as Accepted before statuses were per type. The select
    // no longer offers it, so the form opens on the server's proposal and
    // says so rather than saving a different status unannounced.
    describe('a saved status the type cannot have', () => {
        const invoiceStatusOptions = {
            draft: 'Draft',
            sent: 'Sent',
            partially_paid: 'Partially Paid',
            paid: 'Paid',
            void: 'Void',
        };

        const acceptedInvoice = makeInvoice({
            id: 77,
            customer_id: 1,
            organization_id: 1,
            status: 'accepted',
            organization_location: orgLocation,
            customer_location: custLocation,
            customer_shipping_location: custLocation,
        });

        const mountCorrected = () =>
            mountComponent({
                mode: 'edit',
                invoice: acceptedInvoice,
                statusOptions: invoiceStatusOptions,
                statusCorrection: {
                    from: 'accepted',
                    from_label: 'Accepted',
                    to: 'sent',
                    to_label: 'Sent',
                },
            });

        const statusSelect = (wrapper: ReturnType<typeof mountComponent>) =>
            wrapper
                .findAll('select')
                .find((select) =>
                    select
                        .findAll('option')
                        .some(
                            (option) => option.attributes('value') === 'void',
                        ),
                )!;

        it('opens on the proposed status rather than a blank select', () => {
            const wrapper = mountCorrected();

            expect(
                (statusSelect(wrapper).element as HTMLSelectElement).value,
            ).toBe('sent');
        });

        it('says what was saved and what saving will change it to', () => {
            const notice = mountCorrected().find(
                '[data-testid="status-correction"]',
            );

            expect(notice.text()).toContain(
                'This invoice was saved as Accepted, a status only estimates can have.',
            );
            expect(notice.text()).toContain('Saving will change it to Sent.');
            expect(notice.text()).toContain(
                'It is worked out from what has been paid so far.',
            );
        });

        it('names the status the user picks instead', async () => {
            const wrapper = mountCorrected();

            await statusSelect(wrapper).setValue('void');

            const notice = wrapper.find('[data-testid="status-correction"]');
            expect(notice.text()).toContain('Saving will change it to Void.');
            expect(notice.text()).not.toContain('what has been paid');
        });

        it('saves the status shown, not the one it replaced', async () => {
            const wrapper = mountCorrected();

            await wrapper.find('form').trigger('submit');

            expect(mockPut).toHaveBeenCalled();
            expect(formRef.current?.status).toBe('sent');
        });

        it('shows no notice when the saved status belongs to the type', () => {
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: { ...acceptedInvoice, status: 'sent' },
                statusOptions: invoiceStatusOptions,
                statusCorrection: null,
            });

            expect(
                wrapper.find('[data-testid="status-correction"]').exists(),
            ).toBe(false);
            expect(
                (statusSelect(wrapper).element as HTMLSelectElement).value,
            ).toBe('sent');
        });
    });

    describe('date fields', () => {
        it('renders issue date and due date inputs', () => {
            const wrapper = mountComponent();
            const dateInputs = wrapper.findAll('input[type="date"]');
            expect(dateInputs.length).toBe(2);
        });

        it('shows Issue Date and Due Date labels', () => {
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Issue Date');
            expect(wrapper.text()).toContain('Due Date');
        });
    });

    describe('numbering series', () => {
        it('shows numbering series dropdown for invoices in create mode', () => {
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Numbering Series');
        });

        it('hides numbering series for estimates', () => {
            const wrapper = mountComponent({ type: 'estimate' });
            expect(wrapper.text()).not.toContain('Numbering Series');
        });

        it('hides numbering series in edit mode', () => {
            const invoice = makeInvoice({ id: 1 });
            const wrapper = mountComponent({ mode: 'edit', invoice });
            // In edit mode, numbering series should not show
            // (the condition checks mode === 'create')
            expect(wrapper.text()).not.toContain('Numbering Series');
        });
    });

    describe('notes field', () => {
        it('renders notes textarea', () => {
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Customer Notes');
            const textarea = wrapper.find('textarea');
            expect(textarea.exists()).toBe(true);
        });
    });

    describe('line items', () => {
        it('renders Add Item button', () => {
            const wrapper = mountComponent();
            const addBtn = wrapper
                .findAll('button')
                .find((b) => b.text() === 'Add Item');
            expect(addBtn).toBeDefined();
        });

        it('starts with one item row', () => {
            const wrapper = mountComponent();
            expect(wrapper.findAll('[data-testid="item-row"]').length).toBe(1);
        });

        it('adds a new item row when Add Item is clicked', async () => {
            const wrapper = mountComponent();
            const addBtn = wrapper
                .findAll('button')
                .find((b) => b.text() === 'Add Item');
            await addBtn!.trigger('click');
            expect(wrapper.findAll('[data-testid="item-row"]').length).toBe(2);
        });

        it('shows table headers for line items', () => {
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Description');
            expect(wrapper.text()).toContain('Qty');
            expect(wrapper.text()).toContain('Unit Price');
            expect(wrapper.text()).toContain('Tax Rate');
            expect(wrapper.text()).toContain('Amount');
        });

        function mountWithTwoFilledItems() {
            return mountComponent({
                mode: 'edit',
                invoice: makeInvoice({
                    items: [
                        {
                            id: 1,
                            description: 'Design work',
                            sac_code: null,
                            quantity: 1,
                            unit_price: 500000,
                            tax_rate: 1800,
                        },
                        {
                            id: 2,
                            description: 'Consulting',
                            sac_code: null,
                            quantity: 2,
                            unit_price: 300000,
                            tax_rate: 1800,
                        },
                    ] as any,
                }),
            });
        }

        it('asks for confirmation before removing a filled line item', async () => {
            const wrapper = mountWithTwoFilledItems();
            expect(wrapper.findAll('[data-testid="item-row"]').length).toBe(2);

            const removeBtns = wrapper.findAll(
                '[data-testid="row-remove-btn"]',
            );
            await removeBtns[1].trigger('click');

            expect(wrapper.find('[data-testid="confirm-modal"]').exists()).toBe(
                true,
            );
            // Nothing is removed until the user confirms.
            expect(wrapper.findAll('[data-testid="item-row"]').length).toBe(2);
        });

        it('removes the line item once removal is confirmed', async () => {
            const wrapper = mountWithTwoFilledItems();

            const removeBtns = wrapper.findAll(
                '[data-testid="row-remove-btn"]',
            );
            await removeBtns[1].trigger('click');
            await wrapper.find('[data-testid="confirm-btn"]').trigger('click');

            expect(wrapper.findAll('[data-testid="item-row"]').length).toBe(1);
            expect(wrapper.find('[data-testid="confirm-modal"]').exists()).toBe(
                false,
            );
        });

        it('keeps the line item when removal is cancelled', async () => {
            const wrapper = mountWithTwoFilledItems();

            const removeBtns = wrapper.findAll(
                '[data-testid="row-remove-btn"]',
            );
            await removeBtns[1].trigger('click');
            await wrapper.find('[data-testid="cancel-btn"]').trigger('click');

            expect(wrapper.findAll('[data-testid="item-row"]').length).toBe(2);
            expect(wrapper.find('[data-testid="confirm-modal"]').exists()).toBe(
                false,
            );
        });

        it('removes an empty line item immediately without confirmation', async () => {
            const wrapper = mountComponent();

            // Add a second, empty row so the first can be removed.
            const addBtn = wrapper
                .findAll('button')
                .find((b) => b.text() === 'Add Item');
            await addBtn!.trigger('click');
            expect(wrapper.findAll('[data-testid="item-row"]').length).toBe(2);

            const removeBtns = wrapper.findAll(
                '[data-testid="row-remove-btn"]',
            );
            await removeBtns[1].trigger('click');

            expect(wrapper.find('[data-testid="confirm-modal"]').exists()).toBe(
                false,
            );
            expect(wrapper.findAll('[data-testid="item-row"]').length).toBe(1);
        });
    });

    describe('totals section', () => {
        it('displays subtotal, tax, and total', () => {
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Subtotal:');
            expect(wrapper.text()).toContain('Tax:');
            // The currency is named once, on the total the figures add up to.
            expect(wrapper.text()).toContain('Total (INR)');
        });
    });

    describe('form submission', () => {
        it('calls form.post on submit in create mode', async () => {
            const wrapper = mountComponent();
            await wrapper.find('form').trigger('submit');
            expect(mockPost).toHaveBeenCalledWith(
                '/invoices',
                expect.objectContaining({ preserveScroll: true }),
            );
        });

        it('calls form.put on submit in edit mode', async () => {
            const invoice = makeInvoice({ id: 99 });
            const wrapper = mountComponent({ mode: 'edit', invoice });
            await wrapper.find('form').trigger('submit');
            expect(mockPut).toHaveBeenCalledWith(
                '/invoices/99',
                expect.objectContaining({ preserveScroll: true }),
            );
        });
    });

    describe('cancel navigation', () => {
        it('navigates back via router.get on cancel click', async () => {
            const wrapper = mountComponent();
            const cancelBtn = wrapper
                .findAll('button')
                .find((b) => b.text() === 'Cancel');
            await cancelBtn!.trigger('click');
            expect(mockRouterGet).toHaveBeenCalledWith('/invoices');
        });
    });

    describe('processing state', () => {
        it('shows "Saving..." text when processing', () => {
            formProcessing = true;
            const wrapper = mountComponent();
            const submitBtn = wrapper.find('button[type="submit"]');
            expect(submitBtn.text()).toContain('Saving...');
        });

        it('disables submit button when processing', () => {
            formProcessing = true;
            const wrapper = mountComponent();
            const submitBtn = wrapper.find('button[type="submit"]');
            expect(submitBtn.attributes('disabled')).toBeDefined();
        });
    });

    describe('validation errors', () => {
        it('displays error for organization_location_id', () => {
            formErrors = { organization_location_id: 'Location is required' };
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Location is required');
        });

        it('displays error for customer_id', () => {
            formErrors = { customer_id: 'Customer is required' };
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Customer is required');
        });

        it('displays error for status', () => {
            formErrors = { status: 'Status is required' };
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Status is required');
        });

        it('displays error for issued_at', () => {
            formErrors = { issued_at: 'Issue date is required' };
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Issue date is required');
        });

        it('displays error for due_at', () => {
            formErrors = { due_at: 'Due date is required' };
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Due date is required');
        });

        it('displays error for notes', () => {
            formErrors = { notes: 'Notes too long' };
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Notes too long');
        });
    });

    describe('payment terms sync', () => {
        function paymentTermSelect(wrapper: ReturnType<typeof mountComponent>) {
            return wrapper
                .findAll('select')
                .find((select) => select.text().includes('Net 30'))!;
        }

        // The <option> values are numbers / 'custom' (not strings), so select
        // by marking the option's element selected and firing change — Vue's
        // v-model then resolves the bound value. Read the current selection
        // back via the option flagged selected.
        async function selectTerm(
            wrapper: ReturnType<typeof mountComponent>,
            label: string,
        ) {
            const select = paymentTermSelect(wrapper);
            const option = select
                .findAll('option')
                .find((o) => o.text() === label)!;
            (option.element as HTMLOptionElement).selected = true;
            await select.trigger('change');
        }

        function selectedTerm(wrapper: ReturnType<typeof mountComponent>) {
            return paymentTermSelect(wrapper)
                .findAll('option')
                .find((o) => (o.element as HTMLOptionElement).selected)
                ?.text();
        }

        function dateInputs(wrapper: ReturnType<typeof mountComponent>) {
            const inputs = wrapper.findAll('input[type="date"]');
            return {
                issued: inputs[0],
                due: inputs[1],
            };
        }

        it('selects the preset implied by the default dates', () => {
            const wrapper = mountComponent();
            // Default issue 2026-03-01 / due 2026-03-31 => Net 30.
            expect(selectedTerm(wrapper)).toBe('Net 30');
        });

        it('reflects the stored dates in edit mode', () => {
            const editInvoice = makeInvoice({
                id: 7,
                customer_id: 1,
                organization_id: 1,
                issued_at: '2026-03-01',
                due_at: '2026-03-08',
            });
            const wrapper = mountComponent({
                mode: 'edit',
                invoice: editInvoice,
            });
            // 7-day gap => Net 7.
            expect(selectedTerm(wrapper)).toBe('Net 7');
        });

        it('recomputes the due date when a preset term is selected', async () => {
            const wrapper = mountComponent();
            const { due } = dateInputs(wrapper);

            await selectTerm(wrapper, 'Net 15');

            expect((due.element as HTMLInputElement).value).toBe('2026-03-16');
        });

        it('shifts the due date when the issue date changes and a preset is active', async () => {
            const wrapper = mountComponent();
            const { issued, due } = dateInputs(wrapper);

            // Default term is Net 30.
            await issued.setValue('2026-04-01');

            expect((due.element as HTMLInputElement).value).toBe('2026-05-01');
        });

        it('snaps the term to the matching preset when the due date is edited', async () => {
            const wrapper = mountComponent();
            const { due } = dateInputs(wrapper);

            await due.setValue('2026-03-08');

            expect(selectedTerm(wrapper)).toBe('Net 7');
        });

        it('marks the term Custom for a non-preset due date and leaves it untouched', async () => {
            const wrapper = mountComponent();
            const { due } = dateInputs(wrapper);

            await due.setValue('2026-03-21');

            expect(selectedTerm(wrapper)).toBe('Custom');
            // Custom due date is preserved, not overwritten.
            expect((due.element as HTMLInputElement).value).toBe('2026-03-21');
        });

        it('leaves a custom due date alone when the issue date changes', async () => {
            const wrapper = mountComponent();
            const { issued, due } = dateInputs(wrapper);

            await due.setValue('2026-03-21');
            await issued.setValue('2026-04-01');

            expect((due.element as HTMLInputElement).value).toBe('2026-03-21');
        });
    });

    describe('attachments', () => {
        const attachments = [
            {
                id: 21,
                name: 'quote.pdf',
                size: 2048,
                mime: 'application/pdf',
                extension: 'pdf',
                url: '/invoices/42/attachments/21',
            },
        ];

        it('renders an Attachments section with a dropzone', () => {
            const wrapper = mountComponent();
            expect(wrapper.text()).toContain('Attachments');
            expect(wrapper.text()).toContain('Click to attach files');
        });

        it('lists existing attachments with a view link', () => {
            const wrapper = mountComponent({ attachments });
            const link = wrapper.find('a[href="/invoices/42/attachments/21"]');
            expect(link.exists()).toBe(true);
            expect(link.text()).toContain('quote.pdf');
        });

        it('hides an existing attachment when its remove cross is clicked', async () => {
            const wrapper = mountComponent({ attachments });

            await wrapper
                .find('button[aria-label="Remove attachment"]')
                .trigger('click');

            expect(
                wrapper.find('a[href="/invoices/42/attachments/21"]').exists(),
            ).toBe(false);
        });
    });

    describe('place of supply', () => {
        const indianStates = {
            '27': 'Maharashtra (27)',
            '29': 'Karnataka (29)',
        };

        it('is hidden when no indianStates are provided', () => {
            const wrapper = mountComponent();
            expect(wrapper.text()).not.toContain('Place of Supply');
        });

        it('renders a Place of Supply select when indianStates are provided', () => {
            const wrapper = mountComponent({ indianStates });
            expect(wrapper.text()).toContain('Place of Supply');
            expect(wrapper.text()).toContain('Maharashtra (27)');
        });

        // GstBreakdownService falls back to the first two digits of the
        // customer's GSTIN when the invoice has no place of supply, and
        // returns an empty breakdown when there is neither -- producing a tax
        // total on the document with nothing explaining it.

        it('explains what the field decides', () => {
            const wrapper = mountComponent({ indianStates });

            expect(wrapper.text()).toContain('CGST/SGST or IGST split');
        });

        it('warns when neither a place of supply nor a GSTIN can supply it', () => {
            // The billing location decides it: custLocation is Indian and
            // carries no tax_id, so nothing can supply the state code.
            const wrapper = mountComponent({
                indianStates,
                defaults: {
                    ...defaultProps().defaults,
                    customer_id: 1,
                    customer_location_id: 20,
                },
            });

            // The warning is deliberately short -- it sits in a third of a
            // row now, not across the card -- so this matches the clause that
            // carries its meaning rather than the whole sentence.
            expect(wrapper.text()).toContain('This customer has no GSTIN');
        });

        it('stays quiet for an export, which needs no place of supply', () => {
            const foreign = makeLocation({
                id: 30,
                name: 'Dubai Office',
                country: 'AE',
                locatable_type: 'App\\Models\\Customer',
                locatable_id: 1,
            });
            const foreignCustomer = makeCustomer({
                id: 1,
                name: 'Sandline LLC',
                currency: 'AED',
                primary_location_id: 30,
                primary_location: foreign,
                locations: [foreign],
            });

            const wrapper = mountComponent({
                customers: [foreignCustomer],
                indianStates,
                defaults: {
                    ...defaultProps().defaults,
                    customer_id: 1,
                    customer_location_id: 30,
                },
            });

            expect(wrapper.text()).not.toContain('this customer has none');
        });

        it('drops the warning once a place of supply is chosen', async () => {
            const gstCustomer = makeCustomer({
                id: 1,
                name: 'ACME Corp',
                currency: 'INR',
                place_of_supply: '27',
                primary_location_id: 20,
                primary_location: custLocation,
                locations: [custLocation, custLocation2],
            });

            const wrapper = mountComponent({
                customers: [gstCustomer],
                indianStates,
            });
            await wrapper.vm.$nextTick();

            expect(wrapper.text()).not.toContain('this customer has none');
        });

        it('prefills the place of supply from the selected customer', async () => {
            const gstCustomer = makeCustomer({
                id: 1,
                name: 'ACME Corp',
                currency: 'INR',
                place_of_supply: '27',
                primary_location_id: 20,
                primary_location: custLocation,
                locations: [custLocation, custLocation2],
            });
            const wrapper = mountComponent({
                customers: [gstCustomer],
                indianStates,
            });

            // Select the customer (numeric-bound select).
            const customerSelect = wrapper
                .findAll('select')
                .find((s) => s.text().includes('ACME Corp'))!;
            const option = customerSelect
                .findAll('option')
                .find((o) => o.text().includes('ACME Corp'))!;
            (option.element as HTMLOptionElement).selected = true;
            await customerSelect.trigger('change');

            const posSelect = wrapper
                .findAll('select')
                .find((s) => s.text().includes('Maharashtra (27)'))!;
            expect((posSelect.element as HTMLSelectElement).value).toBe('27');
        });

        it('hides Place of Supply when the selected customer is overseas', async () => {
            const overseasCustomer = makeCustomer({
                id: 1,
                name: 'Globex Overseas',
                currency: 'USD',
                gst_treatment: 'overseas',
                primary_location_id: 20,
                primary_location: custLocation,
                locations: [custLocation],
            });
            const wrapper = mountComponent({
                customers: [overseasCustomer],
                indianStates,
            });

            const customerSelect = wrapper
                .findAll('select')
                .find((s) => s.text().includes('Globex Overseas'))!;
            const option = customerSelect
                .findAll('option')
                .find((o) => o.text().includes('Globex Overseas'))!;
            (option.element as HTMLOptionElement).selected = true;
            await customerSelect.trigger('change');

            expect(wrapper.text()).not.toContain('Place of Supply');
        });
    });

    describe('flash messages', () => {
        // The layout renders one for every page. The form had a second copy
        // without the live regions or the auto-dismiss, so saving reported
        // itself twice, one box above the other.
        it('leaves them to the layout', () => {
            const wrapper = mountComponent();

            expect(wrapper.text()).not.toContain(
                'Invoice updated successfully.',
            );
        });
    });

    describe('document type', () => {
        // The selector is gone: on edit it was disabled and could never do
        // anything, and on create the type is settled by which button was
        // pressed. What matters is that the value still reaches the server.
        it('offers no control for it', () => {
            const wrapper = mountComponent();

            expect(wrapper.text()).not.toContain('Document Type');
            expect(
                wrapper.findAll('option').some((o) => o.text() === 'Estimate'),
            ).toBe(false);
        });

        it('still submits the type the page was opened as', async () => {
            const wrapper = mountComponent({ type: 'estimate' });

            await wrapper.find('form').trigger('submit');

            expect(mockPost).toHaveBeenCalled();
            expect(formRef.current?.type).toBe('estimate');
        });
    });
});
