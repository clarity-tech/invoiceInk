import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import type { useInky as UseInky } from '@/composables/useInky';
import type AppLayoutComponent from '@/Layouts/AppLayout.vue';
import type NavigationMenuComponent from '@/Layouts/NavigationMenu.vue';

const { pageState } = vi.hoisted(() => ({
    pageState: {
        current: null as {
            component: string;
            props: Record<string, unknown>;
            url: string;
        } | null,
    },
}));

vi.mock('@inertiajs/vue3', () => ({
    Link: {
        name: 'Link',
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
    Head: { template: '<div />' },
    Form: { template: '<form><slot /></form>' },
    router: {
        post: vi.fn(),
        put: vi.fn(),
        get: vi.fn(),
        on: vi.fn(),
        flushAll: vi.fn(),
    },
    usePage: () => pageState.current,
}));

vi.mock('@/routes', () => ({
    dashboard: { url: () => '/dashboard' },
    logout: { url: () => '/logout' },
}));
vi.mock('@/routes/customers', () => ({ index: { url: () => '/customers' } }));
vi.mock('@/routes/invoices', () => ({
    index: { url: () => '/invoices' },
    create: { url: () => '/invoices/create' },
}));
vi.mock('@/routes/estimates', () => ({
    create: { url: () => '/estimates/create' },
}));
vi.mock('@/routes/organizations', () => ({
    index: { url: () => '/organizations' },
}));
vi.mock('@/routes/profile', () => ({ show: { url: () => '/user/profile' } }));
vi.mock('@/routes/settings', () => ({ index: { url: () => '/settings' } }));
vi.mock('@/routes/current-team', () => ({
    update: { url: () => '/current-team' },
}));
vi.mock('@/routes/teams', () => ({ create: { url: () => '/teams/create' } }));

function setPage(ai: boolean | undefined) {
    pageState.current = reactive({
        component: 'Dashboard',
        url: '/dashboard',
        props: {
            auth: {
                user: {
                    id: 1,
                    name: 'Test User',
                    email: 'test@test.test',
                    profile_photo_url: 'https://example.test/photo.jpg',
                    all_teams: [{ id: 1, name: 'Team', company_name: null }],
                },
                currentTeam: {
                    id: 1,
                    name: 'Team',
                    company_name: null,
                    role: 'owner',
                    permissions: ['*'],
                    ...(ai === undefined ? {} : { ai }),
                },
            },
            flash: { success: null, error: null, message: null },
        },
    });
}

let useInky: typeof UseInky;
let NavigationMenu: typeof NavigationMenuComponent;
let AppLayout: typeof AppLayoutComponent;

beforeEach(async () => {
    window.localStorage.clear();
    vi.resetModules();
    ({ useInky } = await import('@/composables/useInky'));
    ({ default: NavigationMenu } =
        await import('@/Layouts/NavigationMenu.vue'));
    ({ default: AppLayout } = await import('@/Layouts/AppLayout.vue'));
});

describe('NavigationMenu: the Inky launcher', () => {
    it('has an Ask Inky button in the bar, and a round one on the tab bar, when AI is on', () => {
        setPage(true);

        const wrapper = mount(NavigationMenu);
        const launchers = wrapper.findAll('[data-inky-launcher]');

        expect(launchers).toHaveLength(2);
        expect(
            launchers.every((l) => l.attributes('aria-label') === 'Ask Inky'),
        ).toBe(true);
        expect(wrapper.text()).toContain('Ask Inky');

        // The phone one rides on the tab bar, so it leaves with it.
        expect(
            wrapper.find('[data-tab-bar] [data-inky-launcher]').exists(),
        ).toBe(true);
    });

    it.each([
        ['off', false],
        ['not offered', undefined],
    ])('has none when AI is %s', (_label, ai) => {
        setPage(ai);

        const wrapper = mount(NavigationMenu);

        expect(wrapper.find('[data-inky-launcher]').exists()).toBe(false);
    });

    it('has no phone button on a page with its own bar along the bottom', () => {
        setPage(true);

        const wrapper = mount(NavigationMenu, { props: { hideTabBar: true } });

        expect(wrapper.findAll('[data-inky-launcher]')).toHaveLength(1);
    });

    it('opens the panel, and the round button gives way to it', async () => {
        setPage(true);

        const wrapper = mount(NavigationMenu);
        const inky = useInky();

        await wrapper
            .find('nav > div button[data-inky-launcher]')
            .trigger('click');

        expect(inky.state.open).toBe(true);
        expect(
            wrapper
                .find('nav > div button[data-inky-launcher]')
                .attributes('aria-expanded'),
        ).toBe('true');
        expect(
            wrapper.find('[data-tab-bar] [data-inky-launcher]').exists(),
        ).toBe(false);
    });
});

describe('AppLayout: the Inky panel', () => {
    const stubs = {
        NavigationMenu: true,
        FlashMessages: true,
        NetworkErrorNotice: true,
        InstallBanner: true,
    };

    it('is mounted when AI is on, and the page makes room for it while open', async () => {
        setPage(true);

        const wrapper = mount(AppLayout, { global: { stubs } });

        expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
        expect(wrapper.classes()).not.toContain('xl:pr-105');

        useInky().open();
        await flushPromises();

        expect(
            wrapper.find('[role="dialog"][aria-label="Inky"]').exists(),
        ).toBe(true);
        expect(wrapper.classes()).toContain('xl:pr-105');
    });

    it('is never mounted when AI is off, even if it was left open', async () => {
        window.localStorage.setItem('inky.open', '1');
        vi.resetModules();
        ({ default: AppLayout } = await import('@/Layouts/AppLayout.vue'));
        setPage(false);

        const wrapper = mount(AppLayout, { global: { stubs } });

        expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
        expect(wrapper.classes()).not.toContain('xl:pr-105');
    });
});
