<?php

use App\Enums\InvoiceStatus;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use App\Services\DashboardFigures;
use App\Support\InvoiceListSummary;

/*
 * The dashboard's money figures say what their labels say:
 *
 * - Total Invoiced is what was billed in the period: issued in it, and neither
 *   a draft nor void.
 * - Collected is the payments dated in the period, whenever their invoice was
 *   issued, TDS withheld included.
 * - Outstanding and Overdue are what is owed now, whatever the period.
 *
 * "Today" is Friday 4 December 2026, so "this month" is December and "last
 * month" is November. Amounts are in paise and fils. A dirham invoice carries
 * an exchange rate of 22.5 to the rupee, which converts every amount used here
 * exactly, so the expected figures below are plain sums.
 */

beforeEach(function () {
    $this->travelTo('2026-12-04 10:00:00');

    $this->organization = createOrganizationWithLocation(['currency' => 'INR']);
    $this->actingAs($this->organization->owner);
    $this->northwind = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $this->organization);
    $this->lakeside = createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $this->organization);
});

/**
 * An invoice, sent and not yet due unless told otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function figuresInvoice(array $attributes, Customer $customer, ?Organization $organization = null): Invoice
{
    return createInvoiceWithItems(
        array_merge([
            'status' => InvoiceStatus::SENT,
            'currency' => 'INR',
            'issued_at' => '2026-12-01',
            'due_at' => '2027-01-05',
        ], $attributes),
        null,
        $organization ?? test()->organization,
        $customer,
    );
}

/** A payment, recorded against the invoice the way PaymentService does. */
function figuresPayment(Invoice $invoice, int $amount, string $date, int $tds = 0): Payment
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

/**
 * One set of invoices and payments, each row there to break one rule.
 *
 * Billed in December:
 *   ₹1,00,000.00 unpaid (Northwind), ₹30,000.00 paid in full on the last day
 *   of the month (Northwind), AED 2,000.00 unpaid (Lakeside).
 * Billed earlier, but with December payments or still owed:
 *   ₹50,000.00 from November, part paid in December with TDS; AED 8,900.00
 *   from November, overdue; AED 1,000.00 from November, part paid in December.
 * Billed in October, paid in November: ₹12,000.00.
 * Not billed: a ₹70,000.00 void invoice paid in December, a ₹40,000.00 draft,
 *   a ₹90,000.00 estimate, a ₹60,000.00 deleted invoice paid in December.
 * Another organization's: ₹80,000.00 billed and paid in December.
 */
function seedDashboardFigures(): void
{
    $northwind = test()->northwind;
    $lakeside = test()->lakeside;

    figuresInvoice(['total' => 10000000], $northwind);

    $paidInFull = figuresInvoice(['status' => InvoiceStatus::PAID, 'total' => 3000000], $northwind);
    figuresPayment($paidInFull, 3000000, '2026-12-31');

    figuresInvoice(['total' => 200000, 'currency' => 'AED', 'exchange_rate' => 22.5, 'issued_at' => '2026-12-02'], $lakeside);

    $partPaidRupees = figuresInvoice(['status' => InvoiceStatus::PARTIALLY_PAID, 'total' => 5000000, 'issued_at' => '2026-11-10', 'due_at' => '2026-11-25'], $northwind);
    figuresPayment($partPaidRupees, 2000000, '2026-12-03', tds: 500000);

    figuresInvoice(['total' => 890000, 'currency' => 'AED', 'exchange_rate' => 22.5, 'issued_at' => '2026-11-01', 'due_at' => '2026-11-20'], $lakeside);

    $partPaidDirhams = figuresInvoice(['status' => InvoiceStatus::PARTIALLY_PAID, 'total' => 100000, 'currency' => 'AED', 'exchange_rate' => 22.5, 'issued_at' => '2026-11-05'], $lakeside);
    figuresPayment($partPaidDirhams, 40000, '2026-12-02');

    $paidLastMonth = figuresInvoice(['status' => InvoiceStatus::PAID, 'total' => 1200000, 'issued_at' => '2026-10-15', 'due_at' => '2026-11-14'], $northwind);
    figuresPayment($paidLastMonth, 1200000, '2026-11-20');

    $void = figuresInvoice(['status' => InvoiceStatus::VOID, 'total' => 7000000, 'issued_at' => '2026-12-02'], $northwind);
    figuresPayment($void, 7000000, '2026-12-02');

    figuresInvoice(['status' => InvoiceStatus::DRAFT, 'total' => 4000000, 'issued_at' => '2026-12-03'], $northwind);

    figuresInvoice(['type' => 'estimate', 'total' => 9000000, 'due_at' => '2026-11-01'], $northwind);

    $deleted = figuresInvoice(['status' => InvoiceStatus::PAID, 'total' => 6000000], $northwind);
    figuresPayment($deleted, 6000000, '2026-12-05');
    $deleted->delete();

    $other = createOrganizationWithLocation(['currency' => 'INR'], [], createUserWithTeam());
    $strangers = createCustomerWithLocation(['name' => 'Bayview Foods'], [], $other);
    $theirs = figuresInvoice(['status' => InvoiceStatus::PAID, 'total' => 8000000], $strangers, $other);
    figuresPayment($theirs, 8000000, '2026-12-02');
}

/** @return mixed One prop of the dashboard for the period. */
function dashboardProp(string $key, string $period = 'this_month'): mixed
{
    return test()->get(route('dashboard', ['period' => $period]))->assertOk()->inertiaProps($key);
}

describe('total invoiced', function () {
    it('adds up what was billed in the period, leaving out drafts, void invoices, estimates, deleted invoices and other organizations', function () {
        seedDashboardFigures();

        // ₹1,00,000.00 + ₹30,000.00 + AED 2,000.00 at 22.5 = ₹45,000.00.
        expect(dashboardProp('stats'))->toMatchArray([
            'total_revenue' => 17500000,
            'invoice_count' => 3,
            'paid_count' => 1,
        ]);
    });

    it('follows the period selected', function () {
        seedDashboardFigures();

        // November: ₹50,000.00, AED 8,900.00 and AED 1,000.00 at 22.5.
        expect(dashboardProp('stats', 'last_month'))->toMatchArray([
            'total_revenue' => 27275000,
            'invoice_count' => 3,
        ]);
    });
});

describe('collected', function () {
    it('adds up the payments dated in the period, TDS included, whenever the invoice was issued', function () {
        seedDashboardFigures();

        // ₹20,000.00 + ₹5,000.00 TDS on a November invoice, ₹30,000.00 on the
        // 31st, and AED 400.00 at 22.5 = ₹9,000.00. The void, deleted and
        // other organization's payments are not in it.
        expect(dashboardProp('stats'))->toMatchArray([
            'total_collected' => 6400000,
            'payment_count' => 3,
        ]);
    });

    it('counts a payment in the month it was made, not the month of its invoice', function () {
        seedDashboardFigures();

        // The October invoice's ₹12,000.00 arrived on 20 November.
        expect(dashboardProp('stats', 'last_month'))->toMatchArray([
            'total_collected' => 1200000,
            'payment_count' => 1,
        ]);
    });
});

describe('outstanding and overdue', function () {
    it('is what is owed now, whatever the period', function (string $period) {
        seedDashboardFigures();

        // Outstanding: ₹1,00,000.00, ₹25,000.00 left on the part paid one and
        // the ₹40,000.00 draft, with AED 8,900.00, 2,000.00 and 600.00 at
        // 22.5. Overdue: ₹25,000.00 and AED 8,900.00 at 22.5.
        expect(dashboardProp('stats', $period))->toMatchArray([
            'total_outstanding' => 42375000,
            'overdue_amount' => 22525000,
            'overdue_count' => 2,
        ]);
    })->with(['this_week', 'this_month', 'last_month', 'this_year', 'all_time']);

    it('says when what is owed was converted from another currency, even if the period has none', function () {
        figuresInvoice(['total' => 890000, 'currency' => 'AED', 'exchange_rate' => 22.5, 'issued_at' => '2026-11-01', 'due_at' => '2026-11-20'], test()->lakeside);

        expect(dashboardProp('stats'))->toMatchArray(['owed_in_other_currency' => true])
            ->and(dashboardProp('currencyBreakdown'))->toBe([]);
    });

    it('does not say so when everything owed is in the organization\'s own currency', function () {
        figuresInvoice(['total' => 100000], test()->northwind);

        expect(dashboardProp('stats'))->toMatchArray(['owed_in_other_currency' => false]);
    });

    it('counts the same invoices as the strip above the invoice list, per currency', function () {
        seedDashboardFigures();
        $summary = InvoiceListSummary::for(test()->organization);
        $rates = ['INR' => 1, 'AED' => 22.5];
        $converted = fn (array $rows): int => (int) array_sum(array_map(fn (array $row): float => $row['amount'] * $rates[$row['currency']], $rows));

        expect(dashboardProp('stats'))->toMatchArray([
            'total_outstanding' => $converted($summary['outstanding']),
            'overdue_amount' => $converted($summary['overdue']),
            'overdue_count' => array_sum(array_column($summary['overdue'], 'count')),
            'total_collected' => $converted($summary['paid_this_month']),
        ]);
    });
});

describe('six month trend', function () {
    it('shows invoiced by the month issued and collected by the month paid', function () {
        seedDashboardFigures();

        expect(dashboardProp('monthlyTrend'))->toBe([
            ['label' => 'Jul 2026', 'short' => 'Jul', 'invoiced' => 0, 'collected' => 0],
            ['label' => 'Aug 2026', 'short' => 'Aug', 'invoiced' => 0, 'collected' => 0],
            ['label' => 'Sep 2026', 'short' => 'Sep', 'invoiced' => 0, 'collected' => 0],
            ['label' => 'Oct 2026', 'short' => 'Oct', 'invoiced' => 1200000, 'collected' => 0],
            ['label' => 'Nov 2026', 'short' => 'Nov', 'invoiced' => 27275000, 'collected' => 1200000],
            ['label' => 'Dec 2026', 'short' => 'Dec', 'invoiced' => 17500000, 'collected' => 6400000],
        ]);
    });

    it('counts months back from the first, so the 31st skips none', function () {
        $this->travelTo('2026-03-31 10:00:00');

        expect(collect(dashboardProp('monthlyTrend'))->pluck('label')->all())
            ->toBe(['Oct 2025', 'Nov 2025', 'Dec 2025', 'Jan 2026', 'Feb 2026', 'Mar 2026']);
    });

    it('takes "last month" to be the month before, on the last days of a longer one', function (string $today, string $from, string $to) {
        $this->travelTo($today.' 10:00:00');

        ['start' => $start, 'end' => $end] = app(DashboardFigures::class)->range('last_month');

        expect([$start->toDateString(), $end->toDateString()])->toBe([$from, $to]);
    })->with([
        'March after February' => ['2026-03-31', '2026-02-01', '2026-02-28'],
        'a leap February' => ['2028-03-30', '2028-02-01', '2028-02-29'],
        '31 December' => ['2026-12-31', '2026-11-01', '2026-11-30'],
        'January' => ['2027-01-31', '2026-12-01', '2026-12-31'],
    ]);
});

describe('currencies', function () {
    it('lists what each currency billed and collected in the period, in its own units', function () {
        seedDashboardFigures();

        expect(dashboardProp('currencyBreakdown'))->toBe([
            ['currency' => 'INR', 'invoice_count' => 2, 'total' => 13000000, 'collected' => 5500000],
            ['currency' => 'AED', 'invoice_count' => 1, 'total' => 200000, 'collected' => 40000],
        ]);
    });
});

describe('top customers', function () {
    it('ranks by what was billed in the period, leaving out drafts and void invoices', function () {
        seedDashboardFigures();

        $customers = collect(dashboardProp('topCustomers'))
            ->map(fn (array $row): array => [$row['name'], $row['invoice_count'], $row['total']])
            ->all();

        expect($customers)->toBe([
            ['Northwind Traders', 2, 13000000],
            ['Lakeside Clinic', 1, 4500000],
        ]);
    });
});

describe('organizations', function () {
    it('shows each organization only its own invoices and payments', function () {
        seedDashboardFigures();
        $other = Organization::where('id', '!=', test()->organization->id)->sole();
        $this->actingAs($other->owner);

        expect(dashboardProp('stats'))->toMatchArray([
            'total_revenue' => 8000000,
            'total_collected' => 8000000,
            'payment_count' => 1,
            'total_outstanding' => 0,
            'overdue_amount' => 0,
            'overdue_count' => 0,
        ]);
    });

    it('shows zeros to an organization with nothing yet', function () {
        expect(dashboardProp('stats'))->toMatchArray([
            'total_revenue' => 0,
            'total_collected' => 0,
            'payment_count' => 0,
            'total_outstanding' => 0,
            'overdue_amount' => 0,
            'overdue_count' => 0,
        ])
            ->and(dashboardProp('currencyBreakdown'))->toBe([])
            ->and(array_sum(array_column(dashboardProp('monthlyTrend'), 'collected')))->toBe(0);
    });
});
