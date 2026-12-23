import { mount } from '@vue/test-utils';
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { makeInvoice, makeCustomer } from '../../helpers';

const {
    mockRouterGet,
    mockRouterPost,
    mockRouterDelete,
    mockRouterReload,
    mockOptimisticDelete,
    mockOptimistic,
} = vi.hoisted(() => {
    const mockOptimisticDelete = vi.fn();
    return {
        mockRouterGet: vi.fn(),
        mockRouterPost: vi.fn(),
        mockRouterDelete: vi.fn(),
        mockRouterReload: vi.fn(),
        mockOptimisticDelete,
        mockOptimistic: vi
            .fn()
            .mockReturnValue({ delete: mockOptimisticDelete }),
    };
});

vi.mock('@inertiajs/vue3', () => ({
    useForm: (initial: Record<string, unknown>) => {
        const data = { ...initial };
        return new Proxy(data, {
            get(target, prop) {
                if (prop === 'post') return vi.fn();
                if (prop === 'put') return vi.fn();
                if (prop === 'delete') return vi.fn();
                if (prop === 'errors') return {};
                if (prop === 'processing') return false;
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
    },
    Head: { template: '<div />' },
    Link: { template: '<a><slot /></a>' },
    router: {
        get: mockRouterGet,
        post: mockRouterPost,
        delete: mockRouterDelete,
        reload: mockRouterReload,
        optimistic: mockOptimistic,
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
                    role: 'owner',
                    permissions: ['*'],
                },
            },
            flash: { success: null, error: null, message: null },
        },
    }),
}));

import InvoicesIndex from '@/Pages/Invoices/Index.vue';

function makePaginatedInvoices(
    data: ReturnType<typeof makeInvoice>[] = [],
    overrides = {},
) {
    return {
        data,
        current_page: 1,
        last_page: 1,
        per_page: 15,
        total: data.length,
        links: [
            { url: null, label: '&laquo; Previous', active: false },
            { url: '/invoices?page=1', label: '1', active: true },
            { url: null, label: 'Next &raquo;', active: false },
        ],
        ...overrides,
    };
}

// What InvoiceController::index() sends: each type's own statuses, and every
// status on the All tab.
const statusOptionsByTab = {
    all: {
        draft: 'Draft',
        sent: 'Sent',
        accepted: 'Accepted',
        partially_paid: 'Partially Paid',
        paid: 'Paid',
        void: 'Void',
    },
    invoice: {
        draft: 'Draft',
        sent: 'Sent',
        partially_paid: 'Partially Paid',
        paid: 'Paid',
        void: 'Void',
    },
    estimate: {
        draft: 'Draft',
        sent: 'Sent',
        accepted: 'Accepted',
        void: 'Void',
    },
};

const defaultProps = () => ({
    invoices: makePaginatedInvoices(),
    filters: { type: null, status: null, per_page: 25 },
    pageSizes: { options: [10, 25, 50], default: 25 },
    statusOptionsByTab,
    aiDrafting: false,
});

function mountComponent(propsOverride = {}) {
    return mount(InvoicesIndex, {
        props: { ...defaultProps(), ...propsOverride },
        global: {
            stubs: {
                AppLayout: {
                    template: '<div><slot name="header" /><slot /></div>',
                },
                AiDraftButton: { template: '<button>Draft with AI</button>' },
                // Tested on its own in CreateDocumentActions.test.ts.
                CreateDocumentActions: {
                    name: 'CreateDocumentActions',
                    props: ['aiDrafting'],
                    template: '<div data-testid="create-actions" />',
                },
                MoneyDisplay: {
                    template: '<span>{{ amount }}</span>',
                    props: ['amount', 'currency'],
                },
                StatusBadge: {
                    template: '<span>{{ status }}</span>',
                    props: ['status'],
                },
                ConfirmationModal: {
                    template:
                        '<div v-if="show" data-testid="confirm-modal"><slot /><button data-testid="confirm-btn" @click="$emit(\'confirm\')">Confirm</button></div>',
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

describe('Invoices/Index collection signals', () => {
    // "Overdue" is not a status -- it is derived from due_at -- so the badge
    // alone showed an invoice months late as plainly "Sent", and Total alone
    // overstated what was collectable on a part-paid document.

    it('says how late an overdue document is', () => {
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([
                makeInvoice({
                    id: 1,
                    status: 'sent',
                    is_overdue: true,
                    days_overdue: 87,
                }),
            ]),
        });

        expect(wrapper.text()).toContain('Overdue by 87 days');
    });

    it('says one day rather than 1 days', () => {
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([
                makeInvoice({
                    id: 1,
                    status: 'sent',
                    is_overdue: true,
                    days_overdue: 1,
                }),
            ]),
        });

        expect(wrapper.text()).toContain('Overdue by 1 day');
        expect(wrapper.text()).not.toContain('1 days');
    });

    // On its due date a document is not late yet: it used to read "Overdue
    // today" in red from 05:30 in India on the day the payment was due.
    it('says due today in amber rather than overdue in red', () => {
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([
                makeInvoice({
                    id: 1,
                    status: 'sent',
                    is_overdue: false,
                    days_overdue: null,
                    is_due_today: true,
                }),
            ]),
        });

        // The row, not the page: the filter bar has an Overdue toggle.
        expect(wrapper.get('tbody').text()).toContain('Due today');
        expect(wrapper.get('tbody').text()).not.toContain('Overdue');

        const notice = wrapper
            .findAll('div')
            .find((node) => node.text() === 'Due today');

        expect(notice?.classes()).toContain('text-warning');
        expect(notice?.classes()).not.toContain('text-destructive');
    });

    it('keeps an overdue document red', () => {
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([
                makeInvoice({
                    id: 1,
                    status: 'sent',
                    is_overdue: true,
                    days_overdue: 3,
                    is_due_today: false,
                }),
            ]),
        });

        const notice = wrapper
            .findAll('div')
            .find((node) => node.text() === 'Overdue by 3 days');

        expect(notice?.classes()).toContain('text-destructive');
    });

    it('stays quiet when the document is not overdue', () => {
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([
                makeInvoice({ id: 1, status: 'sent', is_overdue: false }),
            ]),
        });

        expect(wrapper.get('tbody').text()).not.toContain('Overdue');
    });

    it('states the balance when it differs from the total', () => {
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([
                makeInvoice({
                    id: 1,
                    status: 'partially_paid',
                    total: 5900000,
                    amount_paid: 2000000,
                    remaining_balance: 3900000,
                }),
            ]),
        });

        expect(wrapper.get('[data-slot="amount-owed"]').text()).toBe(
            'Due 3900000',
        );
    });

    // Deliberately the reverse of what this once pinned: every row that still
    // owes money says how much in the same place, even when it is the total.
    it('states the whole total as owed when nothing is paid yet', () => {
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([
                makeInvoice({
                    id: 1,
                    status: 'sent',
                    total: 5900000,
                    amount_paid: 0,
                    remaining_balance: 5900000,
                }),
            ]),
        });

        expect(wrapper.get('[data-slot="amount-owed"]').text()).toBe(
            'Due 5900000',
        );
    });

    it('says nothing about a balance once the document is settled', () => {
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([
                makeInvoice({
                    id: 1,
                    status: 'paid',
                    total: 5900000,
                    amount_paid: 5900000,
                    remaining_balance: 0,
                }),
            ]),
        });

        expect(wrapper.find('[data-slot="amount-owed"]').exists()).toBe(false);
    });

    it('shows the due date, which is what decides whether to chase', () => {
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([
                makeInvoice({ id: 1, due_at: '2026-10-25' }),
            ]),
        });

        // The date, not just the word: the total cell says "Due" too.
        expect(wrapper.text()).toContain('Due 25 Oct 2026');
    });
});

describe('Invoices/Index', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('renders page title', () => {
        const wrapper = mountComponent();
        expect(wrapper.text()).toContain('Invoices & Estimates');
    });

    it('renders invoice list', () => {
        const customer = makeCustomer({ id: 1, name: 'ACME Corp' });
        const inv = makeInvoice({ id: 1, invoice_number: 'INV-001', customer });
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([inv]),
        });
        expect(wrapper.text()).toContain('INV-001');
        expect(wrapper.text()).toContain('ACME Corp');
    });

    it('shows the subject beneath the customer name', () => {
        const customer = makeCustomer({ id: 1, name: 'ACME Corp' });
        const inv = makeInvoice({
            id: 1,
            customer,
            subject: 'Website redesign, phase 2',
        });
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([inv]),
        });

        expect(wrapper.text()).toContain('Website redesign, phase 2');
        // Carried on `title` too, so the full text survives truncation for
        // hover and assistive tech.
        expect(wrapper.html()).toContain('title="Website redesign, phase 2"');
    });

    it('omits the subject line when there is no subject', () => {
        const customer = makeCustomer({ id: 1, name: 'ACME Corp' });
        const inv = makeInvoice({ id: 1, customer, subject: null });
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([inv]),
        });

        expect(wrapper.text()).toContain('ACME Corp');
        // No stray empty element where the subject would sit.
        expect(wrapper.find('[data-slot="subject"]').exists()).toBe(false);
    });

    it('keeps the subject to one line', () => {
        // This is the real guard. Verified by removing the class and watching
        // it fail; InvoiceListLayoutTest does NOT catch it, because an
        // unconstrained subject wraps onto more lines rather than overflowing.
        const inv = makeInvoice({
            id: 1,
            subject: 'A'.repeat(300),
        });
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([inv]),
        });

        const subjectEl = wrapper
            .findAll('div')
            .find((d) => d.text().startsWith('AAAA'))!;

        expect(subjectEl.classes()).toContain('truncate');
    });

    it('shows empty state when no invoices', () => {
        const wrapper = mountComponent();
        expect(wrapper.text()).toContain('No documents yet');
        expect(wrapper.text()).toContain(
            'Get started by creating your first invoice or estimate',
        );
    });

    it('renders all three tabs', () => {
        const wrapper = mountComponent();
        const buttons = wrapper
            .findAll('button')
            .filter((b) => ['All', 'Invoices', 'Estimates'].includes(b.text()));
        expect(buttons).toHaveLength(3);
    });

    it('switches tab and calls router.get', async () => {
        const wrapper = mountComponent();
        const invoicesTab = wrapper
            .findAll('button')
            .find((b) => b.text() === 'Invoices');
        await invoicesTab!.trigger('click');
        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { type: 'invoice' },
            expect.any(Object),
        );
    });

    it('filters by status and calls router.get', async () => {
        const wrapper = mountComponent();
        const select = wrapper.find('select');
        await select.setValue('paid');
        expect(mockRouterGet).toHaveBeenCalledWith(
            '/invoices',
            { status: 'paid' },
            expect.any(Object),
        );
    });

    describe('status filter', () => {
        const optionLabels = (wrapper: ReturnType<typeof mountComponent>) =>
            wrapper.findAll('#status-filter option').map((o) => o.text());

        const clickTab = async (
            wrapper: ReturnType<typeof mountComponent>,
            label: string,
        ) => {
            await wrapper
                .findAll('button')
                .find((b) => b.text() === label)!
                .trigger('click');
        };

        it('offers every status on the All tab', () => {
            const wrapper = mountComponent();

            expect(optionLabels(wrapper)).toEqual([
                'All Statuses',
                'Draft',
                'Sent',
                'Accepted',
                'Partially Paid',
                'Paid',
                'Void',
            ]);
        });

        it('leaves Accepted out on the Invoices tab', () => {
            const wrapper = mountComponent({
                filters: { type: 'invoice', status: null },
            });

            expect(optionLabels(wrapper)).toEqual([
                'All Statuses',
                'Draft',
                'Sent',
                'Partially Paid',
                'Paid',
                'Void',
            ]);
        });

        it('leaves the paid statuses out on the Estimates tab', () => {
            const wrapper = mountComponent({
                filters: { type: 'estimate', status: null },
            });

            expect(optionLabels(wrapper)).toEqual([
                'All Statuses',
                'Draft',
                'Sent',
                'Accepted',
                'Void',
            ]);
        });

        it('swaps the options when the tab changes', async () => {
            const wrapper = mountComponent();

            await clickTab(wrapper, 'Estimates');

            expect(optionLabels(wrapper)).not.toContain('Paid');
            expect(optionLabels(wrapper)).toContain('Accepted');
        });

        it('drops a status the new tab does not have', async () => {
            const wrapper = mountComponent({
                filters: { type: 'invoice', status: 'paid' },
            });

            await clickTab(wrapper, 'Estimates');

            expect(mockRouterGet).toHaveBeenCalledWith(
                '/invoices',
                { type: 'estimate' },
                expect.any(Object),
            );
            expect(
                (wrapper.find('#status-filter').element as HTMLSelectElement)
                    .value,
            ).toBe('');
        });

        it('keeps a status the new tab also has', async () => {
            const wrapper = mountComponent({
                filters: { type: 'estimate', status: 'accepted' },
            });

            await clickTab(wrapper, 'All');

            expect(mockRouterGet).toHaveBeenCalledWith(
                '/invoices',
                { status: 'accepted' },
                expect.any(Object),
            );
        });
    });

    // Scoped to the table: the page's "Invoices" and "Estimates" tabs would
    // satisfy a page-wide match on their own.
    it('leaves the type badge off an invoice, whose number already says so', () => {
        const inv = makeInvoice({ type: 'invoice' });
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([inv]),
        });
        expect(wrapper.find('tbody').text()).not.toContain('Invoice');
    });

    it('renders type badge for estimate', () => {
        const inv = makeInvoice({ type: 'estimate' });
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([inv]),
        });
        expect(wrapper.find('tbody').text()).toContain('Estimate');
    });

    // Convert, Edit, Delete and the public View all act on one document, so
    // they live on that document's page now. The list keeps only the two that
    // are useful without opening anything.
    it('leaves per-document actions to the document page', () => {
        const invoice = makeInvoice({ id: 1, type: 'invoice' });
        const estimate = makeInvoice({ id: 2, type: 'estimate' });
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([invoice, estimate]),
        });

        const labels = [
            ...wrapper.findAll('button'),
            ...wrapper.findAll('a'),
        ].map((el) => el.text());

        expect(labels).not.toContain('Convert');
        expect(labels).not.toContain('Edit');
        expect(labels).not.toContain('Delete');
        expect(labels).not.toContain('View');
    });

    // The list used to delete optimistically, which is why it still carries
    // the focus-restoring scroll region. Deleting now happens on the document's
    // own page, where the server redirects here afterwards, so nothing on this
    // page should be able to destroy a row.
    it('never deletes from the list', async () => {
        const inv = makeInvoice({ id: 5 });
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([inv]),
        });

        expect(wrapper.find('[data-testid="confirm-modal"]').exists()).toBe(
            false,
        );

        for (const button of wrapper.findAll('button')) {
            await button.trigger('click');
        }

        expect(mockOptimistic).not.toHaveBeenCalled();
        expect(mockOptimisticDelete).not.toHaveBeenCalled();
        expect(mockRouterDelete).not.toHaveBeenCalled();
    });

    it('links to the duplicate form instead of posting', async () => {
        const inv = makeInvoice({ id: 3 });
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([inv]),
        });
        const dupLink = wrapper
            .findAll('a')
            .find((a) => a.text() === 'Duplicate');

        expect(dupLink?.attributes('href')).toBe('/invoices/3/duplicate');
        // Duplicating must not mutate anything — it only opens a form.
        expect(mockRouterPost).not.toHaveBeenCalled();
    });

    it('shows pagination when multiple pages', () => {
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([], { last_page: 3, total: 45 }),
        });
        expect(wrapper.text()).toContain('Showing page');
    });

    it('hides pagination for single page', () => {
        const wrapper = mountComponent();
        expect(wrapper.text()).not.toContain('Showing page');
    });

    it('renders create links', () => {
        const wrapper = mountComponent();
        const links = wrapper.findAll('a');
        const createInvoice = links.find(
            (a) => a.attributes('href') === '/invoices/create',
        );
        const createEstimate = links.find(
            (a) => a.attributes('href') === '/estimates/create',
        );
        expect(createInvoice).toBeTruthy();
        expect(createEstimate).toBeTruthy();
    });

    it('offers drafting with AI next to Create Invoice once it is available', () => {
        expect(mountComponent().text()).not.toContain('Draft with AI');
        expect(mountComponent({ aiDrafting: true }).text()).toContain(
            'Draft with AI',
        );
    });

    it('puts the create actions in the header, telling them about AI drafting', () => {
        const actions = (aiDrafting: boolean) =>
            mountComponent({ aiDrafting }).findComponent({
                name: 'CreateDocumentActions',
            });

        expect(actions(false).props('aiDrafting')).toBe(false);
        expect(actions(true).props('aiDrafting')).toBe(true);
    });

    it('links Trash from under the list, saying how much is in it', () => {
        const wrapper = mountComponent({ trashedCount: 3 });
        const link = wrapper.get('a[href="/invoices/trash"]');

        expect(link.text()).toBe('Open Trash');
        expect(link.element.closest('p')?.textContent).toMatch(
            /3 deleted documents\s*·\s*Open Trash/,
        );
        // Under the list, not in the header beside the create actions.
        expect(
            wrapper
                .get('[aria-label="Invoices and estimates list"]')
                .element.compareDocumentPosition(link.element) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
    });

    it('says one deleted document, not one documents', () => {
        expect(mountComponent({ trashedCount: 1 }).text()).toMatch(
            /1 deleted document\s*·/,
        );
    });

    it('leaves Trash out while it is empty', () => {
        const wrapper = mountComponent({ trashedCount: 0 });

        expect(wrapper.find('a[href="/invoices/trash"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('deleted document');
    });

    it('opens the document from its number, and keeps the PDF on the row', () => {
        const inv = makeInvoice({ id: 7, ulid: 'TESTULID123' });
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([inv]),
        });
        const links = wrapper.findAll('a');

        expect(links.some((a) => a.attributes('href') === '/invoices/7')).toBe(
            true,
        );
        // The signed-in download: the public PDF route needs a signed share
        // link, and refused this one as "Invalid signature".
        expect(
            links.some((a) => a.attributes('href') === '/invoices/7/download'),
        ).toBe(true);
        // The edit form is reached through the document, not from the row.
        expect(
            links.some((a) => a.attributes('href') === '/invoices/7/edit'),
        ).toBe(false);
    });

    it('downloads an estimate PDF through the same signed-in route', () => {
        const est = makeInvoice({
            id: 9,
            type: 'estimate',
            ulid: 'EST_ULID_123',
        });
        const wrapper = mountComponent({
            invoices: makePaginatedInvoices([est]),
        });
        const pdfLink = wrapper.findAll('a').find((a) => a.text() === 'PDF');
        expect(pdfLink!.attributes('href')).toBe('/invoices/9/download');
    });
});
