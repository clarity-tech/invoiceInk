import { describe, expect, it } from 'vitest';
import {
    createSseParser,
    deriveInkyContext,
    isKnownFigure,
    messageLength,
    starterPrompts,
} from '@/lib/inky';

describe('createSseParser', () => {
    it('reads a frame', () => {
        const parser = createSseParser();

        expect(parser.push('event: text\ndata: {"delta":"Hello"}\n\n')).toEqual(
            [{ event: 'text', data: { delta: 'Hello' } }],
        );
    });

    it('reads several frames from one chunk, in order', () => {
        const parser = createSseParser();

        const frames = parser.push(
            'event: conversation\ndata: {"id":"c1","title":"T"}\n\n' +
                'event: text\ndata: {"delta":"a"}\n\n' +
                'event: text\ndata: {"delta":"b"}\n\n',
        );

        expect(frames.map((f) => f.event)).toEqual([
            'conversation',
            'text',
            'text',
        ]);
    });

    it('waits for the rest of a frame split across chunks', () => {
        const parser = createSseParser();

        expect(parser.push('event: te')).toEqual([]);
        expect(parser.push('xt\ndata: {"del')).toEqual([]);
        expect(parser.push('ta":"Hi"}\n')).toEqual([]);
        expect(
            parser.push('\nevent: done\ndata: {"message_id":"m1"}\n\n'),
        ).toEqual([
            { event: 'text', data: { delta: 'Hi' } },
            { event: 'done', data: { message_id: 'm1' } },
        ]);
    });

    it('is not fooled by a blank line split between chunks', () => {
        const parser = createSseParser();

        expect(parser.push('event: text\ndata: {"delta":"x"}\n')).toEqual([]);
        expect(parser.push('\n')).toEqual([
            { event: 'text', data: { delta: 'x' } },
        ]);
    });

    it('accepts CRLF line endings', () => {
        const parser = createSseParser();

        expect(
            parser.push('event: text\r\ndata: {"delta":"x"}\r\n\r\n'),
        ).toEqual([{ event: 'text', data: { delta: 'x' } }]);
    });

    it('does not read a CRLF split between chunks as two line ends', () => {
        const parser = createSseParser();

        expect(parser.push('event: text\r')).toEqual([]);
        expect(parser.push('\ndata: {"delta":"x"}\r\n\r')).toEqual([]);
        expect(parser.push('\n')).toEqual([
            { event: 'text', data: { delta: 'x' } },
        ]);
    });

    it('ignores comment lines, which servers send as heartbeats', () => {
        const parser = createSseParser();

        expect(parser.push(': keep-alive\n\n')).toEqual([]);
        expect(
            parser.push(': ping\nevent: text\ndata: {"delta":"x"}\n\n'),
        ).toEqual([{ event: 'text', data: { delta: 'x' } }]);
    });

    it('joins several data lines with a newline', () => {
        const parser = createSseParser();

        expect(
            parser.push('event: text\ndata: {"delta":\ndata: "a b"}\n\n'),
        ).toEqual([{ event: 'text', data: { delta: 'a b' } }]);
    });

    it('drops a frame whose data is not JSON, and keeps going', () => {
        const parser = createSseParser();

        expect(
            parser.push(
                'event: text\ndata: not json\n\nevent: done\ndata: {"message_id":"m"}\n\n',
            ),
        ).toEqual([{ event: 'done', data: { message_id: 'm' } }]);
    });

    it('keeps JSON strings that contain colons and newlines escaped', () => {
        const parser = createSseParser();
        const delta = 'Total: ₹1,000\nNext: soon';

        expect(
            parser.push(`event: text\ndata: ${JSON.stringify({ delta })}\n\n`),
        ).toEqual([{ event: 'text', data: { delta } }]);
    });

    it('hands back an unfinished last frame on flush', () => {
        const parser = createSseParser();

        parser.push('event: done\ndata: {"message_id":"m1"}');

        expect(parser.flush()).toEqual([
            { event: 'done', data: { message_id: 'm1' } },
        ]);
        expect(parser.flush()).toEqual([]);
    });
});

describe('deriveInkyContext', () => {
    it('names the invoice and its customer on an invoice page', () => {
        expect(
            deriveInkyContext('Invoices/Show', {
                invoice: {
                    id: 12,
                    invoice_number: 'INV-26001',
                    customer_id: 3,
                },
            }),
        ).toEqual({
            context: { page: 'Invoices/Show', invoice_id: 12, customer_id: 3 },
            label: 'INV-26001',
        });
    });

    it('names the customer on a customer page', () => {
        expect(
            deriveInkyContext('Customers/Show', {
                customer: { id: 7, name: 'Corniche Labs' },
            }),
        ).toEqual({
            context: {
                page: 'Customers/Show',
                invoice_id: null,
                customer_id: 7,
            },
            label: 'Corniche Labs',
        });
    });

    it('knows the dashboard, without ids', () => {
        expect(deriveInkyContext('Dashboard', { stats: {} })).toEqual({
            context: { page: 'Dashboard', invoice_id: null, customer_id: null },
            label: 'the dashboard',
        });
    });

    it('passes other pages through with no ids and no chip', () => {
        expect(deriveInkyContext('Settings/Index', {})).toEqual({
            context: {
                page: 'Settings/Index',
                invoice_id: null,
                customer_id: null,
            },
            label: null,
        });
    });

    it('ignores an invoice prop on a page that is not about one', () => {
        expect(
            deriveInkyContext('Invoices/Index', { invoice: { id: 4 } }).context,
        ).toEqual({
            page: 'Invoices/Index',
            invoice_id: null,
            customer_id: null,
        });
    });

    it('has no context without a component', () => {
        expect(deriveInkyContext(undefined, {})).toEqual({
            context: null,
            label: null,
        });
    });

    it('tolerates a page whose prop is missing or malformed', () => {
        expect(
            deriveInkyContext('Invoices/Show', {}).context?.invoice_id,
        ).toBeNull();
        expect(
            deriveInkyContext('Invoices/Show', { invoice: { id: 'x' } }).label,
        ).toBeNull();
    });
});

describe('starterPrompts', () => {
    it('chooses by page', () => {
        expect(starterPrompts('Dashboard')[0]).toBe(
            "What's overdue, and who should I chase first?",
        );
        expect(starterPrompts('Invoices/Show')[0]).toBe(
            'Does this customer usually pay late?',
        );
        expect(starterPrompts('Customers/Show')[0]).toBe(
            'How does this customer usually pay?',
        );
    });

    it('has generic ones for everywhere else', () => {
        expect(starterPrompts('Organizations/Index')).toEqual([
            "What's outstanding right now?",
            'Which invoices are due in the next 7 days?',
        ]);
        expect(starterPrompts(null)).toHaveLength(2);
    });
});

describe('figures and length', () => {
    it('recognises the three kinds and nothing else', () => {
        expect(isKnownFigure({ kind: 'stat' })).toBe(true);
        expect(isKnownFigure({ kind: 'bars' })).toBe(true);
        expect(isKnownFigure({ kind: 'table' })).toBe(true);
        expect(isKnownFigure({ kind: 'pie' })).toBe(false);
        expect(isKnownFigure(null)).toBe(false);
    });

    it('counts characters, not UTF-16 units', () => {
        expect(messageLength('₹₹₹')).toBe(3);
        expect(messageLength('😀😀')).toBe(2);
    });
});
