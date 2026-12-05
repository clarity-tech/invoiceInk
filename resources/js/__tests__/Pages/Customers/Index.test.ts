import { flushPromises, mount } from '@vue/test-utils';
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { makeCustomer, makeLocation, makeContact } from '../../helpers';

const {
    mockPost,
    mockPut,
    mockRouterGet,
    mockRouterPost,
    mockRouterDelete,
    mockRouterReload,
    mockOptimisticDelete,
    mockOptimistic,
    mockReset,
    mockClearErrors,
} = vi.hoisted(() => {
    const mockOptimisticDelete = vi.fn();
    return {
        mockPost: vi.fn(),
        mockPut: vi.fn(),
        mockRouterGet: vi.fn(),
        mockRouterPost: vi.fn(),
        mockRouterDelete: vi.fn(),
        mockRouterReload: vi.fn(),
        mockOptimisticDelete,
        mockOptimistic: vi
            .fn()
            .mockReturnValue({ delete: mockOptimisticDelete }),
        mockReset: vi.fn(),
        mockClearErrors: vi.fn(),
    };
});

vi.mock('@inertiajs/vue3', () => ({
    useForm: (initial: Record<string, unknown>) => {
        const data = { ...initial };
        return new Proxy(data, {
            get(target, prop) {
                if (prop === 'post') return mockPost;
                if (prop === 'put') return mockPut;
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

import CustomersIndex from '@/Pages/Customers/Index.vue';

type CustomerWithCount = ReturnType<typeof makeCustomer> & {
    locations_count: number;
};

function makeCustomerWithCount(overrides = {}): CustomerWithCount {
    return {
        ...makeCustomer(overrides),
        locations_count: 0,
    } as CustomerWithCount;
}

function makePaginatedCustomers(
    data: CustomerWithCount[] = [],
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
            { url: '/customers?page=1', label: '1', active: true },
            { url: null, label: 'Next &raquo;', active: false },
        ],
        ...overrides,
    };
}

const defaultProps = () => ({
    customers: makePaginatedCustomers(),
    currencies: { INR: 'Indian Rupee', USD: 'US Dollar', EUR: 'Euro' },
    countries: { IN: '🇮🇳 India', US: '🇺🇸 United States' },
    countryNames: { IN: 'India', US: 'United States' },
    taxLabels: { IN: 'GSTIN', US: 'EIN' },
    indianStates: {},
    gstTreatments: {},
    filters: { search: '' },
});

/** The form loads on first use (useLazyDialog); wait for it, as a click does. */
async function settleLazyDialogs() {
    await vi.dynamicImportSettled();
    await flushPromises();
}

function mountComponent(propsOverride = {}) {
    return mount(CustomersIndex, {
        props: { ...defaultProps(), ...propsOverride },
        global: {
            stubs: {
                AppLayout: {
                    template: '<div><slot name="header" /><slot /></div>',
                },
                CustomerForm: {
                    // Named so findComponent({ name }) can return a typed
                    // wrapper; a CSS selector yields WrapperLike, which has no vm.
                    name: 'CustomerForm',
                    template: '<div data-testid="customer-form" />',
                    props: ['form', 'currencies', 'countries', 'isEditing'],
                    emits: ['submit', 'cancel'],
                },
                ConfirmationModal: {
                    template:
                        '<div v-if="show" data-testid="confirm-modal"><button data-testid="confirm-btn" @click="$emit(\'confirm\')">Confirm</button></div>',
                    props: [
                        'show',
                        'title',
                        'message',
                        'confirmLabel',
                        'destructive',
                    ],
                    emits: ['confirm', 'cancel'],
                },
                Teleport: { template: '<div><slot /></div>' },
            },
        },
    });
}

describe('Customers/Index', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('renders page title', () => {
        const wrapper = mountComponent();
        expect(wrapper.text()).toContain('Customers');
    });

    it('renders customer list', () => {
        const c = makeCustomerWithCount({
            id: 1,
            name: 'ACME Corp',
            phone: '+919812345678',
            formatted_phone: '+91 98123 45678',
        });
        const wrapper = mountComponent({
            customers: makePaginatedCustomers([c]),
        });
        expect(wrapper.text()).toContain('ACME Corp');
        expect(wrapper.text()).toContain('+91 98123 45678');
    });

    it('shows primary email', () => {
        const c = makeCustomerWithCount({
            emails: [makeContact({ email: 'billing@acme.test' })],
        });
        const wrapper = mountComponent({
            customers: makePaginatedCustomers([c]),
        });
        expect(wrapper.text()).toContain('billing@acme.test');
    });

    it('shows location summary from primary_location', () => {
        const c = makeCustomerWithCount({
            primary_location: makeLocation({
                city: 'Mumbai',
                state: 'Maharashtra',
            }),
        });
        const wrapper = mountComponent({
            customers: makePaginatedCustomers([c]),
        });
        expect(wrapper.text()).toContain('Mumbai, Maharashtra');
    });

    it('shows empty state when no customers', () => {
        const wrapper = mountComponent();
        expect(wrapper.text()).toContain('No customers yet');
        expect(wrapper.text()).toContain('Add your first customer');
    });

    // Search runs on the server so it spans every page, not just the ten rows
    // the current page holds. The component's job is to issue one debounced
    // request, not to filter rows itself.
    it('issues a debounced server-side search request', async () => {
        vi.useFakeTimers();

        try {
            const c1 = makeCustomerWithCount({ id: 1, name: 'Alpha Inc' });
            const wrapper = mountComponent({
                customers: makePaginatedCustomers([c1]),
            });

            await wrapper.find('input[type="text"]').setValue('Alpha');

            // Still inside the debounce window: nothing sent yet.
            expect(mockRouterGet).not.toHaveBeenCalled();

            vi.advanceTimersByTime(300);

            expect(mockRouterGet).toHaveBeenCalledWith(
                '/customers',
                { search: 'Alpha' },
                expect.objectContaining({
                    preserveState: true,
                    replace: true,
                }),
            );
        } finally {
            vi.useRealTimers();
        }
    });

    it('collapses a burst of keystrokes into a single request', async () => {
        vi.useFakeTimers();

        try {
            const wrapper = mountComponent();
            const input = wrapper.find('input[type="text"]');

            await input.setValue('A');
            await input.setValue('Al');
            await input.setValue('Alp');

            vi.advanceTimersByTime(300);

            expect(mockRouterGet).toHaveBeenCalledTimes(1);
            expect(mockRouterGet).toHaveBeenCalledWith(
                '/customers',
                { search: 'Alp' },
                expect.anything(),
            );
        } finally {
            vi.useRealTimers();
        }
    });

    it('shows no results message when a search returns nothing', () => {
        // The server has already filtered and come back empty; the component
        // distinguishes "no matches" from "no customers yet" via filters.search.
        const wrapper = mountComponent({
            customers: makePaginatedCustomers([]),
            filters: { search: 'zzzznotfound' },
        });

        expect(wrapper.text()).toContain('No results found');
    });

    // Inertia reuses the component for same-page visits, so setup does not re-run.
    // Navigating back to an unfiltered /customers must clear the box rather than
    // leaving a stale term above a full, unfiltered list.
    it('clears the search box when the server reports no active search', async () => {
        const wrapper = mountComponent({
            customers: makePaginatedCustomers([]),
            filters: { search: 'Alpha' },
        });

        const input = wrapper.find('input[type="text"]');
        expect((input.element as HTMLInputElement).value).toBe('Alpha');

        await wrapper.setProps({
            customers: makePaginatedCustomers([
                makeCustomerWithCount({ id: 1, name: 'Beta Corp' }),
            ]),
            filters: { search: '' },
        });

        expect((input.element as HTMLInputElement).value).toBe('');
        expect(wrapper.text()).toContain('Beta Corp');
    });

    it('does not re-request when the box is synced from server props', async () => {
        vi.useFakeTimers();

        try {
            const wrapper = mountComponent({ filters: { search: 'Alpha' } });

            await wrapper.setProps({ filters: { search: '' } });
            vi.advanceTimersByTime(300);

            // The sync is not a user edit, so it must not bounce a request back.
            expect(mockRouterGet).not.toHaveBeenCalled();
        } finally {
            vi.useRealTimers();
        }
    });

    it('opens create form on Add Customer click', async () => {
        const wrapper = mountComponent();
        const addBtn = wrapper
            .findAll('button')
            .find((b) => b.text() === 'Add Customer');
        await addBtn!.trigger('click');
        await settleLazyDialogs();
        expect(wrapper.find('[data-testid="customer-form"]').exists()).toBe(
            true,
        );
    });

    it('keeps scroll only on validation errors when creating', async () => {
        // Creating redirects to the customer detail page, so preserving scroll
        // unconditionally would carry the listing's offset onto a new page.
        const wrapper = mountComponent();
        const addBtn = wrapper
            .findAll('button')
            .find((b) => b.text() === 'Add Customer');
        await addBtn!.trigger('click');
        await settleLazyDialogs();

        // findComponent() with a CSS selector returns WrapperLike, which has no
        // `vm`. CustomerForm is an inline stub here, so there is no component
        // binding to pass -- matching on its name gives a typed wrapper.
        await wrapper
            .findComponent({ name: 'CustomerForm' })
            .vm.$emit('submit');

        expect(mockPost).toHaveBeenCalledWith(
            '/customers',
            expect.objectContaining({ preserveScroll: 'errors' }),
        );
    });

    it('opens edit form on Edit click', async () => {
        const c = makeCustomerWithCount({ id: 1, name: 'Edit Me' });
        const wrapper = mountComponent({
            customers: makePaginatedCustomers([c]),
        });

        const editBtn = wrapper
            .findAll('button')
            .find((b) => b.text() === 'Edit');
        await editBtn!.trigger('click');
        await settleLazyDialogs();

        expect(wrapper.find('[data-testid="customer-form"]').exists()).toBe(
            true,
        );
    });

    it('opens delete confirmation modal', async () => {
        const c = makeCustomerWithCount({ id: 1 });
        const wrapper = mountComponent({
            customers: makePaginatedCustomers([c]),
        });

        const deleteBtn = wrapper
            .findAll('button')
            .find((b) => b.text() === 'Delete');
        await deleteBtn!.trigger('click');

        expect(wrapper.find('[data-testid="confirm-modal"]').exists()).toBe(
            true,
        );
    });

    it('calls optimistic delete on confirm', async () => {
        const c = makeCustomerWithCount({ id: 42 });
        const wrapper = mountComponent({
            customers: makePaginatedCustomers([c]),
        });

        const deleteBtn = wrapper
            .findAll('button')
            .find((b) => b.text() === 'Delete');
        await deleteBtn!.trigger('click');

        const confirmBtn = wrapper.find('[data-testid="confirm-btn"]');
        await confirmBtn.trigger('click');

        expect(mockOptimistic).toHaveBeenCalled();
        expect(mockOptimisticDelete).toHaveBeenCalledWith(
            '/customers/42',
            expect.any(Object),
        );
    });

    it('shows pagination when multiple pages', () => {
        const wrapper = mountComponent({
            customers: makePaginatedCustomers([], { last_page: 3, total: 45 }),
        });
        expect(wrapper.text()).toContain('Showing page');
    });

    it('hides pagination for single page', () => {
        const wrapper = mountComponent();
        expect(wrapper.text()).not.toContain('Showing page');
    });

    it('shows currency for each customer', () => {
        const c = makeCustomerWithCount({ currency: 'USD' });
        const wrapper = mountComponent({
            customers: makePaginatedCustomers([c]),
        });
        expect(wrapper.text()).toContain('USD');
    });

    it('links Trash from under the list, saying how many are in it', () => {
        const wrapper = mountComponent({ trashedCount: 2 });
        const link = wrapper.get('a[href="/customers/trash"]');

        expect(link.text()).toBe('Open Trash');
        expect(link.element.closest('p')?.textContent).toMatch(
            /2 deleted customers\s*·\s*Open Trash/,
        );
        // Not beside Add Customer in the header any more.
        expect(wrapper.findAll('a[href="/customers/trash"]')).toHaveLength(1);
    });

    it('says one deleted customer, not one customers', () => {
        expect(mountComponent({ trashedCount: 1 }).text()).toMatch(
            /1 deleted customer\s*·/,
        );
    });

    it('leaves Trash out while it is empty', () => {
        const wrapper = mountComponent({ trashedCount: 0 });

        expect(wrapper.find('a[href="/customers/trash"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('deleted customer');
    });

    it('counts a deleted customer into Trash as its row goes', async () => {
        const c = makeCustomerWithCount({ id: 42 });
        const wrapper = mountComponent({
            customers: makePaginatedCustomers([c]),
            trashedCount: 0,
        });

        await wrapper
            .findAll('button')
            .find((b) => b.text() === 'Delete')!
            .trigger('click');
        await wrapper.find('[data-testid="confirm-btn"]').trigger('click');

        const update = mockOptimistic.mock.calls.at(-1)![0];
        const next = update({
            customers: makePaginatedCustomers([c]),
            trashedCount: 0,
        });

        expect(next.customers.data).toHaveLength(0);
        expect(next.trashedCount).toBe(1);
    });
});
