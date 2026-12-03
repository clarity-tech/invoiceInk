import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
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
    trash: { url: () => '/invoices/trash' },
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
        global: {
            stubs: {
                AiDraftButton: {
                    name: 'AiDraftButton',
                    props: ['type'],
                    template: '<button type="button">Draft with AI</button>',
                },
            },
        },
    });
}

beforeEach(() => withPermissions(['*']));

describe('CreateDocumentActions', () => {
    it('makes Create Invoice the only filled button', () => {
        const wrapper = mountActions();

        const invoice = wrapper.get('a[href="/invoices/create"]');
        expect(invoice.text()).toBe('Create Invoice');
        expect(invoice.classes()).toContain('bg-primary');

        const filled = wrapper
            .findAll('a, button')
            .filter((el) =>
                /\bbg-(primary|success)\b/.test(el.classes().join(' ')),
            );
        expect(filled).toHaveLength(1);
    });

    it('steps Create Estimate down to an outline button', () => {
        const estimate = mountActions().get('a[href="/estimates/create"]');

        expect(estimate.text()).toBe('Create Estimate');
        expect(estimate.classes()).toContain('border');
        expect(estimate.classes()).not.toContain('bg-success');
    });

    it('keeps Draft with AI in view when AI drafting is on', () => {
        expect(
            mountActions(true)
                .findComponent({ name: 'AiDraftButton' })
                .exists(),
        ).toBe(true);
        expect(
            mountActions(false)
                .findComponent({ name: 'AiDraftButton' })
                .exists(),
        ).toBe(false);
    });

    it('puts the create actions after Trash, the primary last', () => {
        const order = mountActions()
            .findAll('a, button')
            .map((el) => el.text());

        expect(order).toEqual([
            'Trash',
            'Create Estimate',
            'Draft with AI',
            'Create Invoice',
        ]);
    });

    it('shows only Trash to someone who cannot create', () => {
        withPermissions(['view']);
        const wrapper = mountActions();

        expect(wrapper.get('a[href="/invoices/trash"]').text()).toBe('Trash');
        expect(wrapper.find('a[href="/invoices/create"]').exists()).toBe(false);
        expect(wrapper.find('a[href="/estimates/create"]').exists()).toBe(
            false,
        );
        expect(wrapper.findComponent({ name: 'AiDraftButton' }).exists()).toBe(
            false,
        );
    });
});
