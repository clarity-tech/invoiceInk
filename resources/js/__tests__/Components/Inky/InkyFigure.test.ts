import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import InkyFigure from '@/Components/Inky/InkyFigure.vue';
import type { BarsFigure, StatFigure, TableFigure } from '@/lib/inky';

const { closeIfCovering } = vi.hoisted(() => ({ closeIfCovering: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Link: {
        name: 'Link',
        props: ['href'],
        template: '<a :href="href" @click="$emit(\'click\')"><slot /></a>',
    },
}));

vi.mock('@/composables/useInky', () => ({
    useInky: () => ({ closeIfCovering }),
}));

const stat: StatFigure = {
    id: 'f1',
    kind: 'stat',
    title: 'Overdue',
    note: 'Converted at the rate on the invoice date.',
    stats: [
        {
            label: 'Overdue',
            value: { amount: 1234500, currency: 'INR' },
            tone: 'bad',
            hint: '3 invoices',
        },
        { label: 'Customers', value: '2', tone: 'default', hint: null },
        {
            label: 'Collected',
            value: { amount: 50000, currency: 'USD' },
            tone: 'good',
            hint: null,
        },
        { label: 'Due soon', value: '₹9', tone: 'warn', hint: null },
    ],
};

const bars: BarsFigure = {
    id: 'f2',
    kind: 'bars',
    title: 'Last six months',
    note: null,
    currency: 'INR',
    series: [
        { key: 'invoiced', label: 'Invoiced' },
        { key: 'collected', label: 'Collected' },
    ],
    points: [
        {
            label: 'July 2026',
            short: 'Jul',
            values: { invoiced: 1000000, collected: 500000 },
        },
        {
            label: 'August 2026',
            short: 'Aug',
            values: { invoiced: 250000, collected: 0 },
        },
        {
            label: 'September 2026',
            short: 'Sep',
            values: { invoiced: 0, collected: 0 },
        },
    ],
};

const table: TableFigure = {
    id: 'f3',
    kind: 'table',
    title: 'Overdue invoices',
    note: null,
    columns: [
        { key: 'customer', label: 'Customer', align: 'left', kind: 'text' },
        { key: 'due', label: 'Due', align: 'left', kind: 'date' },
        { key: 'balance', label: 'Balance', align: 'right', kind: 'money' },
        { key: 'status', label: 'Status', align: 'left', kind: 'status' },
    ],
    rows: [
        {
            href: '/invoices/12',
            cells: {
                customer:
                    'A very long customer name that goes on and on and on Pvt Ltd',
                due: '2026-03-15',
                balance: { amount: 11800000, currency: 'INR' },
                status: 'partially_paid',
            },
        },
        {
            href: null,
            cells: {
                customer: 'No link <b>Ltd</b>',
                due: null,
                balance: { amount: 100, currency: 'USD' },
                status: 'not-a-status',
            },
        },
        {
            href: 'https://elsewhere.test/steal',
            cells: {
                customer: 'Outside',
                due: '2026-04-01',
                balance: null,
                status: 'paid',
            },
        },
    ],
};

beforeEach(() => closeIfCovering.mockClear());

describe('InkyFigure: stat', () => {
    it('shows the title, each label and value, and the note', () => {
        const wrapper = mount(InkyFigure, { props: { figure: stat } });

        expect(wrapper.find('figcaption').text()).toBe('Overdue');
        expect(wrapper.text()).toContain('₹12,345.00');
        expect(wrapper.text()).toContain('3 invoices');
        expect(wrapper.text()).toContain('$500.00');
        expect(wrapper.text()).toContain(
            'Converted at the rate on the invoice date.',
        );
    });

    it('lets the tone colour the number, as the dashboard does', () => {
        const wrapper = mount(InkyFigure, { props: { figure: stat } });
        const values = wrapper
            .findAll('dd')
            .filter((dd) => dd.classes().includes('font-semibold'));

        expect(
            values.map((v) =>
                v
                    .classes()
                    .find((c) => c.startsWith('text-') && c !== 'text-lg'),
            ),
        ).toEqual([
            'text-destructive',
            'text-foreground',
            'text-success',
            'text-warning',
        ]);
    });

    it('is one column for a single stat', () => {
        const wrapper = mount(InkyFigure, {
            props: { figure: { ...stat, stats: [stat.stats[0]] } },
        });

        expect(wrapper.find('dl').classes()).toContain('grid-cols-1');
    });

    it('has no title bar when the title is empty', () => {
        const wrapper = mount(InkyFigure, {
            props: { figure: { ...stat, title: '' } },
        });

        expect(wrapper.find('figcaption').exists()).toBe(false);
    });
});

describe('InkyFigure: bars', () => {
    it('draws a bar per series per point, in the dashboard colours', () => {
        const wrapper = mount(InkyFigure, { props: { figure: bars } });

        expect(wrapper.findAll('.bg-chart-1.rounded-t')).toHaveLength(3);
        expect(wrapper.findAll('.bg-chart-2.rounded-t')).toHaveLength(3);
    });

    it('sizes every bar against the largest value in either series', () => {
        const wrapper = mount(InkyFigure, { props: { figure: bars } });
        const heights = wrapper
            .findAll('.rounded-t')
            .map((bar) => (bar.element as HTMLElement).style.height);

        // July invoiced is the peak; collected is half of it; August invoiced a quarter.
        expect(heights).toEqual(['100%', '50%', '25%', '0%', '0%', '0%']);
    });

    it('labels each group and writes the amounts without a hover', () => {
        const text = mount(InkyFigure, { props: { figure: bars } }).text();

        expect(text).toContain('Jul');
        expect(text).toContain('Aug');
        expect(text).toContain('₹10k');
        expect(text).toContain('₹5k');
        expect(text).toContain('₹2.5k');
    });

    it('has a legend and an axis scaled to the peak', () => {
        const text = mount(InkyFigure, { props: { figure: bars } }).text();

        expect(text).toContain('Invoiced');
        expect(text).toContain('Collected');
        expect(text).toContain('₹10k');
        expect(text).toContain('₹5k');
    });

    it('gives a screen reader the numbers the picture shows', () => {
        const wrapper = mount(InkyFigure, { props: { figure: bars } });
        const items = wrapper.findAll('ul.sr-only li').map((li) => li.text());

        expect(items).toContain('July 2026 Invoiced: ₹10,000.00');
        expect(items).toContain('July 2026 Collected: ₹5,000.00');
    });

    it('draws one series with one colour', () => {
        const wrapper = mount(InkyFigure, {
            props: {
                figure: {
                    ...bars,
                    series: [bars.series[0]],
                },
            },
        });

        expect(wrapper.findAll('.bg-chart-1.rounded-t')).toHaveLength(3);
        expect(wrapper.findAll('.bg-chart-2.rounded-t')).toHaveLength(0);
    });

    it('says so instead of drawing empty bars', () => {
        const wrapper = mount(InkyFigure, {
            props: {
                figure: {
                    ...bars,
                    points: bars.points.map((p) => ({ ...p, values: {} })),
                },
            },
        });

        expect(wrapper.findAll('.rounded-t')).toHaveLength(0);
        expect(wrapper.text()).toContain('Nothing to plot');
    });

    it('treats JPY, which has no minor unit, as whole yen', () => {
        const wrapper = mount(InkyFigure, {
            props: {
                figure: {
                    ...bars,
                    currency: 'JPY',
                    series: [bars.series[0]],
                    points: [
                        {
                            label: 'July',
                            short: 'Jul',
                            values: { invoiced: 12000 },
                        },
                    ],
                },
            },
        });

        expect(wrapper.text()).toContain('¥12k');
    });

    it('thins the amounts out when there are too many groups to fit them', () => {
        const points = Array.from({ length: 12 }, (_, i) => ({
            label: `Month ${i}`,
            short: `M${i}`,
            values: { invoiced: (i + 1) * 100000, collected: 1 },
        }));
        const wrapper = mount(InkyFigure, {
            props: { figure: { ...bars, points } },
        });
        const amounts = wrapper.findAll('.text-\\[10px\\]');

        // Every second group, first series only.
        expect(amounts).toHaveLength(6);
    });
});

describe('InkyFigure: table', () => {
    function rows() {
        return mount(InkyFigure, { props: { figure: table } }).findAll(
            '[data-figure-row]',
        );
    }

    it('names each row, puts the money on the right under its label, and the rest beneath', () => {
        const first = rows()[0];

        expect(first.text()).toContain('A very long customer name');
        // The money column leads the right-hand side, with its label.
        expect(first.find('.text-right').text()).toContain('₹1,18,000.00');
        expect(first.find('.text-right').text()).toContain('Balance');
        // The date keeps its label; the status is its badge.
        expect(first.text()).toContain('Due 15 Mar 2026');
        expect(first.text()).toContain('Partially Paid');
    });

    it('labels the name for a screen reader', () => {
        expect(rows()[0].find('.sr-only').text()).toBe('Customer:');
    });

    it('makes a row with an in-app href a real link, and only one per row', () => {
        const wrapper = mount(InkyFigure, { props: { figure: table } });
        const links = wrapper.findAll('a');

        expect(links).toHaveLength(1);
        expect(links[0].attributes('href')).toBe('/invoices/12');
        expect(rows()[0].find('a').text()).toContain(
            'A very long customer name',
        );
    });

    it('does not link a row without an href, or one that leaves the app', () => {
        const [, noHref, outside] = rows();

        expect(noHref.find('a').exists()).toBe(false);
        expect(outside.find('a').exists()).toBe(false);
    });

    it('steps the panel aside on a phone when a row is followed', async () => {
        const wrapper = mount(InkyFigure, { props: { figure: table } });

        await wrapper.find('a').trigger('click');

        expect(closeIfCovering).toHaveBeenCalled();
    });

    it('never cuts a name short: it wraps onto as many lines as it needs', () => {
        const name = rows()[0].find('[data-figure-name]');

        // Neither `truncate` nor a line clamp: the name is what the row is for.
        expect(name.classes().join(' ')).not.toMatch(/truncate|line-clamp/);
        expect(name.classes()).toContain('break-words');
        expect(name.text()).toContain(
            'A very long customer name that goes on and on and on Pvt Ltd',
        );
        // The row's text can shrink to make room for the figure.
        expect(rows()[0].find('.min-w-0.flex-1').exists()).toBe(true);
    });

    it('keeps names and invoice numbers whole, with the figure beside them', () => {
        const wrapper = mount(InkyFigure, {
            props: {
                figure: {
                    ...table,
                    columns: [
                        {
                            key: 'number',
                            label: 'Invoice',
                            align: 'left',
                            kind: 'text',
                        },
                        {
                            key: 'customer',
                            label: 'Customer',
                            align: 'left',
                            kind: 'text',
                        },
                        {
                            key: 'due',
                            label: 'Due',
                            align: 'left',
                            kind: 'date',
                        },
                        {
                            key: 'balance',
                            label: 'Balance',
                            align: 'right',
                            kind: 'money',
                        },
                        {
                            key: 'status',
                            label: 'Status',
                            align: 'left',
                            kind: 'status',
                        },
                    ],
                    rows: [
                        {
                            href: '/invoices/4',
                            cells: {
                                number: 'INV-2025-26-0004',
                                customer: 'BrightCare Health India Pvt Ltd',
                                due: '2026-03-15',
                                balance: { amount: 11800000, currency: 'INR' },
                                status: 'sent',
                            },
                        },
                    ],
                },
            },
        });
        const row = wrapper.find('[data-figure-row]');

        expect(row.find('[data-figure-name]').text()).toContain(
            'INV-2025-26-0004',
        );
        // The second text column is in full on the quiet line, not cut.
        expect(row.text()).toContain(
            'Customer BrightCare Health India Pvt Ltd',
        );
        expect(row.text()).not.toContain('…');
        expect(row.text()).not.toContain('...');
        // The figure keeps its width.
        expect(row.find('.text-right').classes()).toEqual(
            expect.arrayContaining(['shrink-0', 'whitespace-nowrap']),
        );
        expect(row.find('a').attributes('href')).toBe('/invoices/4');
    });

    it('keeps markup in a cell as text', () => {
        const [, noHref] = rows();

        expect(noHref.text()).toContain('No link <b>Ltd</b>');
        expect(noHref.find('b').exists()).toBe(false);
    });

    it('leaves out an empty cell, and shows plain text for a status it does not know', () => {
        const [, noHref, outside] = rows();

        // No due date, so no "Due" at all; an unknown status is not a badge.
        expect(noHref.text()).not.toContain('Due');
        expect(noHref.text()).toContain('not-a-status');
        // No balance, so no right-hand figure.
        expect(outside.find('.text-right').exists()).toBe(false);
    });

    it('reads a date as the day it names, whatever the time zone', () => {
        // 2026-03-15 parsed as UTC midnight is the 14th west of Greenwich.
        const original = process.env.TZ;

        process.env.TZ = 'America/Los_Angeles';

        try {
            expect(rows()[0].text()).toContain('15 Mar 2026');
        } finally {
            if (original === undefined) {
                delete process.env.TZ;
            } else {
                process.env.TZ = original;
            }
        }
    });

    it('puts a second money column on the quiet line, labelled', () => {
        const wrapper = mount(InkyFigure, {
            props: {
                figure: {
                    ...table,
                    columns: [
                        ...table.columns,
                        {
                            key: 'paid',
                            label: 'Paid',
                            align: 'right',
                            kind: 'money',
                        },
                    ],
                    rows: [
                        {
                            href: null,
                            cells: {
                                ...table.rows[0].cells,
                                paid: { amount: 500000, currency: 'INR' },
                            },
                        },
                    ],
                },
            },
        });
        const row = wrapper.find('[data-figure-row]');

        expect(row.find('.text-right').text()).toContain('₹1,18,000.00');
        expect(row.text()).toContain('Paid ₹5,000.00');
    });

    it('still works for a table with no money column', () => {
        const wrapper = mount(InkyFigure, {
            props: {
                figure: {
                    ...table,
                    columns: [table.columns[0], table.columns[1]],
                    rows: [{ href: null, cells: table.rows[0].cells }],
                },
            },
        });

        expect(wrapper.text()).toContain('Due 15 Mar 2026');
        expect(wrapper.find('.text-right').exists()).toBe(false);
    });

    it('says when there is nothing to show', () => {
        const wrapper = mount(InkyFigure, {
            props: { figure: { ...table, rows: [] } },
        });

        expect(wrapper.text()).toContain('Nothing to show');
    });
});
