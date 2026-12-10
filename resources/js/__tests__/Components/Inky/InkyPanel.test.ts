import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import {
    controllableStream,
    failure,
    frame,
    jsonResponse,
    streamOf,
} from '../../inkyHelpers';
import type { useInky as UseInky } from '@/composables/useInky';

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
    usePage: () => pageState.current,
    Link: {
        name: 'Link',
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
}));

const fetchMock = vi.fn();

function setPage(
    component: string,
    props: Record<string, unknown> = {},
    team: Record<string, unknown> = { id: 10, ai: true },
) {
    pageState.current = reactive({
        component,
        url: '/',
        props: {
            auth: { user: { id: 1 }, currentTeam: team },
            ...props,
        },
    });
}

let wrapper: VueWrapper | null = null;
let inky: ReturnType<typeof UseInky>;

/** The panel and its state, loaded fresh: the state is module-wide. */
async function mountPanel(open = true) {
    vi.resetModules();

    const { useInky } = await import('@/composables/useInky');
    const { default: InkyPanel } =
        await import('@/Components/Inky/InkyPanel.vue');

    inky = useInky();

    if (open) {
        inky.open();
    }

    wrapper = mount(InkyPanel, { attachTo: document.body });
    await flushPromises();

    return wrapper;
}

function textarea() {
    return wrapper!.find('textarea').element as HTMLTextAreaElement;
}

async function type(text: string) {
    await wrapper!.find('textarea').setValue(text);
}

function button(label: string) {
    return wrapper!.find(`button[aria-label="${label}"]`);
}

beforeEach(() => {
    fetchMock.mockReset();
    vi.stubGlobal('fetch', fetchMock);
    window.localStorage.clear();
    setPage('Dashboard', { stats: {} });
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('InkyPanel: opening', () => {
    it('is not there while closed', async () => {
        await mountPanel(false);

        expect(wrapper!.find('[role="dialog"]').exists()).toBe(false);
    });

    it('is a dialog named Inky, and puts focus in the input when it opens', async () => {
        await mountPanel(false);

        inky.open();
        await flushPromises();

        const dialog = wrapper!.find('[role="dialog"]');

        expect(dialog.attributes('aria-label')).toBe('Inky');
        expect(document.activeElement).toBe(textarea());
    });

    it('does not take focus when it is built again for the next page', async () => {
        await mountPanel(true);

        expect(document.activeElement).not.toBe(textarea());
    });

    it('closes on Esc, and the close button, and gives focus back', async () => {
        document.body.insertAdjacentHTML(
            'beforeend',
            '<button data-inky-launcher id="launcher">Ask</button>',
        );
        document.getElementById('launcher')!.focus();
        await mountPanel(false);
        inky.open();
        await flushPromises();

        await wrapper!.find('textarea').trigger('keydown', { key: 'Escape' });
        await flushPromises();

        expect(inky.state.open).toBe(false);
        expect(document.activeElement?.id).toBe('launcher');

        inky.open();
        await flushPromises();
        await button('Close Inky').trigger('click');

        expect(inky.state.open).toBe(false);
    });

    it('toggles on Ctrl+J', async () => {
        await mountPanel(false);

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'j', ctrlKey: true }),
        );
        await flushPromises();

        expect(wrapper!.find('[role="dialog"]').exists()).toBe(true);
    });

    it('names the conversation in its header once there is one', async () => {
        await mountPanel();
        inky.state.title = 'Overdue invoices';
        await flushPromises();

        expect(wrapper!.find('header').text()).toContain('Overdue invoices');
    });
});

describe('InkyPanel: the empty state', () => {
    it('introduces itself and offers starters for the dashboard', async () => {
        await mountPanel();

        const empty = wrapper!.find('[data-inky-empty]');

        expect(empty.text()).toContain(
            'Ask about your invoices, customers and payments. I read your data; I never change it.',
        );
        expect(empty.findAll('button').map((b) => b.text())).toEqual([
            "What's overdue, and who should I chase first?",
            'How did the last six months compare?',
        ]);
    });

    it('offers different starters on an invoice, and says what it is looking at', async () => {
        setPage('Invoices/Show', {
            invoice: { id: 12, invoice_number: 'INV-26001', customer_id: 3 },
        });
        await mountPanel();

        expect(wrapper!.find('[data-inky-empty]').text()).toContain(
            'Does this customer usually pay late?',
        );
        expect(wrapper!.find('[data-inky-context]').text()).toBe(
            'Looking at INV-26001',
        );
    });

    it('has no chip on a page with nothing to look at', async () => {
        setPage('Settings/Index');
        await mountPanel();

        expect(wrapper!.find('[data-inky-context]').exists()).toBe(false);
        expect(wrapper!.find('[data-inky-empty]').text()).toContain(
            "What's outstanding right now?",
        );
    });

    it('sends a starter when it is clicked, with the page it is on', async () => {
        setPage('Customers/Show', {
            customer: { id: 7, name: 'Corniche Labs' },
        });
        fetchMock.mockResolvedValue(
            streamOf(frame('done', { message_id: 'm1' })),
        );
        await mountPanel();

        await wrapper!.find('[data-inky-empty] button').trigger('click');
        await flushPromises();

        const body = JSON.parse(fetchMock.mock.calls[0][1].body);

        expect(body.message).toBe('How does this customer usually pay?');
        expect(body.context).toEqual({
            page: 'Customers/Show',
            invoice_id: null,
            customer_id: 7,
        });
    });
});

describe('InkyPanel: asking', () => {
    it('shows the answer as it streams, and the lookup it is making', async () => {
        const stream = controllableStream();

        fetchMock.mockResolvedValue(stream.response);
        await mountPanel();

        await type('Who is overdue?');
        await button('Send').trigger('click');
        await flushPromises();

        // Sent, nothing back yet.
        expect(wrapper!.text()).toContain('Who is overdue?');
        expect(wrapper!.find('[data-inky-working]').text()).toContain(
            'Thinking',
        );

        stream.push(frame('conversation', { id: 'c1', title: 'Overdue' }));
        stream.push(
            frame('status', {
                tool: 'overdue',
                label: 'Checking who is overdue…',
            }),
        );
        await flushPromises();

        expect(wrapper!.find('[data-inky-working]').text()).toContain(
            'Checking who is overdue…',
        );

        stream.push(frame('text', { delta: 'Acme owes **₹12,000**' }));
        await flushPromises();

        expect(wrapper!.find('[data-inky-working]').exists()).toBe(false);
        expect(wrapper!.find('[data-inky-reply]').text()).toContain(
            'Acme owes ₹12,000',
        );
        expect(wrapper!.find('[data-inky-reply] strong').text()).toBe(
            '₹12,000',
        );

        stream.push(frame('text', { delta: ' and is late.' }));
        stream.push(frame('done', { message_id: 'm1' }));
        await flushPromises();

        expect(wrapper!.find('[data-inky-reply]').text()).toContain(
            'Acme owes ₹12,000 and is late.',
        );
        // The composer is free again.
        expect(textarea().disabled).toBe(false);
    });

    it('draws a figure above the words that follow it', async () => {
        fetchMock.mockResolvedValue(
            streamOf(
                frame('figure', {
                    figure: {
                        id: 'f1',
                        kind: 'stat',
                        title: 'Overdue now',
                        note: null,
                        stats: [
                            {
                                label: 'Total',
                                value: { amount: 500000, currency: 'INR' },
                                tone: 'bad',
                                hint: null,
                            },
                        ],
                    },
                }),
                frame('text', { delta: 'Mostly Acme.' }),
                frame('done', { message_id: 'm1' }),
            ),
        );
        await mountPanel();

        await type('Overdue?');
        await wrapper!.find('form').trigger('submit');
        await flushPromises();

        const html = wrapper!.find('[data-inky-reply]').html();

        expect(html.indexOf('Overdue now')).toBeGreaterThan(-1);
        expect(html.indexOf('Overdue now')).toBeLessThan(
            html.indexOf('Mostly Acme.'),
        );
        expect(wrapper!.text()).toContain('₹5,000.00');
    });

    it('sends on Enter, and breaks the line on Shift+Enter', async () => {
        fetchMock.mockResolvedValue(
            streamOf(frame('done', { message_id: 'm1' })),
        );
        await mountPanel();

        await type('Hello');
        await wrapper!.find('textarea').trigger('keydown', {
            key: 'Enter',
            shiftKey: true,
        });
        await flushPromises();

        expect(fetchMock).not.toHaveBeenCalled();

        await wrapper!.find('textarea').trigger('keydown', { key: 'Enter' });
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(textarea().value).toBe('');
    });

    it('does not send while an input method is composing', async () => {
        await mountPanel();

        await type('にほん');
        await wrapper!.find('textarea').trigger('keydown', {
            key: 'Enter',
            isComposing: true,
        });

        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('will not send an empty message', async () => {
        await mountPanel();

        expect(button('Send').attributes('disabled')).toBeDefined();

        await type('   ');

        expect(button('Send').attributes('disabled')).toBeDefined();
    });

    it('blocks a message over 2,000 characters and counts them', async () => {
        await mountPanel();

        await type('x'.repeat(1850));
        expect(wrapper!.find('[data-inky-counter]').text()).toBe(
            '1,850 / 2,000',
        );
        expect(button('Send').attributes('disabled')).toBeUndefined();

        await type('x'.repeat(2001));
        expect(wrapper!.find('[data-inky-counter]').text()).toBe(
            '2,001 / 2,000',
        );
        expect(button('Send').attributes('disabled')).toBeDefined();

        await wrapper!.find('textarea').trigger('keydown', { key: 'Enter' });
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('shows no counter for a short message', async () => {
        await mountPanel();
        await type('short');

        expect(wrapper!.find('[data-inky-counter]').exists()).toBe(false);
    });

    it('renders what it is told as text, never as markup', async () => {
        fetchMock.mockResolvedValue(
            streamOf(
                frame('text', {
                    delta: '<img src=x onerror=alert(1)> and <script>alert(2)</script>\n\n- **<b>Acme</b>**',
                }),
                frame('done', { message_id: 'm1' }),
            ),
        );
        await mountPanel();

        await type('Hi');
        await button('Send').trigger('click');
        await flushPromises();

        const reply = wrapper!.find('[data-inky-reply]');

        expect(reply.find('img').exists()).toBe(false);
        expect(reply.find('script').exists()).toBe(false);
        expect(reply.find('b').exists()).toBe(false);
        expect(reply.text()).toContain('<img src=x onerror=alert(1)>');
        expect(reply.find('li strong').text()).toBe('<b>Acme</b>');
    });
});

describe('InkyPanel: Stop', () => {
    it('stops the answer and keeps what had come', async () => {
        let stream!: ReturnType<typeof controllableStream>;

        fetchMock.mockImplementation(
            async (_url: string, init: RequestInit) => {
                stream = controllableStream(init.signal as AbortSignal);

                return stream.response;
            },
        );
        await mountPanel();

        await type('Tell me everything');
        await button('Send').trigger('click');
        await flushPromises();

        // While it streams: Stop in place of Send, and the composer is shut.
        expect(button('Send').exists()).toBe(false);
        expect(textarea().disabled).toBe(true);

        stream.push(frame('text', { delta: 'Well, to begin' }));
        await flushPromises();
        await button('Stop').trigger('click');
        await flushPromises();

        const reply = wrapper!.find('[data-inky-reply]');

        expect(reply.text()).toContain('Well, to begin');
        expect(reply.text()).toContain('Stopped');
        expect(button('Stop').exists()).toBe(false);
        expect(textarea().disabled).toBe(false);
    });
});

describe('InkyPanel: when the request is refused', () => {
    it('shows the message of a 429 and puts the question back', async () => {
        fetchMock.mockResolvedValue(
            failure(429, { message: 'Slow down: ask again in a minute.' }),
        );
        await mountPanel();

        await type('Who is overdue?');
        await button('Send').trigger('click');
        await flushPromises();

        expect(wrapper!.find('[role="alert"]').text()).toContain(
            'Slow down: ask again in a minute.',
        );
        expect(textarea().value).toBe('Who is overdue?');
        expect(wrapper!.find('[data-inky-reply]').exists()).toBe(false);

        // And it can be dismissed.
        await button('Dismiss').trigger('click');

        expect(wrapper!.find('[role="alert"]').exists()).toBe(false);
    });

    it('shows an error event inside the answer', async () => {
        fetchMock.mockResolvedValue(
            streamOf(
                frame('text', { delta: 'I was saying' }),
                frame('error', { message: 'Inky could not finish.' }),
            ),
        );
        await mountPanel();

        await type('Hi');
        await button('Send').trigger('click');
        await flushPromises();

        const reply = wrapper!.find('[data-inky-reply]');

        expect(reply.text()).toContain('I was saying');
        expect(reply.find('[data-inky-error]').text()).toBe(
            'Inky could not finish.',
        );
    });
});

describe('InkyPanel: history and new chat', () => {
    const summary = {
        id: 'c1',
        title: 'Overdue invoices',
        updated_at: new Date().toISOString(),
    };

    it('lists past conversations and opens one', async () => {
        fetchMock.mockImplementation(async (url: string) =>
            url === '/inky/conversations'
                ? jsonResponse({ conversations: [summary] })
                : jsonResponse({
                      conversation: summary,
                      messages: [
                          {
                              id: 'm1',
                              role: 'user',
                              content: 'Who is late?',
                              figures: [],
                              created_at: summary.updated_at,
                          },
                          {
                              id: 'm2',
                              role: 'assistant',
                              content: 'Only Acme.',
                              figures: [],
                              created_at: summary.updated_at,
                          },
                      ],
                  }),
        );
        await mountPanel();

        await button('History').trigger('click');
        await flushPromises();

        const list = wrapper!.find('[aria-label="Past conversations"]');

        expect(list.text()).toContain('Overdue invoices');
        expect(list.text()).toContain('Today');

        await list.find('li button').trigger('click');
        await flushPromises();

        expect(
            wrapper!.find('[aria-label="Past conversations"]').exists(),
        ).toBe(false);
        expect(wrapper!.text()).toContain('Who is late?');
        expect(wrapper!.text()).toContain('Only Acme.');
        expect(wrapper!.find('header').text()).toContain('Overdue invoices');
    });

    it('asks before deleting, then deletes', async () => {
        fetchMock.mockImplementation(async (url: string, init?: RequestInit) =>
            init?.method === 'DELETE'
                ? {
                      ok: true,
                      status: 204,
                      headers: { get: () => null },
                      json: async () => ({}),
                  }
                : jsonResponse({ conversations: [summary] }),
        );
        await mountPanel();

        await button('History').trigger('click');
        await flushPromises();
        await wrapper!
            .find('button[aria-label="Delete Overdue invoices"]')
            .trigger('click');

        expect(
            fetchMock.mock.calls.some(([, init]) => init?.method === 'DELETE'),
        ).toBe(false);
        expect(wrapper!.text()).toContain('Delete this conversation?');

        const confirm = wrapper!
            .findAll('button')
            .find((b) => b.text() === 'Delete')!;

        await confirm.trigger('click');
        await flushPromises();

        const call = fetchMock.mock.calls.find(
            ([, init]) => init?.method === 'DELETE',
        )!;

        expect(call[0]).toBe('/inky/conversations/c1');
        expect(wrapper!.text()).toContain('No past conversations yet.');
    });

    it('says when the history could not be loaded', async () => {
        fetchMock.mockResolvedValue(failure(500));
        await mountPanel();

        await button('History').trigger('click');
        await flushPromises();

        expect(wrapper!.text()).toContain(
            'Past conversations could not be loaded.',
        );
    });

    it('starts over on New chat', async () => {
        fetchMock.mockResolvedValue(
            streamOf(
                frame('conversation', { id: 'c1', title: 'T' }),
                frame('text', { delta: 'An answer.' }),
                frame('done', { message_id: 'm1' }),
            ),
        );
        await mountPanel();

        // Nothing to start over from yet.
        expect(button('New chat').attributes('disabled')).toBeDefined();

        await type('Hi');
        await button('Send').trigger('click');
        await flushPromises();

        expect(wrapper!.text()).toContain('An answer.');

        await button('New chat').trigger('click');
        await flushPromises();

        expect(wrapper!.text()).not.toContain('An answer.');
        expect(wrapper!.find('[data-inky-empty]').exists()).toBe(true);
        expect(inky.state.conversationId).toBeNull();
    });
});

describe('InkyPanel: it lives on across pages', () => {
    it('picks a running answer up where it is when the panel is built again', async () => {
        const stream = controllableStream();

        fetchMock.mockResolvedValue(stream.response);
        await mountPanel();

        await type('Long question');
        await button('Send').trigger('click');
        await flushPromises();
        stream.push(frame('text', { delta: 'First half. ' }));
        await flushPromises();

        // A page change: the layout, and so the panel, is torn down and rebuilt.
        wrapper!.unmount();

        const { default: InkyPanel } =
            await import('@/Components/Inky/InkyPanel.vue');

        wrapper = mount(InkyPanel, { attachTo: document.body });
        await flushPromises();

        expect(wrapper.find('[data-inky-reply]').text()).toContain(
            'First half.',
        );

        stream.push(frame('text', { delta: 'Second half.' }));
        stream.push(frame('done', { message_id: 'm1' }));
        await flushPromises();

        expect(wrapper.find('[data-inky-reply]').text()).toContain(
            'First half. Second half.',
        );
        expect(inky.state.streaming).toBe(false);
    });

    it('keeps a half-typed message across a page change', async () => {
        await mountPanel();
        await type('Half a thou');

        wrapper!.unmount();

        const { default: InkyPanel } =
            await import('@/Components/Inky/InkyPanel.vue');

        wrapper = mount(InkyPanel, { attachTo: document.body });
        await flushPromises();

        expect(textarea().value).toBe('Half a thou');
    });

    it('starts clean when the organization is switched', async () => {
        fetchMock.mockResolvedValue(
            streamOf(
                frame('text', { delta: 'Org A secrets.' }),
                frame('done', { message_id: 'm1' }),
            ),
        );
        await mountPanel();

        await type('Hi');
        await button('Send').trigger('click');
        await flushPromises();
        expect(wrapper!.text()).toContain('Org A secrets.');

        (
            pageState.current!.props.auth as { currentTeam: { id: number } }
        ).currentTeam = {
            id: 11,
        };
        await flushPromises();

        expect(wrapper!.text()).not.toContain('Org A secrets.');
        expect(wrapper!.find('[data-inky-empty]').exists()).toBe(true);
    });
});
