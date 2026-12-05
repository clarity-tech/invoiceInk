import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

const { pageState } = vi.hoisted(() => ({
    pageState: {
        current: null as { props: Record<string, unknown> } | null,
    },
}));

vi.mock('@inertiajs/vue3', () => ({
    Link: {
        name: 'Link',
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
    usePage: () => pageState.current,
}));

vi.mock('@/routes/invoices', () => ({
    create: { url: () => '/invoices/create' },
}));

vi.mock('@/routes/estimates', () => ({
    create: { url: () => '/estimates/create' },
}));

import CreateDocumentActions from '@/Components/Invoice/CreateDocumentActions.vue';

function withPermissions(permissions: string[]) {
    pageState.current = reactive({
        props: {
            auth: { currentTeam: { role: 'member', permissions } },
        },
    });
}

function mountActions(aiDrafting = true) {
    return mount(CreateDocumentActions, {
        props: { aiDrafting },
        attachTo: document.body,
        global: {
            stubs: {
                DraftFromDocumentDialog: {
                    name: 'DraftFromDocumentDialog',
                    props: ['show', 'type'],
                    emits: ['close'],
                    template:
                        '<div v-if="show" data-testid="draft-dialog">{{ type }}</div>',
                },
            },
        },
    });
}

type Wrapper = ReturnType<typeof mountActions>;

const trigger = (wrapper: Wrapper) =>
    wrapper.get('button[aria-label="More ways to create"]');

/** The menu is teleported to <body>, so it is looked up there. */
const menu = () => document.querySelector<HTMLElement>('[role="menu"]');

const items = () =>
    Array.from(document.querySelectorAll<HTMLElement>('[role="menuitem"]'));

async function openMenu(wrapper: Wrapper) {
    await trigger(wrapper).trigger('click');
    await flushPromises();
}

beforeEach(() => withPermissions(['*']));

afterEach(() => {
    document.body.innerHTML = '';
});

describe('CreateDocumentActions', () => {
    it('makes New invoice the one primary action', () => {
        const wrapper = mountActions();

        const primary = wrapper.get('a[href="/invoices/create"]');
        expect(primary.text()).toBe('New invoice');
        expect(primary.classes()).toContain('bg-primary');
        // Nothing on the bar is the old green.
        expect(wrapper.find('.bg-success').exists()).toBe(false);
        // Trash is linked from under the list, not among the create actions.
        expect(wrapper.text()).not.toContain('Trash');
    });

    it('dresses the menu trigger as the chevron half of the primary', () => {
        const button = trigger(mountActions());

        expect(button.classes()).toContain('bg-primary');
        expect(button.classes()).toContain('rounded-l-none');
        // A split button's chevron, not the menu's usual "⋯".
        expect(button.find('svg').classes()).toContain('lucide-chevron-down');
        expect(button.find('svg').attributes('aria-hidden')).toBe('true');
    });

    it('keeps the other ways to create in the menu until it is opened', async () => {
        const wrapper = mountActions();

        expect(menu()).toBeNull();
        expect(trigger(wrapper).attributes('aria-haspopup')).toBe('menu');

        await openMenu(wrapper);

        expect(trigger(wrapper).attributes('aria-expanded')).toBe('true');
        expect(items().map((item) => item.textContent?.trim())).toEqual([
            'New estimate',
            expect.stringMatching(/^Draft with AI/),
        ]);
    });

    it('leaves Draft with AI out of the menu when AI drafting is off', async () => {
        const wrapper = mountActions(false);

        await openMenu(wrapper);

        expect(items()).toHaveLength(1);
        expect(menu()?.textContent).not.toContain('Draft with AI');
    });

    it('shows nothing to someone who cannot create', () => {
        withPermissions(['view']);
        const wrapper = mountActions();

        expect(wrapper.find('a').exists()).toBe(false);
        expect(wrapper.find('a[href="/invoices/create"]').exists()).toBe(false);
        expect(wrapper.find('[aria-haspopup="menu"]').exists()).toBe(false);
        expect(
            wrapper.findComponent({ name: 'DraftFromDocumentDialog' }).exists(),
        ).toBe(false);
    });

    it('links New estimate, so it can open in a new tab', async () => {
        const wrapper = mountActions();

        await openMenu(wrapper);
        const estimate = items()[0];

        expect(estimate.tagName).toBe('A');
        expect(estimate.getAttribute('href')).toBe('/estimates/create');
    });

    it('opens the AI draft dialog for an invoice, with focus back on the trigger', async () => {
        const wrapper = mountActions();

        await openMenu(wrapper);
        items()[1].click();
        await flushPromises();

        expect(menu()).toBeNull();
        // Teleported to <body>, like the menu.
        expect(
            document.querySelector('[data-testid="draft-dialog"]')?.textContent,
        ).toBe('invoice');
        // The dialog hands focus back to what had it when it opened; the
        // menu item is gone by then, so the trigger must have it.
        expect(document.activeElement).toBe(trigger(wrapper).element);
    });

    it('names the AI item by its label alone', async () => {
        const wrapper = mountActions();

        await openMenu(wrapper);
        const item = items()[1];
        const hint = document.getElementById(
            item.getAttribute('aria-describedby')!,
        );

        expect(hint?.textContent?.trim()).toBe(
            'Fill in an invoice from a message, PDF or photo',
        );
        expect(hint?.getAttribute('aria-hidden')).toBe('true');
    });
});
