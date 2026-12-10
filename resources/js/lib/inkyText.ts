/**
 * Inky's answers are plain text with a deliberately tiny markdown subset:
 * paragraphs, **bold**, bulleted and numbered lists. This turns that text
 * into blocks the template draws itself. Nothing here produces HTML, so
 * nothing needs `v-html`, and a customer named `<script>` is only ever text.
 */

export interface InkySpan {
    text: string;
    bold: boolean;
}

export type InkyBlock =
    | { type: 'paragraph'; spans: InkySpan[] }
    | { type: 'bullets'; items: InkySpan[][] }
    | { type: 'numbered'; start: number; items: InkySpan[][] };

interface OpenList {
    type: 'bullets' | 'numbered';
    start: number;
    items: string[];
}

const BULLET = /^ {0,3}[-*]\s+(.*)$/;
const NUMBERED = /^ {0,3}(\d+)\.\s+(.*)$/;

/**
 * `**bold**` to spans. A `**` that never closes is left as it was typed,
 * except while the answer is still arriving, where it opens a bold run that
 * the next chunk closes: otherwise the stars flash on screen for a moment.
 */
function toSpans(text: string, streaming: boolean): InkySpan[] {
    const parts = text.split('**');
    const unclosed = parts.length % 2 === 0;
    const spans: InkySpan[] = [];

    function add(part: string, bold: boolean) {
        if (part === '') {
            return;
        }

        const last = spans[spans.length - 1];

        if (last && last.bold === bold) {
            last.text += part;
        } else {
            spans.push({ text: part, bold });
        }
    }

    parts.forEach((part, index) => {
        const opensUnclosed = unclosed && index === parts.length - 1;

        if (opensUnclosed && !streaming) {
            add(`**${part}`, false);

            return;
        }

        add(part, index % 2 === 1);
    });

    return spans;
}

export function renderInkyText(
    source: string,
    options: { streaming?: boolean } = {},
): InkyBlock[] {
    const streaming = options.streaming ?? false;
    const blocks: InkyBlock[] = [];
    let paragraph: string[] = [];
    let list: OpenList | null = null;

    function closeParagraph() {
        if (paragraph.length > 0) {
            blocks.push({
                type: 'paragraph',
                spans: toSpans(paragraph.join('\n'), streaming),
            });
            paragraph = [];
        }
    }

    function closeList() {
        if (list) {
            const items = list.items.map((item) => toSpans(item, streaming));

            blocks.push(
                list.type === 'bullets'
                    ? { type: 'bullets', items }
                    : { type: 'numbered', start: list.start, items },
            );
            list = null;
        }
    }

    for (const line of source.replace(/\r\n?/g, '\n').split('\n')) {
        if (line.trim() === '') {
            // A blank line ends a paragraph, but a list can run past one:
            // models often space their items out.
            closeParagraph();

            continue;
        }

        const bullet = BULLET.exec(line);
        const numbered = bullet ? null : NUMBERED.exec(line);

        if (bullet || numbered) {
            const type = bullet ? 'bullets' : 'numbered';
            const text = (bullet ? bullet[1] : numbered![2]).trim();

            closeParagraph();

            if (list && list.type !== type) {
                closeList();
            }

            if (text === '') {
                continue;
            }

            if (!list) {
                list = {
                    type,
                    start: numbered ? Number(numbered[1]) : 1,
                    items: [],
                };
            }

            list.items.push(text);

            continue;
        }

        closeList();
        paragraph.push(line.trim());
    }

    closeParagraph();
    closeList();

    return blocks;
}
