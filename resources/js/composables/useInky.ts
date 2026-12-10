import { reactive } from 'vue';
import {
    MAX_MESSAGE_LENGTH,
    createSseParser,
    isKnownFigure,
    messageLength,
} from '@/lib/inky';
import type {
    ConversationSummary,
    Figure,
    InkyContext,
    SseFrame,
    StoredMessage,
} from '@/lib/inky';
import {
    destroy as conversationsDestroy,
    index as conversationsIndex,
    show as conversationsShow,
} from '@/routes/inky/conversations';
import { store as messagesStore } from '@/routes/inky/messages';

export { createSseParser } from '@/lib/inky';

/**
 * Inky's state lives here, at module scope, and not in the panel. AppLayout is
 * mounted again by every page, so a stream held by the panel would die on
 * each navigation. The panel is only a window onto this: it can be torn down
 * and rebuilt mid-answer and picks the answer up where it is.
 *
 * Message text is never written to storage (it holds customer data). Only
 * whether the panel is open, and which conversation, are.
 */

export type ReplyStatus = 'done' | 'streaming' | 'error' | 'stopped';

export interface ChatMessage {
    /** Stable for the life of the message; `id` changes when the server names it. */
    key: string;
    id: string;
    role: 'user' | 'assistant';
    content: string;
    figures: Figure[];
    created_at: string;
    status: ReplyStatus;
    /** The lookup under way ("Checking who is overdue..."), until text or a figure arrives. */
    working: string | null;
    error: string | null;
}

interface InkyState {
    open: boolean;
    conversationId: string | null;
    title: string | null;
    messages: ChatMessage[];
    streaming: boolean;
    loadingConversation: boolean;
    history: ConversationSummary[];
    historyStatus: 'idle' | 'loading' | 'loaded' | 'error';
    /** A problem outside any one answer: the request was refused, a load failed. */
    error: string | null;
    /** The unsent text in the composer, kept so a new page does not eat it. */
    draft: string;
    /** `userId:teamId` the state belongs to. */
    scope: string | null;
}

const SESSION_EXPIRED =
    'Your session has expired. Reload the page and try again.';
const GENERIC_FAILURE = 'Something went wrong. Try again.';
const CONNECTION_LOST = 'The connection was lost';
const OFFLINE = 'Could not reach Inky. Check your connection and try again.';

const OPEN_KEY = 'inky.open';

const state = reactive<InkyState>({
    open: false,
    conversationId: null,
    title: null,
    messages: [],
    streaming: false,
    loadingConversation: false,
    history: [],
    historyStatus: 'idle',
    error: null,
    draft: '',
    scope: null,
});

let controller: AbortController | null = null;
/** Bumped by anything that abandons the running answer; a stale one stands down. */
let generation = 0;
let localIds = 0;
/** The conversation id already tried on this page load, so a dead one is tried once. */
let restoredFor: string | null = null;

// --- Storage: the open flag and the conversation id, nothing else ---------

function readStorage(key: string): string | null {
    try {
        return window.localStorage.getItem(key);
    } catch {
        return null;
    }
}

function writeStorage(key: string, value: string | null) {
    try {
        if (value === null) {
            window.localStorage.removeItem(key);
        } else {
            window.localStorage.setItem(key, value);
        }
    } catch {
        // Private mode or a full disk: Inky simply forgets across a reload.
    }
}

function conversationKey(scope: string | null): string {
    return `inky.conversation.${scope ?? 'none'}`;
}

function rememberConversation() {
    writeStorage(conversationKey(state.scope), state.conversationId);
}

if (typeof window !== 'undefined') {
    state.open = readStorage(OPEN_KEY) === '1';
}

// --- Requests ------------------------------------------------------------

function cookie(name: string): string | null {
    const match = document.cookie
        .split('; ')
        .find((entry) => entry.startsWith(`${name}=`));

    return match ? decodeURIComponent(match.slice(name.length + 1)) : null;
}

/**
 * The page is rendered once by Inertia, so the token in a meta tag would go
 * stale the moment sign-in regenerates the session. The XSRF-TOKEN cookie is
 * rewritten on every response and is what Inertia's own requests send.
 * Only one header goes out: Laravel reads X-CSRF-TOKEN first and would not
 * fall back to the cookie's if both were there.
 */
function csrfHeaders(): Record<string, string> {
    const fromCookie = cookie('XSRF-TOKEN');

    if (fromCookie) {
        return { 'X-XSRF-TOKEN': fromCookie };
    }

    const meta = document.querySelector<HTMLMetaElement>(
        'meta[name="csrf-token"]',
    )?.content;

    return meta ? { 'X-CSRF-TOKEN': meta } : {};
}

function request(
    url: string,
    init: RequestInit & { accept?: string } = {},
): Promise<Response> {
    const { accept, headers, ...rest } = init;

    return fetch(url, {
        credentials: 'same-origin',
        ...rest,
        headers: {
            Accept: accept ?? 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...csrfHeaders(),
            ...(headers as Record<string, string> | undefined),
        },
    });
}

/** What to tell the user about a refused request: the server's own words if it gave any. */
async function failureMessage(response: Response): Promise<string> {
    if (response.status === 419 || response.status === 401) {
        return SESSION_EXPIRED;
    }

    try {
        const body = (await response.json()) as { message?: unknown };

        if (typeof body.message === 'string' && body.message !== '') {
            return body.message;
        }
    } catch {
        // Not JSON; fall through.
    }

    return GENERIC_FAILURE;
}

function isEventStream(response: Response): boolean {
    return (response.headers.get('content-type') ?? '').includes(
        'text/event-stream',
    );
}

function isAbort(error: unknown): boolean {
    return error instanceof DOMException && error.name === 'AbortError';
}

// --- Open and close ------------------------------------------------------

function setOpen(open: boolean) {
    state.open = open;
    writeStorage(OPEN_KEY, open ? '1' : '0');

    if (open) {
        void ensureLoaded();
    }
}

function open() {
    setOpen(true);
}

function close() {
    setOpen(false);
}

function toggle() {
    setOpen(!state.open);
}

/** Below md the panel covers the page, so following a link out of it means closing it. */
function closeIfCovering() {
    if (
        typeof window.matchMedia === 'function' &&
        window.matchMedia('(max-width: 47.99rem)').matches
    ) {
        close();
    }
}

// --- Scope: whose conversation this is ---------------------------------------

function abandonStream() {
    generation++;
    controller?.abort();
    controller = null;
    state.streaming = false;
}

function clearConversation() {
    abandonStream();
    state.conversationId = null;
    state.title = null;
    state.messages = [];
    state.loadingConversation = false;
    state.error = null;
    state.draft = '';
}

/**
 * Tied to the signed-in user and the current organization. A team switch is
 * a plain Inertia visit and so is signing out and in again, so nothing
 * reloads the page: without this, the next person in the tab would be shown
 * the last one's answers, and a conversation id would be sent to an
 * organization that has never heard of it.
 */
function bindScope(userId: number | string, teamId: number | string) {
    const scope = `${userId}:${teamId}`;

    if (state.scope === scope) {
        return;
    }

    if (state.scope !== null) {
        clearConversation();
        state.history = [];
        state.historyStatus = 'idle';
    }

    state.scope = scope;
    restoredFor = null;
    state.conversationId = readStorage(conversationKey(scope));

    if (state.open) {
        void ensureLoaded();
    }
}

/** After a reload: the stored conversation comes back once the panel is open. */
async function ensureLoaded() {
    const id = state.conversationId;

    if (
        !state.open ||
        !id ||
        state.messages.length > 0 ||
        state.streaming ||
        state.loadingConversation ||
        restoredFor === id
    ) {
        return;
    }

    restoredFor = id;
    await loadConversation(id, { quiet: true });
}

// --- Conversations ----------------------------------------------------------

function fromStored(message: StoredMessage): ChatMessage {
    return {
        key: message.id,
        id: message.id,
        role: message.role,
        content: message.content,
        figures: message.figures ?? [],
        created_at: message.created_at,
        status: 'done',
        working: null,
        error: null,
    };
}

async function loadHistory() {
    state.historyStatus = 'loading';

    try {
        const response = await request(conversationsIndex.url());

        if (!response.ok) {
            throw new Error('history');
        }

        const body = (await response.json()) as {
            conversations: ConversationSummary[];
        };

        state.history = body.conversations ?? [];
        state.historyStatus = 'loaded';
    } catch {
        state.historyStatus = 'error';
    }
}

/** `quiet` is for restoring after a reload: a conversation that is gone is not an error. */
async function loadConversation(id: string, options: { quiet?: boolean } = {}) {
    abandonStream();
    state.loadingConversation = true;
    state.error = null;

    const current = generation;

    try {
        const response = await request(conversationsShow.url(id));

        if (current !== generation) {
            return;
        }

        if (!response.ok) {
            if (options.quiet) {
                if (response.status === 404) {
                    state.conversationId = null;
                    rememberConversation();
                }
            } else {
                state.error = await failureMessage(response);
            }

            return;
        }

        const body = (await response.json()) as {
            conversation: ConversationSummary;
            messages: StoredMessage[];
        };

        if (current !== generation) {
            return;
        }

        state.conversationId = body.conversation.id;
        state.title = body.conversation.title;
        state.messages = body.messages.map(fromStored);
        state.draft = '';
        rememberConversation();
    } catch {
        if (current === generation && !options.quiet) {
            state.error = OFFLINE;
        }
    } finally {
        if (current === generation) {
            state.loadingConversation = false;
        }
    }
}

async function deleteConversation(id: string) {
    try {
        const response = await request(conversationsDestroy.url(id), {
            method: 'DELETE',
        });

        if (!response.ok) {
            state.error = await failureMessage(response);

            return;
        }

        state.history = state.history.filter((entry) => entry.id !== id);

        if (state.conversationId === id) {
            newChat();
        }
    } catch {
        state.error = OFFLINE;
    }
}

function newChat() {
    clearConversation();
    rememberConversation();
}

function upsertHistory(entry: ConversationSummary) {
    state.history = [
        entry,
        ...state.history.filter((other) => other.id !== entry.id),
    ];
}

// --- Sending ---------------------------------------------------------------

function localMessage(role: 'user' | 'assistant', content: string) {
    const id = `local-${++localIds}`;

    return {
        key: id,
        id,
        role,
        content,
        figures: [],
        created_at: new Date().toISOString(),
        status: role === 'user' ? 'done' : 'streaming',
        working: null,
        error: null,
    } satisfies ChatMessage;
}

/**
 * Applies one event to the answer being written. Returns true on the
 * terminal ones, `done` and `error`.
 */
function apply(frame: SseFrame, reply: ChatMessage): boolean {
    const data = (frame.data ?? {}) as Record<string, unknown>;

    switch (frame.event) {
        case 'conversation':
            if (typeof data.id === 'string') {
                state.conversationId = data.id;
                state.title =
                    typeof data.title === 'string' ? data.title : null;
                rememberConversation();
                upsertHistory({
                    id: data.id,
                    title: state.title ?? '',
                    updated_at: new Date().toISOString(),
                });
            }

            return false;

        case 'status':
            reply.working = typeof data.label === 'string' ? data.label : null;

            return false;

        case 'figure':
            if (isKnownFigure(data.figure)) {
                reply.figures.push(data.figure);
                reply.working = null;
            }

            return false;

        case 'text':
            if (typeof data.delta === 'string') {
                reply.content += data.delta;
                reply.working = null;
            }

            return false;

        case 'done':
            if (typeof data.message_id === 'string') {
                reply.id = data.message_id;
            }

            reply.status = 'done';
            reply.working = null;

            return true;

        case 'error':
            reply.status = 'error';
            reply.working = null;
            reply.error =
                typeof data.message === 'string' && data.message !== ''
                    ? data.message
                    : GENERIC_FAILURE;

            return true;

        default:
            return false;
    }
}

async function readStream(response: Response, reply: ChatMessage) {
    const reader = response.body?.getReader();

    if (!reader) {
        throw new Error(CONNECTION_LOST);
    }

    const decoder = new TextDecoder();
    const parser = createSseParser();
    let finished = false;

    function take(frames: SseFrame[]) {
        for (const frame of frames) {
            if (!finished && apply(frame, reply)) {
                finished = true;
            }
        }
    }

    while (!finished) {
        const { done, value } = await reader.read();

        if (done) {
            break;
        }

        take(parser.push(decoder.decode(value, { stream: true })));
    }

    if (finished) {
        // Nothing more is wanted from the connection; let it go.
        Promise.resolve(reader.cancel()).catch(() => {});
    } else {
        take(parser.push(decoder.decode()));
        take(parser.flush());
    }

    if (!finished) {
        reply.status = 'error';
        reply.working = null;
        reply.error = CONNECTION_LOST;
    }
}

/**
 * Asks Inky. Resolves when the answer is finished, stopped or has failed;
 * every outcome is written to the state, so callers need not catch.
 */
async function send(raw: string, context: InkyContext | null) {
    const text = raw.trim();

    if (!text || state.streaming || messageLength(text) > MAX_MESSAGE_LENGTH) {
        return;
    }

    state.error = null;
    state.draft = '';

    const asked = localMessage('user', text);
    const placeholder = localMessage('assistant', '');

    state.messages.push(asked, placeholder);

    // The reactive copies: a change to the plain objects would not be seen.
    const reply = state.messages[state.messages.length - 1];
    const mine = ++generation;
    const abort = new AbortController();

    controller = abort;
    state.streaming = true;

    /** The request never became an answer: take the question back, say why. */
    function refuse(message: string) {
        state.messages = state.messages.filter(
            (entry) => entry.key !== asked.key && entry.key !== placeholder.key,
        );
        state.draft = text;
        state.error = message;
    }

    let response: Response;

    try {
        response = await request(messagesStore.url(), {
            method: 'POST',
            accept: 'application/json, text/event-stream',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                message: text,
                conversation_id: state.conversationId,
                context,
            }),
            signal: abort.signal,
        });
    } catch (error) {
        if (mine === generation) {
            if (isAbort(error)) {
                reply.status = 'stopped';
            } else {
                refuse(OFFLINE);
            }

            state.streaming = false;
            controller = null;
        }

        return;
    }

    try {
        if (mine !== generation) {
            return;
        }

        if (!response.ok) {
            refuse(await failureMessage(response));

            return;
        }

        if (!isEventStream(response)) {
            // A 200 that is not the stream is the login page, after a timeout.
            refuse(SESSION_EXPIRED);

            return;
        }

        await readStream(response, reply);
    } catch (error) {
        if (mine !== generation) {
            return;
        }

        if (isAbort(error)) {
            reply.status = 'stopped';
        } else {
            reply.status = 'error';
            reply.error = CONNECTION_LOST;
        }

        reply.working = null;
    } finally {
        if (mine === generation) {
            state.streaming = false;
            controller = null;

            if (reply.status === 'streaming') {
                reply.status = 'stopped';
                reply.working = null;
            }

            if (state.conversationId) {
                const known = state.history.find(
                    (entry) => entry.id === state.conversationId,
                );

                if (known) {
                    upsertHistory({
                        ...known,
                        updated_at: new Date().toISOString(),
                    });
                }
            }
        }
    }
}

function stop() {
    controller?.abort();
}

// --- The Cmd/Ctrl + J shortcut ------------------------------------------------

let shortcutUsers = 0;

function onShortcut(event: KeyboardEvent) {
    if (
        (event.metaKey || event.ctrlKey) &&
        !event.altKey &&
        !event.shiftKey &&
        event.key.toLowerCase() === 'j'
    ) {
        event.preventDefault();
        toggle();
    }
}

/**
 * One document listener however many panels are mounted: a page change mounts
 * the next one before the last has quite gone, and two would cancel out.
 */
function registerShortcut(): () => void {
    if (shortcutUsers++ === 0) {
        document.addEventListener('keydown', onShortcut);
    }

    return () => {
        if (--shortcutUsers === 0) {
            document.removeEventListener('keydown', onShortcut);
        }
    };
}

export function useInky() {
    return {
        state,
        open,
        close,
        toggle,
        closeIfCovering,
        bindScope,
        ensureLoaded,
        send,
        stop,
        newChat,
        loadHistory,
        loadConversation,
        deleteConversation,
        registerShortcut,
    };
}
