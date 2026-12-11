import { describe, expect, it } from 'vitest';
import { renderInkyText } from '@/lib/inkyText';

describe('renderInkyText', () => {
    it('splits paragraphs on blank lines', () => {
        const blocks = renderInkyText('First.\n\nSecond.');

        expect(blocks).toEqual([
            { type: 'paragraph', spans: [{ text: 'First.', bold: false }] },
            { type: 'paragraph', spans: [{ text: 'Second.', bold: false }] },
        ]);
    });

    it('keeps a single newline inside a paragraph', () => {
        const [block] = renderInkyText('Line one\nLine two');

        expect(block).toEqual({
            type: 'paragraph',
            spans: [{ text: 'Line one\nLine two', bold: false }],
        });
    });

    it('bolds **text**', () => {
        const [block] = renderInkyText('Owed: **₹12,000** by **Acme**.');

        expect(block).toEqual({
            type: 'paragraph',
            spans: [
                { text: 'Owed: ', bold: false },
                { text: '₹12,000', bold: true },
                { text: ' by ', bold: false },
                { text: 'Acme', bold: true },
                { text: '.', bold: false },
            ],
        });
    });

    it('does not turn markup into anything: it comes back as the text it is', () => {
        const hostile =
            '<script>alert(1)</script> <img src=x onerror=alert(1)>';
        const [block] = renderInkyText(`**${hostile}**`);

        expect(block).toEqual({
            type: 'paragraph',
            spans: [{ text: hostile, bold: true }],
        });
    });

    it('treats headings, links, code and tables as plain text', () => {
        const source = '# Heading\n[a link](https://x.test) `code` | a | b |';
        const [block] = renderInkyText(source);

        expect(block).toEqual({
            type: 'paragraph',
            spans: [
                {
                    text: '# Heading\n[a link](https://x.test) `code` | a | b |',
                    bold: false,
                },
            ],
        });
    });

    it('reads - and * lines as a bulleted list', () => {
        expect(renderInkyText('- one\n* two **bold**')).toEqual([
            {
                type: 'bullets',
                items: [
                    [{ text: 'one', bold: false }],
                    [
                        { text: 'two ', bold: false },
                        { text: 'bold', bold: true },
                    ],
                ],
            },
        ]);
    });

    it('reads 1. lines as a numbered list that keeps its first number', () => {
        expect(renderInkyText('1. one\n2. two')).toEqual([
            {
                type: 'numbered',
                start: 1,
                items: [
                    [{ text: 'one', bold: false }],
                    [{ text: 'two', bold: false }],
                ],
            },
        ]);

        const [block] = renderInkyText('3. three\n4. four');

        expect(block).toMatchObject({ type: 'numbered', start: 3 });
    });

    it('keeps a list together when items are spaced out by blank lines', () => {
        const blocks = renderInkyText('1. one\n\n2. two\n\n3. three');

        expect(blocks).toHaveLength(1);
        expect(blocks[0]).toMatchObject({ type: 'numbered' });
        expect((blocks[0] as { items: unknown[] }).items).toHaveLength(3);
    });

    it('puts a list straight after a paragraph line into its own block', () => {
        const blocks = renderInkyText(
            'Overdue:\n- Acme\n- Globex\n\nChase Acme first.',
        );

        expect(blocks.map((b) => b.type)).toEqual([
            'paragraph',
            'bullets',
            'paragraph',
        ]);
    });

    it('does not take **bold** at the start of a line for a bullet', () => {
        const [block] = renderInkyText('**Acme** owes the most');

        expect(block.type).toBe('paragraph');
    });

    it('leaves an unclosed ** as typed once the answer is whole', () => {
        const [block] = renderInkyText('Total **12');

        expect(block).toEqual({
            type: 'paragraph',
            spans: [{ text: 'Total **12', bold: false }],
        });
    });

    it('opens bold at an unclosed ** while the answer is still arriving', () => {
        expect(renderInkyText('Total **₹12', { streaming: true })[0]).toEqual({
            type: 'paragraph',
            spans: [
                { text: 'Total ', bold: false },
                { text: '₹12', bold: true },
            ],
        });
        // A lone marker that has just arrived draws nothing yet.
        expect(renderInkyText('Total **', { streaming: true })[0]).toEqual({
            type: 'paragraph',
            spans: [{ text: 'Total ', bold: false }],
        });
    });

    it('returns nothing for empty text', () => {
        expect(renderInkyText('')).toEqual([]);
        expect(renderInkyText('\n\n  \n')).toEqual([]);
    });

    it('accepts CRLF', () => {
        expect(renderInkyText('a\r\n\r\nb')).toHaveLength(2);
    });
});
