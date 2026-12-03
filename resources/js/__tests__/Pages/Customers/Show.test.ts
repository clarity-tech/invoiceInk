import { mount, type DOMWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import CustomersShow from '@/Pages/Customers/Show.vue';
import type { Currency, CustomerDocument } from '@/types';
import { makeCustomer, makeLocation } from '../../helpers';

const {
    mockPut,
    mockReset,
    mockClearErrors,
    mockRouterPost,
    mockRouterDelete,
    mockTeam,
} = vi.hoisted(() => ({
    mockPut: vi.fn(),
    mockReset: vi.fn(),
    mockClearErrors: vi.fn(),
    mockRouterPost: vi.fn(),
    mockRouterDelete: vi.fn(),
    mockTeam: {
        role: 'owner',
        permissions: ['*'] as string[],
        ai: false as boolean | undefined,
    },
}));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (initial: Record<string, unknown>) => {
        const data = { ...initial };
        return new Proxy(data, {
            get(target, prop) {
                if (prop === 'put') return mockPut;
                if (prop === 'post') return vi.fn();
                if (prop === 'delete') return vi.fn();
                if (prop === 'errors') return {};
                if (prop === 'processing') return false;
                if (prop === 'reset') return mockReset;
                if (prop === 'clearErrors') return mockClearErrors;
                if (prop === 'transform') return vi.fn().mockReturnThis();
                return target[prop as string];
            },
            set(target, prop, value) {
                target[prop as string] = value;
                return true;
            },
        });
    },
    Head: { template: '<div />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: {
        get: vi.fn(),
        post: mockRouterPost,
        delete: mockRouterDelete,
        reload: vi.fn(),
    },
    usePage: () => ({
        props: {
            auth: {
                user: { id: 1, name: 'Test', email: 'test@test.test' },
                currentTeam: mockTeam,
            },
            flash: {},
        },
    }),
}));

function defaultProps() {
    return {
        customer: makeCustomer(),
        currencies: { INR: 'Indian Rupee', USD: 'US Dollar' },
        countries: { IN: '🇮🇳 India', US: '🇺🇸 United States', AE: '🇦🇪 UAE' },
        countryNames: {
            IN: 'India',
            US: 'United States',
            AE: 'United Arab Emirates',
        },
        taxLabels: { IN: 'GSTIN', US: 'EIN', AE: 'TRN' },
        indianStates: {},
        gstTreatments: {},
        reminder: null,
        statement: {
            currencies: ['INR'] as Currency[],
            periods: {
                this_year: { from: '2026-04-01', to: '2026-12-04' },
                last_year: { from: '2025-04-01', to: '2026-03-31' },
            },
        },
        balances: [],
        documents: makeDocuments([]),
        payments: [],
    };
}

/** Each figure of a balance row by its label. */
function figuresIn(row: DOMWrapper<Element>): Record<string, string> {
    const values = row.findAll('dd');

    return Object.fromEntries(
        row
            .findAll('dt')
            .map((term, index) => [term.text(), values[index].text()]),
    );
}

function makeDocuments(data: CustomerDocument[], overrides = {}) {
    return {
        data,
        current_page: 1,
        last_page: 1,
        per_page: 10,
        total: data.length,
        links: [],
        ...overrides,
    };
}

function makeDocument(
    overrides: Partial<CustomerDocument> = {},
): CustomerDocument {
    return {
        id: 7,
        type: 'invoice',
        invoice_number: 'INV-26014',
        status: 'partially_paid',
        issued_at: '2026-09-20',
        due_at: '2026-10-20',
        currency: 'INR',
        total: 11800000,
        balance_due: 6800000,
        days_overdue: 45,
        is_due_today: false,
        ...overrides,
    };
}

function mountComponent(propsOverride: Record<string, unknown> = {}) {
    return mount(CustomersShow, {
        props: { ...defaultProps(), ...propsOverride },
        global: {
            stubs: {
                AppLayout: {
                    template: '<div><slot name="header" /><slot /></div>',
                },
                CustomerForm: {
                    template: '<div data-testid="customer-form" />',
                },
                LocationModal: {
                    template:
                        '<div v-if="show" data-testid="location-modal" />',
                    props: ['show'],
                },
                ConfirmationModal: { template: '<div />' },
                AiDraftButton: {
                    name: 'AiDraftButton',
                    template:
                        '<button data-testid="draft-with-ai">Draft with AI</button>',
                    props: ['customer'],
                },
                Teleport: true,
            },
        },
    });
}

describe('Customers/Show', () => {
    afterEach(() => {
        mockTeam.permissions = ['*'];
        mockTeam.ai = false;
    });

    it('offers to draft an invoice with AI for this customer', () => {
        mockTeam.ai = true;
        const customer = makeCustomer({ id: 42, name: 'Northwind Traders' });

        const button = mountComponent({ customer }).findComponent({
            name: 'AiDraftButton',
        });

        expect(button.exists()).toBe(true);
        expect(button.props('customer')).toEqual({
            id: 42,
            name: 'Northwind Traders',
        });
    });

    it.each([
        ['AI drafting is off', { ai: false, permissions: ['*'] }],
        [
            'the member cannot create invoices',
            { ai: true, permissions: ['read'] },
        ],
    ])('does not offer AI drafting when %s', (_, team) => {
        Object.assign(mockTeam, team);

        expect(
            mountComponent().find('[data-testid="draft-with-ai"]').exists(),
        ).toBe(false);
    });

    // Arriving straight from customer creation, the "add at least one location"
    // prompt should be the modal itself, not something to go and find.
    it('opens the location modal on arrival from customer creation', async () => {
        const wrapper = mountComponent({ promptLocation: true });
        // The modal is opened in onMounted, so the DOM needs a tick to catch up.
        await wrapper.vm.$nextTick();

        expect(wrapper.find('[data-testid="location-modal"]').exists()).toBe(
            true,
        );
    });

    it('leaves the location modal closed on an ordinary visit', () => {
        const wrapper = mountComponent();

        expect(wrapper.find('[data-testid="location-modal"]').exists()).toBe(
            false,
        );
    });

    it('labels each location tax number by its country', () => {
        const wrapper = mountComponent({
            customer: {
                ...makeCustomer(),
                locations: [
                    makeLocation({
                        id: 1,
                        name: 'US Office',
                        country: 'US',
                        tax_id: '12-3456789',
                    }),
                ],
            },
        });

        expect(wrapper.text()).toContain('EIN: 12-3456789');
        expect(wrapper.text()).not.toContain('GSTIN: 12-3456789');
    });

    it('renders a location address without repeating a state that echoes the city', () => {
        const dubaiOffice = makeLocation({
            id: 1,
            name: 'SANDLINE Pharmacy LLC',
            address_line_1: 'Unit 4, Palm Court, Al Barsha',
            city: 'DUBAI',
            state: 'Dubai',
            country: 'AE',
        });

        const wrapper = mountComponent({
            customer: {
                ...makeCustomer(),
                primary_location: dubaiOffice,
                primary_location_id: dubaiOffice.id,
                locations: [dubaiOffice],
            },
        });

        // The summary falls back to the country when the state adds nothing.
        expect(wrapper.text()).toContain('DUBAI, United Arab Emirates');
        expect(wrapper.text()).not.toContain('DUBAI, Dubai');

        expect(wrapper.text()).toContain(
            'Unit 4, Palm Court, Al Barsha, DUBAI, United Arab Emirates',
        );
    });

    it('opens the location modal from the add button', async () => {
        const wrapper = mountComponent();

        expect(wrapper.find('[data-testid="location-modal"]').exists()).toBe(
            false,
        );

        const addBtn = wrapper
            .findAll('button')
            .find((b) => b.text() === '+ Add location');
        expect(addBtn).toBeDefined();
        await addBtn!.trigger('click');

        expect(wrapper.find('[data-testid="location-modal"]').exists()).toBe(
            true,
        );
    });

    it('shows an empty state when the customer has no locations', () => {
        const wrapper = mountComponent({
            customer: { ...makeCustomer(), locations: [] },
        });

        expect(wrapper.text()).toContain('Locations (0)');
        expect(wrapper.text()).toContain('No locations yet');
    });

    it('marks the primary location and offers promotion for the others', async () => {
        const head = makeLocation({ id: 1, name: 'Head Office' });
        const branch = makeLocation({ id: 2, name: 'Branch Office' });

        const wrapper = mountComponent({
            customer: {
                ...makeCustomer(),
                primary_location: head,
                primary_location_id: head.id,
                locations: [head, branch],
            },
        });

        expect(wrapper.text()).toContain('Primary');

        // Only the non-primary location offers "Set Primary".
        const setPrimaryButtons = wrapper
            .findAll('button')
            .filter((b) => b.text() === 'Set Primary');
        expect(setPrimaryButtons).toHaveLength(1);

        await setPrimaryButtons[0].trigger('click');
        expect(mockRouterPost).toHaveBeenCalledWith(
            expect.stringContaining('/primary-location/2'),
            {},
            expect.anything(),
        );
    });

    it('keeps archived locations collapsed until asked for', async () => {
        const wrapper = mountComponent({
            customer: {
                ...makeCustomer(),
                archived_locations: [
                    makeLocation({ id: 9, name: 'Old Warehouse' }),
                ],
            },
        });

        expect(wrapper.text()).toContain('Archived (1)');
        expect(wrapper.text()).not.toContain('Old Warehouse');

        const toggle = wrapper
            .findAll('button')
            .find((b) => b.text().includes('Archived ('));
        await toggle!.trigger('click');

        expect(wrapper.text()).toContain('Old Warehouse');
    });
    it('offers a statement of account for this customer', () => {
        const statement = mountComponent({
            customer: makeCustomer({ id: 42 }),
        }).findComponent({ name: 'StatementAction' });

        expect(statement.props('customerId')).toBe(42);
        expect(statement.props('options').currencies).toEqual(['INR']);
    });

    it('offers a new invoice for this customer', () => {
        const link = mountComponent({
            customer: makeCustomer({ id: 42 }),
        })
            .findAll('a')
            .find((a) => a.text() === 'New invoice');

        expect(link?.attributes('href')).toBe('/invoices/create?customer=42');
    });

    it('does not offer a new invoice to a member who cannot create one', () => {
        mockTeam.permissions = ['read'];

        expect(mountComponent().text()).not.toContain('New invoice');
    });

    it('states the balance in each currency separately', () => {
        const wrapper = mountComponent({
            balances: [
                {
                    currency: 'INR',
                    outstanding: 36300000,
                    overdue: 12700000,
                    paid_last_12_months: 13850000,
                    last_invoice_at: '2026-11-22',
                },
                {
                    currency: 'USD',
                    outstanding: 270000,
                    overdue: 0,
                    paid_last_12_months: 150000,
                    last_invoice_at: '2026-11-04',
                },
            ],
        });

        const inr = wrapper.find('[data-testid="balance-INR"]');
        expect(inr.text()).toMatch(/^INR/);
        expect(figuresIn(inr)).toEqual({
            Outstanding: '₹3,63,000.00',
            Overdue: '₹1,27,000.00',
            'Paid in the last 12 months': '₹1,38,500.00',
            'Last invoice': '22 Nov 2026',
        });

        const usd = wrapper.find('[data-testid="balance-USD"]');
        expect(figuresIn(usd)).toEqual({
            Outstanding: '$2,700.00',
            Overdue: '$0.00',
            'Paid in the last 12 months': '$1,500.00',
            'Last invoice': '04 Nov 2026',
        });
    });

    it('does not name the currency when there is only one', () => {
        const wrapper = mountComponent({
            balances: [
                {
                    currency: 'INR',
                    outstanding: 100,
                    overdue: 0,
                    paid_last_12_months: 0,
                    last_invoice_at: '2026-11-22',
                },
            ],
        });

        expect(wrapper.find('[data-testid="balance-INR"]').text()).not.toMatch(
            /^INR/,
        );
    });

    it('says so when nothing has been invoiced yet', () => {
        expect(mountComponent().text()).toContain('Nothing invoiced yet');
    });

    it('lists each document with its dates, amounts and status', () => {
        const wrapper = mountComponent({
            documents: makeDocuments([
                makeDocument(),
                makeDocument({
                    id: 8,
                    type: 'estimate',
                    invoice_number: 'EST-26006',
                    status: 'accepted',
                    total: 14750000,
                    balance_due: null,
                    days_overdue: null,
                }),
            ]),
        });

        expect(wrapper.text()).toContain('Invoices & estimates (2)');

        const invoice = wrapper.find('[data-testid="document-7"]');
        expect(invoice.find('a').attributes('href')).toBe('/invoices/7');
        expect(invoice.text()).toContain('20 Sept 2026');
        expect(invoice.text()).toContain('₹1,18,000.00');
        expect(invoice.text()).toContain('₹68,000.00');
        expect(invoice.text()).toContain('Partially Paid');
        expect(invoice.text()).toContain('Overdue by 45 days');

        const estimate = wrapper.find('[data-testid="document-8"]');
        expect(estimate.text()).toContain('Estimate');
        expect(estimate.text()).toContain('Accepted');
        expect(estimate.text()).toContain('Nothing due');
    });

    it('only pages the document list when there is more than one page', () => {
        const single = mountComponent({
            documents: makeDocuments([makeDocument()]),
        });
        expect(single.find('nav').exists()).toBe(false);

        const paged = mountComponent({
            documents: makeDocuments([makeDocument()], {
                last_page: 2,
                total: 11,
                links: [
                    { url: null, label: '&laquo; Previous', active: false },
                    {
                        url: '/customers/1?documents_page=1',
                        label: '1',
                        active: true,
                    },
                    {
                        url: '/customers/1?documents_page=2',
                        label: '2',
                        active: false,
                    },
                ],
            }),
        });
        expect(paged.find('nav').text()).toContain('Page 1 of 2');
        expect(
            paged.find('a[aria-label="Go to page 2"]').attributes('href'),
        ).toBe('/customers/1?documents_page=2');
    });

    it('lists the latest payments with their method and any TDS', () => {
        const wrapper = mountComponent({
            payments: [
                {
                    id: 3,
                    payment_date: '2026-10-25',
                    amount: 5000000,
                    tds_amount: 500000,
                    currency: 'INR',
                    payment_method: 'upi',
                    reference: 'UPI-30418877',
                    invoice: { id: 7, invoice_number: 'INV-26014' },
                },
            ],
        });

        const payment = wrapper.find('[data-testid="payment-3"]');
        expect(payment.text()).toContain('25 Oct 2026');
        expect(payment.find('a').attributes('href')).toBe('/invoices/7');
        expect(payment.text().replace(/\s+/g, ' ')).toContain(
            'UPI · UPI-30418877',
        );
        expect(payment.text()).toContain('₹50,000.00');
        expect(payment.text()).toContain('+ TDS ₹5,000.00');
    });

    it('says so when no payment has been recorded', () => {
        expect(mountComponent().text()).toContain(
            'No payments recorded for this customer yet.',
        );
    });
});
