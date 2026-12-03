<?php

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Support\InvoiceListSummary;
use Illuminate\Support\Facades\DB;

/*
 * The strip above the list: Outstanding, Overdue and Paid this month, each
 * per currency and each the same invoices as the list its link opens.
 *
 * "Today" is Friday 4 December 2026.
 */

beforeEach(function () {
    $this->travelTo('2026-12-04 10:00:00');

    $this->organization = createOrganizationWithLocation(['currency' => 'INR']);
    $this->actingAs($this->organization->owner);
    $this->customer = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $this->organization);
});

/**
 * An invoice, sent and due next month unless told otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function summaryInvoice(array $attributes = []): Invoice
{
    return createInvoiceWithItems(
        array_merge([
            'status' => InvoiceStatus::SENT,
            'currency' => 'INR',
            'issued_at' => '2026-11-20',
            'due_at' => '2027-01-05',
            'total' => 100000,
        ], $attributes),
        null,
        test()->organization,
        test()->customer,
    );
}

function paymentOn(Invoice $invoice, int $amount, string $date, int $tds = 0): Payment
{
    $payment = Payment::create([
        'invoice_id' => $invoice->id,
        'amount' => $amount,
        'tds_amount' => $tds,
        'currency' => $invoice->currency,
        'payment_date' => $date,
        'payment_method' => 'bank_transfer',
    ]);

    $invoice->forceFill(['amount_paid' => $invoice->amount_paid + $amount + $tds])->saveQuietly();

    return $payment;
}

/** @return array<string, mixed>|null */
function listSummary(): ?array
{
    return test()->get(route('invoices.index'))->assertOk()->inertiaProps('summary');
}

describe('outstanding', function () {
    it('adds up what is owed per currency, never across them', function () {
        summaryInvoice(['currency' => 'INR', 'total' => 11800000]);
        summaryInvoice(['currency' => 'INR', 'total' => 5900000]);
        summaryInvoice(['currency' => 'AED', 'total' => 2625000]);

        expect(listSummary()['outstanding'])->toBe([
            ['currency' => 'INR', 'amount' => 17700000, 'count' => 2],
            ['currency' => 'AED', 'amount' => 2625000, 'count' => 1],
        ]);
    });

    it('counts only the remaining balance of a part-paid invoice', function () {
        $invoice = summaryInvoice(['status' => InvoiceStatus::PARTIALLY_PAID, 'total' => 11800000]);
        paymentOn($invoice, 4000000, '2026-11-25', tds: 1000000);

        expect(listSummary()['outstanding'])->toBe([
            ['currency' => 'INR', 'amount' => 6800000, 'count' => 1],
        ]);
    });

    it('leaves out paid and void invoices, estimates and deleted invoices', function () {
        summaryInvoice(['total' => 100000]);
        summaryInvoice(['status' => InvoiceStatus::PAID, 'amount_paid' => 500000, 'total' => 500000]);
        summaryInvoice(['status' => InvoiceStatus::VOID, 'total' => 700000]);
        summaryInvoice(['type' => 'estimate', 'total' => 900000]);
        summaryInvoice(['total' => 300000])->delete();

        expect(listSummary()['outstanding'])->toBe([
            ['currency' => 'INR', 'amount' => 100000, 'count' => 1],
        ]);
    });

    it('counts drafts, as the overdue rule does', function () {
        summaryInvoice(['status' => InvoiceStatus::DRAFT, 'issued_at' => null, 'total' => 250000]);

        expect(listSummary()['outstanding'])->toBe([
            ['currency' => 'INR', 'amount' => 250000, 'count' => 1],
        ]);
    });
});

describe('overdue', function () {
    it('takes only what was due before today', function () {
        summaryInvoice(['due_at' => '2026-12-03', 'total' => 100000, 'currency' => 'AED']);
        $partPaid = summaryInvoice(['status' => InvoiceStatus::PARTIALLY_PAID, 'due_at' => '2026-11-01', 'total' => 400000]);
        paymentOn($partPaid, 150000, '2026-11-15');
        summaryInvoice(['due_at' => '2026-12-04', 'total' => 900000]);
        summaryInvoice(['due_at' => '2026-12-20', 'total' => 800000]);
        summaryInvoice(['status' => InvoiceStatus::VOID, 'due_at' => '2026-11-01', 'total' => 700000]);
        summaryInvoice(['type' => 'estimate', 'due_at' => '2026-11-01', 'total' => 600000]);

        expect(listSummary()['overdue'])->toBe([
            ['currency' => 'INR', 'amount' => 250000, 'count' => 1],
            ['currency' => 'AED', 'amount' => 100000, 'count' => 1],
        ]);
    });
});

describe('paid this month', function () {
    it('adds up this month\'s payments per currency, TDS included', function () {
        $rupees = summaryInvoice(['total' => 11800000]);
        paymentOn($rupees, 5000000, '2026-12-01', tds: 200000);
        paymentOn($rupees, 1000000, '2026-12-03');
        paymentOn($rupees, 700000, '2026-11-30');

        $dirhams = summaryInvoice(['currency' => 'AED', 'total' => 2625000]);
        paymentOn($dirhams, 2625000, '2026-12-02');

        expect(listSummary()['paid_this_month'])->toBe([
            ['currency' => 'INR', 'amount' => 6200000, 'count' => 1],
            ['currency' => 'AED', 'amount' => 2625000, 'count' => 1],
        ]);
    });

    it('leaves out payments on void and deleted invoices', function () {
        paymentOn(summaryInvoice(['status' => InvoiceStatus::VOID]), 50000, '2026-12-02');

        $deleted = summaryInvoice();
        paymentOn($deleted, 60000, '2026-12-02');
        $deleted->delete();

        paymentOn(summaryInvoice(), 70000, '2026-12-02');

        expect(listSummary()['paid_this_month'])->toBe([
            ['currency' => 'INR', 'amount' => 70000, 'count' => 1],
        ]);
    });

    it('counts the first and the last day of the month, and neither neighbour', function () {
        $this->travelTo('2026-12-31 18:00:00');

        $invoice = summaryInvoice(['total' => 1000000]);
        paymentOn($invoice, 1000, '2026-11-30');
        paymentOn($invoice, 2000, '2026-12-01');
        paymentOn($invoice, 3000, '2026-12-31');
        paymentOn($invoice, 4000, '2027-01-01');

        expect(listSummary()['paid_this_month'])->toBe([
            ['currency' => 'INR', 'amount' => 5000, 'count' => 1],
        ]);

        $listed = collect($this->get(route('invoices.index', ['paid' => 'this_month']))->inertiaProps('invoices.data'));

        expect($listed->pluck('id')->all())->toBe([$invoice->id]);
    });

    it('lists an invoice paid only on the last day of the month', function () {
        $this->travelTo('2026-12-31 18:00:00');

        $lastDay = summaryInvoice(['invoice_number' => 'INV-LAST-DAY']);
        paymentOn($lastDay, 3000, '2026-12-31');
        paymentOn(summaryInvoice(['invoice_number' => 'INV-NOVEMBER']), 3000, '2026-11-30');

        $listed = collect($this->get(route('invoices.index', ['paid' => 'this_month']))->inertiaProps('invoices.data'));

        expect($listed->pluck('invoice_number')->all())->toBe(['INV-LAST-DAY']);
    });

    it('is empty when nothing came in this month', function () {
        paymentOn(summaryInvoice(), 70000, '2026-11-28');

        expect(listSummary()['paid_this_month'])->toBe([]);
    });
});

it('never counts another organization\'s invoices or payments', function () {
    $mine = summaryInvoice(['due_at' => '2026-11-01', 'total' => 100000]);
    paymentOn($mine, 10000, '2026-12-01');

    $other = createOrganizationWithLocation(['currency' => 'INR'], [], createUserWithTeam());
    $theirs = createInvoiceWithItems(
        ['status' => 'sent', 'currency' => 'INR', 'due_at' => '2026-11-01', 'total' => 999999],
        null,
        $other,
    );
    paymentOn($theirs, 99999, '2026-12-01');

    expect(listSummary())->toBe([
        'outstanding' => [['currency' => 'INR', 'amount' => 90000, 'count' => 1]],
        'overdue' => [['currency' => 'INR', 'amount' => 90000, 'count' => 1]],
        'paid_this_month' => [['currency' => 'INR', 'amount' => 10000, 'count' => 1]],
    ]);
});

it('is absent for an organization with no invoices, estimates or not', function () {
    expect(listSummary())->toBeNull();

    summaryInvoice(['type' => 'estimate']);

    expect(listSummary())->toBeNull();
});

it('is worked out in a fixed number of queries, however many invoices there are', function () {
    $queriesFor = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        InvoiceListSummary::for($this->organization);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    paymentOn(summaryInvoice(['due_at' => '2026-11-01']), 1000, '2026-12-01');
    $few = $queriesFor();

    foreach (range(1, 15) as $n) {
        paymentOn(summaryInvoice(['due_at' => '2026-11-01', 'currency' => $n % 2 ? 'AED' : 'INR']), 1000, '2026-12-01');
    }

    expect($queriesFor())->toBe($few)->toBe(4);
});

/*
 * The link under each figure opens the list on exactly the invoices the
 * figure adds up: same count, and the same balance per currency.
 */
describe('the links', function () {
    beforeEach(function () {
        summaryInvoice(['currency' => 'INR', 'due_at' => '2026-11-01', 'total' => 300000]);
        summaryInvoice(['currency' => 'AED', 'due_at' => '2026-11-10', 'total' => 450000]);
        summaryInvoice(['currency' => 'INR', 'status' => InvoiceStatus::DRAFT, 'issued_at' => null, 'due_at' => '2026-11-15', 'total' => 120000]);
        summaryInvoice(['currency' => 'INR', 'due_at' => '2027-01-10', 'total' => 800000]);
        summaryInvoice(['type' => 'estimate', 'due_at' => '2026-11-01', 'total' => 500000]);
        summaryInvoice(['status' => InvoiceStatus::VOID, 'due_at' => '2026-11-01', 'total' => 500000]);

        $partPaid = summaryInvoice(['currency' => 'AED', 'status' => InvoiceStatus::PARTIALLY_PAID, 'due_at' => '2026-11-20', 'total' => 1000000]);
        paymentOn($partPaid, 400000, '2026-12-02');

        $paid = summaryInvoice(['currency' => 'INR', 'status' => InvoiceStatus::PAID, 'total' => 200000]);
        paymentOn($paid, 200000, '2026-12-01');
        paymentOn(summaryInvoice(['currency' => 'INR', 'status' => InvoiceStatus::PAID, 'total' => 50000]), 50000, '2026-10-01');
    });

    /**
     * Per currency, the count and the balance (or, for payments, the amount
     * paid this month) of the invoices the list shows for a query.
     *
     * @param  array<string, string>  $query
     * @return list<array{currency: string, amount: int, count: int}>
     */
    function listedFigures(array $query, string $measure): array
    {
        $rows = collect(test()->get(route('invoices.index', [...$query, 'type' => 'invoice']))->assertOk()->inertiaProps('invoices.data'));

        return $rows->groupBy('currency')
            ->map(fn ($group, $currency) => [
                'currency' => $currency,
                'amount' => $measure === 'balance'
                    ? $group->sum('remaining_balance')
                    : (int) Payment::whereIn('invoice_id', $group->pluck('id'))
                        ->where('payment_date', '>=', '2026-12-01')
                        ->where('payment_date', '<', '2027-01-01')
                        ->sum(DB::raw('amount + tds_amount')),
                'count' => $group->count(),
            ])
            ->sortBy(fn ($row) => ($row['currency'] === 'INR' ? '0' : '1').$row['currency'])
            ->values()
            ->all();
    }

    it('opens Outstanding on the invoices it adds up', function () {
        expect(listedFigures(['outstanding' => '1'], 'balance'))
            ->toBe(listSummary()['outstanding'])
            ->and(listSummary()['outstanding'])->toBe([
                ['currency' => 'INR', 'amount' => 1220000, 'count' => 3],
                ['currency' => 'AED', 'amount' => 1050000, 'count' => 2],
            ]);
    });

    it('opens Overdue on the invoices it adds up', function () {
        expect(listedFigures(['overdue' => '1'], 'balance'))
            ->toBe(listSummary()['overdue'])
            ->and(listSummary()['overdue'])->toBe([
                ['currency' => 'INR', 'amount' => 420000, 'count' => 2],
                ['currency' => 'AED', 'amount' => 1050000, 'count' => 2],
            ]);
    });

    it('opens Paid this month on the invoices it adds up', function () {
        expect(listedFigures(['paid' => 'this_month'], 'payments'))
            ->toBe(listSummary()['paid_this_month'])
            ->and(listSummary()['paid_this_month'])->toBe([
                ['currency' => 'INR', 'amount' => 200000, 'count' => 1],
                ['currency' => 'AED', 'amount' => 400000, 'count' => 1],
            ]);
    });
});

describe('the list filters the strip links to', function () {
    it('hands back outstanding and paid as applied, ignoring a paid period it does not know', function () {
        $this->get(route('invoices.index', ['outstanding' => '1', 'paid' => 'last_year']))
            ->assertInertia(fn ($page) => $page
                ->where('filters.outstanding', true)
                ->where('filters.paid', null));

        $this->get(route('invoices.index', ['paid' => 'this_month']))
            ->assertInertia(fn ($page) => $page
                ->where('filters.outstanding', false)
                ->where('filters.paid', 'this_month'));
    });

    it('keeps the toggles and the page size in the page links', function () {
        foreach (range(1, 12) as $n) {
            paymentOn(summaryInvoice(['invoice_number' => sprintf('INV-%03d', $n), 'total' => 100000]), 1000, '2026-12-02');
        }
        summaryInvoice(['invoice_number' => 'INV-SETTLED', 'status' => InvoiceStatus::PAID, 'amount_paid' => 100000, 'total' => 100000]);

        $this->get(route('invoices.index', ['type' => 'invoice', 'outstanding' => '1', 'paid' => 'this_month', 'per_page' => '10']))
            ->assertInertia(fn ($page) => $page
                ->where('filters.per_page', 10)
                ->where('invoices.total', 12)
                ->has('invoices.data', 10)
                ->where('invoices.next_page_url', fn (string $url) => str_contains($url, 'outstanding=1')
                    && str_contains($url, 'paid=this_month')
                    && str_contains($url, 'per_page=10')));
    });

    it('leaves estimates out of Outstanding even on the All tab', function () {
        summaryInvoice(['invoice_number' => 'INV-OWED']);
        summaryInvoice(['invoice_number' => 'EST-SENT', 'type' => 'estimate']);

        $numbers = collect($this->get(route('invoices.index', ['outstanding' => '1']))->inertiaProps('invoices.data'))
            ->pluck('invoice_number')
            ->all();

        expect($numbers)->toBe(['INV-OWED']);
    });
});
