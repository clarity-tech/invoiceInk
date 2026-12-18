import { flushPromises } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    controllableStream,
    failure,
    frame,
    htmlPage,
    jsonResponse,
    streamOf,
} from '../inkyHelpers';
import type { InkyContext } from '@/lib/inky';

const context: InkyContext = {
    page: 'Dashboard',
    invoice_id: null,
    customer_id: null,
};

const fetchMock = vi.fn();

/** A fresh copy of the module: its state is module-wide, so each test gets its own. */
async function load() {
    vi.resetModules();

    return (await import('@/composables/useInky')).useInky();
}

function lastRequest() {
    const [url, init] = fetchMock.mock.calls[fetchMock.mock.calls.length - 1];

    return {
        url: url as string,
        init: init as RequestInit & { headers: Record<string, string> },
        body: init.body ? JSON.parse(init.body as string) : null,
    };
}

beforeEach(() => {
    fetchMock.mockReset();
    vi.stubGlobal('fetch', fetchMock);
    window.localStorage.clear();
    document.cookie = 'XSRF-TOKEN=; max-age=0; path=/';
    document.head.innerHTML = '';
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('send: the stream', () => {
    it('writes the answer as it arrives', async () => {
        const inky = await load();
        const stream = controllableStream();

        fetchMock.mockResolvedValue(stream.response);

        const sending = inky.send('  Who owes me?  ', context);

        stream.push(frame('conversation', { id: 'c1', title: 'Who owes me?' }));
        await flushPromises();

        expect(inky.state.conversationId).toBe('c1');
        expect(inky.state.title).toBe('Who owes me?');
        expect(inky.state.streaming).toBe(true);

        stream.push(
            frame('status', {
                tool: 'overdue',
                label: 'Checking who is overdue…',
            }),
        );
        await flushPromises();

        const reply = inky.state.messages[1];

        expect(reply.working).toBe('Checking who is overdue…');

        stream.push(
            frame('figure', {
                figure: {
                    id: 'f1',
                    kind: 'stat',
                    title: 'Overdue',
                    note: null,
                    stats: [],
                },
            }),
        );
        stream.push(frame('text', { delta: 'Acme ' }));
        stream.push(frame('text', { delta: 'owes the most.' }));
        await flushPromises();

        expect(reply.working).toBeNull();
        expect(reply.figures).toHaveLength(1);
        expect(reply.content).toBe('Acme owes the most.');
        expect(reply.status).toBe('streaming');

        stream.push(frame('done', { message_id: 'm9' }));
        await sending;

        expect(reply.status).toBe('done');
        expect(reply.id).toBe('m9');
        expect(inky.state.streaming).toBe(false);
        expect(inky.state.messages[0]).toMatchObject({
            role: 'user',
            content: 'Who owes me?',
        });
        expect(inky.state.history[0]).toMatchObject({ id: 'c1' });
    });

    it('posts the message, the conversation and the page it was asked on', async () => {
        const inky = await load();

        fetchMock.mockResolvedValue(
            streamOf(frame('done', { message_id: 'm1' })),
        );

        const onInvoice = {
            page: 'Invoices/Show',
            invoice_id: 12,
            customer_id: 3,
        };

        await inky.send('Does this customer pay late?', onInvoice);

        const { url, init, body } = lastRequest();

        expect(url).toBe('/inky/messages');
        expect(init.method).toBe('POST');
        expect(init.credentials).toBe('same-origin');
        expect(init.headers.Accept).toBe('application/json, text/event-stream');
        expect(init.headers['Content-Type']).toBe('application/json');
        expect(body).toEqual({
            message: 'Does this customer pay late?',
            conversation_id: null,
            context: onInvoice,
        });
    });

    it('carries the conversation id into the follow-up', async () => {
        const inky = await load();

        fetchMock.mockResolvedValueOnce(
            streamOf(
                frame('conversation', { id: 'c7', title: 'T' }),
                frame('done', { message_id: 'm1' }),
            ),
        );
        await inky.send('First', context);

        fetchMock.mockResolvedValueOnce(
            streamOf(frame('done', { message_id: 'm2' })),
        );
        await inky.send('Second', context);

        expect(lastRequest().body.conversation_id).toBe('c7');
    });

    it('reads multibyte text cut in the middle of a character', async () => {
        const inky = await load();
        const bytes = new TextEncoder().encode(
            frame('text', { delta: 'Owed ₹5,000' }) +
                frame('done', { message_id: 'm1' }),
        );
        // Cut inside the three bytes of ₹.
        const cut = bytes.indexOf(0xe2) + 1;

        fetchMock.mockResolvedValue(
            streamOf(bytes.slice(0, cut), bytes.slice(cut)),
        );

        await inky.send('How much?', context);

        expect(inky.state.messages[1].content).toBe('Owed ₹5,000');
        expect(inky.state.messages[1].status).toBe('done');
    });

    it('handles frames split across chunks and several in one', async () => {
        const inky = await load();
        const text =
            frame('text', { delta: 'Hello' }) +
            frame('text', { delta: ' there' });
        const done = frame('done', { message_id: 'm1' });

        fetchMock.mockResolvedValue(
            streamOf(
                text.slice(0, 20),
                text.slice(20) + done.slice(0, 5),
                done.slice(5),
            ),
        );

        await inky.send('Hi', context);

        expect(inky.state.messages[1].content).toBe('Hello there');
        expect(inky.state.messages[1].status).toBe('done');
    });

    it('keeps what streamed and shows the message when an error event arrives', async () => {
        const inky = await load();

        fetchMock.mockResolvedValue(
            streamOf(
                frame('text', { delta: 'Partly ' }),
                frame('error', { message: 'Inky lost its place.' }),
            ),
        );

        await inky.send('Hi', context);

        expect(inky.state.messages[1]).toMatchObject({
            content: 'Partly ',
            status: 'error',
            error: 'Inky lost its place.',
        });
        expect(inky.state.streaming).toBe(false);
    });

    it('calls it a lost connection when the stream ends with neither done nor error', async () => {
        const inky = await load();

        fetchMock.mockResolvedValue(
            streamOf(frame('text', { delta: 'Half an ans' })),
        );

        await inky.send('Hi', context);

        expect(inky.state.messages[1]).toMatchObject({
            content: 'Half an ans',
            status: 'error',
            error: 'The connection was lost',
        });
    });

    it('stops reading after done', async () => {
        const inky = await load();
        const stream = controllableStream();

        fetchMock.mockResolvedValue(stream.response);
        stream.push(frame('done', { message_id: 'm1' }));

        await inky.send('Hi', context);

        expect(stream.reader.cancel).toHaveBeenCalled();
    });

    it('stop() aborts the request and keeps what was written', async () => {
        const inky = await load();
        let signal: AbortSignal | undefined;
        let stream!: ReturnType<typeof controllableStream>;

        fetchMock.mockImplementation(
            async (_url: string, init: RequestInit) => {
                signal = init.signal as AbortSignal;
                stream = controllableStream(signal);

                return stream.response;
            },
        );

        const sending = inky.send('Hi', context);

        await flushPromises();
        stream.push(frame('text', { delta: 'So far' }));
        await flushPromises();

        inky.stop();
        await sending;

        expect(signal?.aborted).toBe(true);
        expect(inky.state.messages[1]).toMatchObject({
            content: 'So far',
            status: 'stopped',
            error: null,
        });
        expect(inky.state.streaming).toBe(false);
    });

    it('ignores a message sent while another is streaming', async () => {
        const inky = await load();
        const stream = controllableStream();

        fetchMock.mockResolvedValue(stream.response);

        const first = inky.send('One', context);

        await flushPromises();
        await inky.send('Two', context);

        expect(fetchMock).toHaveBeenCalledTimes(1);

        stream.push(frame('done', { message_id: 'm1' }));
        await first;
    });

    it('does not send an empty or an over-long message', async () => {
        const inky = await load();

        await inky.send('   ', context);
        await inky.send('x'.repeat(2001), context);

        expect(fetchMock).not.toHaveBeenCalled();
        expect(inky.state.messages).toEqual([]);

        fetchMock.mockResolvedValue(
            streamOf(frame('done', { message_id: 'm' })),
        );
        await inky.send('₹'.repeat(2000), context);

        expect(fetchMock).toHaveBeenCalledTimes(1);
    });
});

describe('send: refused before the stream', () => {
    it('shows the server message for a 429 and gives the question back', async () => {
        const inky = await load();

        fetchMock.mockResolvedValue(
            failure(429, {
                message: 'You are asking too fast. Try again in a minute.',
            }),
        );

        await inky.send('Who owes me?', context);

        expect(inky.state.error).toBe(
            'You are asking too fast. Try again in a minute.',
        );
        expect(inky.state.messages).toEqual([]);
        expect(inky.state.draft).toBe('Who owes me?');
        expect(inky.state.streaming).toBe(false);
    });

    it.each([
        [403, { message: 'Inky is switched off.' }, 'Inky is switched off.'],
        [404, { message: 'No such conversation.' }, 'No such conversation.'],
        [
            422,
            { message: 'The message is too long.' },
            'The message is too long.',
        ],
    ])('shows the message of a %i', async (status, body, expected) => {
        const inky = await load();

        fetchMock.mockResolvedValue(failure(status, body));
        await inky.send('Hi', context);

        expect(inky.state.error).toBe(expected);
    });

    it('says the session has expired for a 419, whatever the body says', async () => {
        const inky = await load();

        fetchMock.mockResolvedValue(
            failure(419, { message: 'CSRF token mismatch.' }),
        );
        await inky.send('Hi', context);

        expect(inky.state.error).toBe(
            'Your session has expired. Reload the page and try again.',
        );
    });

    it('says the session has expired when a 200 is HTML, not a stream', async () => {
        const inky = await load();

        fetchMock.mockResolvedValue(htmlPage());
        await inky.send('Hi', context);

        expect(inky.state.error).toBe(
            'Your session has expired. Reload the page and try again.',
        );
        expect(inky.state.messages).toEqual([]);
        expect(inky.state.draft).toBe('Hi');
    });

    it('falls back to a plain message when the error has no JSON body', async () => {
        const inky = await load();

        fetchMock.mockResolvedValue({
            ok: false,
            status: 500,
            headers: { get: () => 'text/html' },
            json: async () => {
                throw new SyntaxError('Unexpected token <');
            },
        });
        await inky.send('Hi', context);

        expect(inky.state.error).toBe('Something went wrong. Try again.');
    });

    it('reports a network failure and gives the question back', async () => {
        const inky = await load();

        fetchMock.mockRejectedValue(new TypeError('Failed to fetch'));
        await inky.send('Hi', context);

        expect(inky.state.error).toBe(
            'Could not reach Inky. Check your connection and try again.',
        );
        expect(inky.state.draft).toBe('Hi');
    });
});

describe('CSRF', () => {
    it('sends the XSRF-TOKEN cookie, decoded, and only that', async () => {
        const inky = await load();

        document.cookie = `XSRF-TOKEN=${encodeURIComponent('abc=def')}; path=/`;
        document.head.innerHTML = '<meta name="csrf-token" content="stale">';
        fetchMock.mockResolvedValue(
            streamOf(frame('done', { message_id: 'm' })),
        );

        await inky.send('Hi', context);

        const { headers } = lastRequest().init;

        expect(headers['X-XSRF-TOKEN']).toBe('abc=def');
        expect(headers['X-CSRF-TOKEN']).toBeUndefined();
    });

    it('falls back to the meta tag when there is no cookie', async () => {
        const inky = await load();

        document.head.innerHTML =
            '<meta name="csrf-token" content="from-meta">';
        fetchMock.mockResolvedValue(
            streamOf(frame('done', { message_id: 'm' })),
        );

        await inky.send('Hi', context);

        expect(lastRequest().init.headers['X-CSRF-TOKEN']).toBe('from-meta');
    });
});

describe('conversations', () => {
    const stored = {
        conversation: {
            id: 'c1',
            title: 'Overdue',
            updated_at: '2026-12-10T09:00:00Z',
        },
        messages: [
            {
                id: 'm1',
                role: 'user',
                content: 'Who is late?',
                figures: [],
                created_at: '2026-12-10T09:00:00Z',
            },
            {
                id: 'm2',
                role: 'assistant',
                content: 'Acme.',
                figures: [
                    {
                        id: 'f',
                        kind: 'stat',
                        title: 'T',
                        note: null,
                        stats: [],
                    },
                ],
                created_at: '2026-12-10T09:00:05Z',
            },
        ],
    };

    it('loads the history, newest first as the server gives it', async () => {
        const inky = await load();

        fetchMock.mockResolvedValue(
            jsonResponse({ conversations: [stored.conversation] }),
        );
        await inky.loadHistory();

        expect(lastRequest().url).toBe('/inky/conversations');
        expect(inky.state.history).toEqual([stored.conversation]);
        expect(inky.state.historyStatus).toBe('loaded');
    });

    it('marks a failed history load', async () => {
        const inky = await load();

        fetchMock.mockResolvedValue(failure(500));
        await inky.loadHistory();

        expect(inky.state.historyStatus).toBe('error');
    });

    it('opens a conversation', async () => {
        const inky = await load();

        fetchMock.mockResolvedValue(jsonResponse(stored));
        await inky.loadConversation('c1');

        expect(lastRequest().url).toBe('/inky/conversations/c1');
        expect(inky.state.conversationId).toBe('c1');
        expect(inky.state.title).toBe('Overdue');
        expect(inky.state.messages).toHaveLength(2);
        expect(inky.state.messages[1]).toMatchObject({
            status: 'done',
            content: 'Acme.',
        });
        expect(inky.state.messages[1].figures).toHaveLength(1);
    });

    it('shows why a conversation could not be opened', async () => {
        const inky = await load();

        fetchMock.mockResolvedValue(failure(404, { message: 'Not found.' }));
        await inky.loadConversation('gone');

        expect(inky.state.error).toBe('Not found.');
    });

    it('deletes a conversation and drops it from the list', async () => {
        const inky = await load();

        fetchMock.mockResolvedValueOnce(
            jsonResponse({ conversations: [stored.conversation] }),
        );
        await inky.loadHistory();

        fetchMock.mockResolvedValueOnce({
            ok: true,
            status: 204,
            headers: { get: () => null },
            json: async () => {
                throw new SyntaxError('no body');
            },
        });
        await inky.deleteConversation('c1');

        const { url, init } = lastRequest();

        expect(url).toBe('/inky/conversations/c1');
        expect(init.method).toBe('DELETE');
        expect(inky.state.history).toEqual([]);
    });

    it('starts a new chat when the open conversation is the one deleted', async () => {
        const inky = await load();

        fetchMock.mockResolvedValueOnce(jsonResponse(stored));
        await inky.loadConversation('c1');
        fetchMock.mockResolvedValueOnce({
            ok: true,
            status: 204,
            headers: { get: () => null },
            json: async () => ({}),
        });
        await inky.deleteConversation('c1');

        expect(inky.state.conversationId).toBeNull();
        expect(inky.state.messages).toEqual([]);
    });

    it('newChat() clears the conversation and stops a running answer', async () => {
        const inky = await load();
        const stream = controllableStream();

        fetchMock.mockImplementation(async (_u: string, init: RequestInit) => {
            Object.assign(
                stream,
                controllableStream(init.signal as AbortSignal),
            );

            return stream.response;
        });

        const sending = inky.send('Hi', context);

        await flushPromises();
        inky.newChat();
        await sending;

        expect(inky.state.messages).toEqual([]);
        expect(inky.state.conversationId).toBeNull();
        expect(inky.state.streaming).toBe(false);
    });
});

describe('persistence and scope', () => {
    it('remembers only the open flag and the conversation id, never the text', async () => {
        const inky = await load();

        inky.bindScope(1, 10);
        inky.open();

        fetchMock.mockResolvedValue(
            streamOf(
                frame('conversation', { id: 'c1', title: 'Secret customer' }),
                frame('text', { delta: 'Confidential answer about Acme' }),
                frame('done', { message_id: 'm1' }),
            ),
        );
        await inky.send('Confidential question about Acme', context);

        const everything = JSON.stringify({ ...window.localStorage });

        expect(window.localStorage.getItem('inky.open')).toBe('1');
        expect(window.localStorage.getItem('inky.conversation.1:10')).toBe(
            'c1',
        );
        expect(everything).not.toContain('Acme');
        expect(everything).not.toContain('Confidential');
    });

    it('opens as it was left and brings the stored conversation back', async () => {
        window.localStorage.setItem('inky.open', '1');
        window.localStorage.setItem('inky.conversation.1:10', 'c1');
        fetchMock.mockResolvedValue(
            jsonResponse({
                conversation: {
                    id: 'c1',
                    title: 'T',
                    updated_at: '2026-12-10T09:00:00Z',
                },
                messages: [
                    {
                        id: 'm1',
                        role: 'user',
                        content: 'Q',
                        figures: [],
                        created_at: '2026-12-10T09:00:00Z',
                    },
                ],
            }),
        );

        const inky = await load();

        expect(inky.state.open).toBe(true);

        inky.bindScope(1, 10);
        await flushPromises();

        expect(lastRequest().url).toBe('/inky/conversations/c1');
        expect(inky.state.messages).toHaveLength(1);
    });

    it('forgets a stored conversation that is gone, without an error', async () => {
        window.localStorage.setItem('inky.open', '1');
        window.localStorage.setItem('inky.conversation.1:10', 'old');
        fetchMock.mockResolvedValue(failure(404, { message: 'Not found.' }));

        const inky = await load();

        inky.bindScope(1, 10);
        await flushPromises();

        expect(inky.state.error).toBeNull();
        expect(inky.state.conversationId).toBeNull();
        expect(
            window.localStorage.getItem('inky.conversation.1:10'),
        ).toBeNull();
    });

    it('starts clean when the organization changes', async () => {
        const inky = await load();

        inky.bindScope(1, 10);
        fetchMock.mockResolvedValue(
            streamOf(
                frame('conversation', { id: 'c1', title: 'T' }),
                frame('done', { message_id: 'm1' }),
            ),
        );
        await inky.send('Hi', context);
        inky.state.history = [{ id: 'c1', title: 'T', updated_at: '' }];

        inky.bindScope(1, 11);

        expect(inky.state.messages).toEqual([]);
        expect(inky.state.conversationId).toBeNull();
        expect(inky.state.history).toEqual([]);
    });

    it('starts clean for the next person in the same tab, and stops their answer', async () => {
        const inky = await load();
        const stream = controllableStream();

        inky.bindScope(1, 10);
        fetchMock.mockImplementation(async (_u: string, init: RequestInit) => {
            Object.assign(
                stream,
                controllableStream(init.signal as AbortSignal),
            );

            return stream.response;
        });

        const sending = inky.send('Private question', context);

        await flushPromises();
        inky.bindScope(2, 10);
        await sending;

        expect(inky.state.messages).toEqual([]);
        expect(inky.state.streaming).toBe(false);
        expect(inky.state.draft).toBe('');
    });

    it('keeps everything when the same person visits another page', async () => {
        const inky = await load();

        inky.bindScope(1, 10);
        inky.state.draft = 'half typed';
        inky.bindScope(1, 10);

        expect(inky.state.draft).toBe('half typed');
    });
});

describe('open, close and the shortcut', () => {
    it('toggles and remembers', async () => {
        const inky = await load();

        inky.toggle();
        expect(inky.state.open).toBe(true);
        expect(window.localStorage.getItem('inky.open')).toBe('1');

        inky.close();
        expect(inky.state.open).toBe(false);
        expect(window.localStorage.getItem('inky.open')).toBe('0');
    });

    it('toggles on Ctrl+J and Cmd+J, and only on those', async () => {
        const inky = await load();
        const unregister = inky.registerShortcut();

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'j', ctrlKey: true }),
        );
        expect(inky.state.open).toBe(true);

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'J', metaKey: true }),
        );
        expect(inky.state.open).toBe(false);

        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'j' }));
        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'k', ctrlKey: true }),
        );
        expect(inky.state.open).toBe(false);

        unregister();
        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'j', ctrlKey: true }),
        );
        expect(inky.state.open).toBe(false);
    });

    it('listens once however many panels are mounted', async () => {
        const inky = await load();
        const first = inky.registerShortcut();
        const second = inky.registerShortcut();

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'j', ctrlKey: true }),
        );
        expect(inky.state.open).toBe(true);

        first();
        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'j', ctrlKey: true }),
        );
        expect(inky.state.open).toBe(false);

        second();
    });
});
