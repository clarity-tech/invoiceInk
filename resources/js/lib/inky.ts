/**
 * The pieces of Inky that need no Vue: the shapes the server sends, the parser
 * for its event stream, and what Inky knows about the page the user is on.
 */

export interface Money {
    /** In minor units: paise, cents. */
    amount: number;
    currency: string;
}

export interface FigureBase {
    id: string;
    title: string;
    note: string | null;
}

export type StatTone = 'default' | 'good' | 'bad' | 'warn';

export interface StatFigure extends FigureBase {
    kind: 'stat';
    stats: {
        label: string;
        value: Money | string;
        tone: StatTone;
        hint: string | null;
    }[];
}

export interface BarsFigure extends FigureBase {
    kind: 'bars';
    currency: string;
    series: { key: string; label: string }[];
    points: {
        label: string;
        short: string;
        values: Record<string, number>;
    }[];
}

export interface TableColumn {
    key: string;
    label: string;
    align: 'left' | 'right';
    kind: 'text' | 'money' | 'date' | 'status';
}

export interface TableFigure extends FigureBase {
    kind: 'table';
    columns: TableColumn[];
    rows: {
        /** An in-app path such as /invoices/12. */
        href: string | null;
        cells: Record<string, string | Money | null>;
    }[];
}

export type Figure = StatFigure | BarsFigure | TableFigure;

export const FIGURE_KINDS: ReadonlyArray<Figure['kind']> = [
    'stat',
    'bars',
    'table',
];

/** A figure of a kind this build can draw; a newer server may send others. */
export function isKnownFigure(value: unknown): value is Figure {
    return (
        typeof value === 'object' &&
        value !== null &&
        FIGURE_KINDS.includes((value as { kind: Figure['kind'] }).kind)
    );
}

export function isMoney(value: unknown): value is Money {
    return (
        typeof value === 'object' &&
        value !== null &&
        'amount' in value &&
        'currency' in value
    );
}

export interface ConversationSummary {
    id: string;
    title: string;
    updated_at: string;
}

export interface StoredMessage {
    id: string;
    role: 'user' | 'assistant';
    content: string;
    figures: Figure[];
    created_at: string;
}

/** The longest message the server takes, counted in characters, not bytes. */
export const MAX_MESSAGE_LENGTH = 2000;

export function messageLength(text: string): number {
    return [...text].length;
}

// --- The event stream --------------------------------------------------

export type InkyEvent =
    | { event: 'conversation'; data: { id: string; title: string } }
    | { event: 'status'; data: { tool: string; label: string } }
    | { event: 'figure'; data: { figure: Figure } }
    | { event: 'text'; data: { delta: string } }
    | { event: 'done'; data: { message_id: string } }
    | { event: 'error'; data: { message: string } };

export interface SseFrame {
    event: string;
    data: unknown;
}

/**
 * One frame's text to its event name and parsed JSON data. Comment lines
 * (":" first, which servers use as a heartbeat) are skipped, several `data:`
 * lines join with a newline, and a frame with no usable JSON is dropped.
 */
function parseFrame(text: string): SseFrame | null {
    let event = 'message';
    const data: string[] = [];

    for (const line of text.split('\n')) {
        if (line === '' || line.startsWith(':')) {
            continue;
        }

        const colon = line.indexOf(':');
        const field = colon === -1 ? line : line.slice(0, colon);
        let value = colon === -1 ? '' : line.slice(colon + 1);

        if (value.startsWith(' ')) {
            value = value.slice(1);
        }

        if (field === 'event') {
            event = value;
        } else if (field === 'data') {
            data.push(value);
        }
    }

    if (data.length === 0) {
        return null;
    }

    try {
        return { event, data: JSON.parse(data.join('\n')) };
    } catch {
        return null;
    }
}

/**
 * Feed it text as it arrives, in whatever pieces the network cut it into:
 * a frame split across chunks waits for its other half, and a chunk holding
 * several frames gives them all back. `flush` takes what is left when the
 * stream ends.
 */
export function createSseParser() {
    let buffer = '';

    function take(pieces: string[]): SseFrame[] {
        return pieces.flatMap((piece) => {
            const frame = parseFrame(piece);

            return frame ? [frame] : [];
        });
    }

    /** CRLF and a lone CR are line ends too; everything downstream sees "\n". */
    function normalise(text: string): string {
        return text.replace(/\r\n?/g, '\n');
    }

    return {
        push(chunk: string): SseFrame[] {
            // A CR at the very end may be the first half of a CRLF whose LF
            // is in the next chunk: it waits, so the pair is not read as two.
            const raw = buffer + chunk;
            const held = raw.endsWith('\r') ? '\r' : '';
            const pieces = normalise(
                raw.slice(0, raw.length - held.length),
            ).split('\n\n');

            buffer = (pieces.pop() ?? '') + held;

            return take(pieces);
        },
        flush(): SseFrame[] {
            const rest = normalise(buffer);

            buffer = '';

            return take(rest.split('\n\n'));
        },
    };
}

// --- The page the user is on -------------------------------------------

export interface InkyContext {
    page: string | null;
    invoice_id: number | null;
    customer_id: number | null;
}

export interface InkyPageContext {
    context: InkyContext | null;
    /** What the chip above the composer names: "Looking at {label}". */
    label: string | null;
}

const INVOICE_PAGES = ['Invoices/Show', 'Invoices/Edit'];
const CUSTOMER_PAGES = ['Customers/Show'];

function asRecord(value: unknown): Record<string, unknown> | null {
    return typeof value === 'object' && value !== null
        ? (value as Record<string, unknown>)
        : null;
}

function asId(value: unknown): number | null {
    return typeof value === 'number' && Number.isFinite(value) ? value : null;
}

function asText(value: unknown): string | null {
    return typeof value === 'string' && value.trim() !== '' ? value : null;
}

/**
 * What Inky is told about the screen. The ids come from the page's own props:
 * the invoice on Invoices/Show and Invoices/Edit, the customer on
 * Customers/Show. An invoice also names its customer, so a question about
 * "this customer" needs no second lookup on the server.
 */
export function deriveInkyContext(
    component: string | null | undefined,
    props: Record<string, unknown> | null | undefined,
): InkyPageContext {
    if (!component) {
        return { context: null, label: null };
    }

    const context: InkyContext = {
        page: component,
        invoice_id: null,
        customer_id: null,
    };
    let label: string | null = null;

    if (INVOICE_PAGES.includes(component)) {
        const invoice = asRecord(props?.invoice);

        context.invoice_id = asId(invoice?.id);
        context.customer_id = asId(invoice?.customer_id);
        label = context.invoice_id ? asText(invoice?.invoice_number) : null;
    } else if (CUSTOMER_PAGES.includes(component)) {
        const customer = asRecord(props?.customer);

        context.customer_id = asId(customer?.id);
        label = context.customer_id ? asText(customer?.name) : null;
    } else if (component === 'Dashboard') {
        label = 'the dashboard';
    }

    return { context, label };
}

const INVOICE_STARTERS = [
    'Does this customer usually pay late?',
    'What else does this customer owe?',
];

const STARTERS: Record<string, string[]> = {
    Dashboard: [
        "What's overdue, and who should I chase first?",
        'How did the last six months compare?',
    ],
    'Invoices/Show': INVOICE_STARTERS,
    'Invoices/Edit': INVOICE_STARTERS,
    'Customers/Show': [
        'How does this customer usually pay?',
        'What does this customer owe right now?',
    ],
};

const GENERIC_STARTERS = [
    "What's outstanding right now?",
    'Which invoices are due in the next 7 days?',
];

export function starterPrompts(page: string | null | undefined): string[] {
    return (page && STARTERS[page]) || GENERIC_STARTERS;
}
