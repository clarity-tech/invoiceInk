<?php

use App\Ai\Inky\AliasBook;
use App\Ai\Inky\FigureCollector;
use App\Ai\Inky\InkyRun;
use App\Ai\Inky\Masker;
use App\Ai\Tools\BusinessSnapshotTool;
use App\Ai\Tools\CustomerPaymentHabitsTool;
use App\Ai\Tools\CustomersOwingTool;
use App\Ai\Tools\FindEstimatesTool;
use App\Ai\Tools\FindInvoicesTool;
use App\Ai\Tools\InkyTool;
use App\Ai\Tools\MonthlyTrendTool;
use App\Ai\Tools\OutstandingAgingTool;
use App\Ai\Tools\PaymentsReceivedTool;
use App\Ai\Tools\TaxSummaryTool;
use App\Ai\Tools\TopItemsTool;
use App\Enums\EmailTemplateType;
use App\Enums\InvoiceStatus;
use App\Models\Customer;
use App\Models\EmailDelivery;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\DashboardFigures;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Ai\Tools\Request;

/*
 * Each tool is run the way the agent runs it: given the lookup's arguments it
 * returns text for the model, with aliases and no names, and leaves a figure
 * with the real names for the person.
 *
 * "Today" is Friday 4 December 2026. A dirham invoice carries an exchange rate
 * of 22.5 to the rupee, so converted amounts are plain sums.
 */

beforeEach(function () {
    $this->travelTo('2026-12-04 10:00:00');

    $this->organization = createOrganizationWithLocation(['currency' => 'INR']);
    $this->actingAs($this->organization->owner);

    $this->northwind = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $this->organization);
    $this->lakeside = createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $this->organization);
});

/**
 * Run a tool and return what the model got and what the person got.
 *
 * @param  class-string<InkyTool>  $tool
 * @param  array<string, mixed>  $arguments
 * @param  list<Customer>  $known  customers already named in the conversation, in alias order
 * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: Masker}
 */
function runInkyTool(string $tool, array $arguments = [], array $known = []): array
{
    $organization = test()->organization;
    $masker = new Masker($organization, new AliasBook);

    foreach ($known as $customer) {
        $masker->aliasFor($customer);
    }

    $run = new InkyRun($organization, $organization->owner, $masker, new FigureCollector, Carbon::now());
    $result = json_decode((string) (new $tool($run))->handle(new Request($arguments)), true);

    return [$result, $run->figures->drain(), $masker];
}

function inkyInvoice(array $attributes, Customer $customer, ?string $number = null): Invoice
{
    return createInvoiceWithItems(array_merge([
        'status' => InvoiceStatus::SENT,
        'currency' => 'INR',
        'issued_at' => '2026-12-01',
        'due_at' => '2027-01-05',
        'subtotal' => 10000,
        'tax' => 0,
        'total' => 10000,
        ...($number ? ['invoice_number' => $number] : []),
    ], $attributes), null, test()->organization, $customer);
}

describe('business_snapshot', function () {
    it('quotes the same figures as the dashboard', function () {
        inkyInvoice(['total' => 50000], $this->northwind);
        inkyInvoice(['total' => 30000, 'due_at' => '2026-11-20', 'issued_at' => '2026-11-05'], $this->lakeside);
        $paid = inkyInvoice(['total' => 20000, 'status' => InvoiceStatus::PAID, 'amount_paid' => 20000], $this->northwind);
        Payment::create(['invoice_id' => $paid->id, 'amount' => 20000, 'tds_amount' => 0, 'currency' => 'INR', 'payment_date' => '2026-12-02', 'payment_method' => 'bank_transfer']);

        [$result, $figures] = runInkyTool(BusinessSnapshotTool::class, ['period' => 'this_month']);

        $figuresService = app(DashboardFigures::class);
        $stats = $figuresService->stats($figuresService->range('this_month'), $this->organization);

        expect($result['invoiced']['minor'])->toBe($stats['total_revenue'])->toBe(70000)
            ->and($result['collected']['minor'])->toBe($stats['total_collected'])->toBe(20000)
            ->and($result['owed_now']['minor'])->toBe($stats['total_outstanding'])->toBe(80000)
            ->and($result['overdue_now']['minor'])->toBe($stats['overdue_amount'])->toBe(30000)
            ->and($result['overdue_now']['invoice_count'])->toBe(1)
            ->and($result['invoiced']['display'])->toBe('₹700.00')
            ->and($figures)->toHaveCount(1)
            ->and($figures[0]['kind'])->toBe('stat')
            ->and($figures[0]['stats'])->toHaveCount(4);
    });

    it('falls back to this month for a period it does not know', function () {
        [$result] = runInkyTool(BusinessSnapshotTool::class, ['period' => 'next_decade']);

        expect($result['period'])->toBe('This month');
    });
});

describe('monthly_trend', function () {
    it('matches the dashboard trend month for month, for any number of months', function () {
        inkyInvoice(['total' => 40000, 'issued_at' => '2026-10-10'], $this->northwind);
        inkyInvoice(['total' => 25000, 'issued_at' => '2026-12-02'], $this->lakeside);

        [$result, $figures] = runInkyTool(MonthlyTrendTool::class, ['months' => 4]);

        $expected = app(DashboardFigures::class)->monthlyTrend($this->organization, 4);

        expect($result['months'])->toHaveCount(4)
            ->and(array_column(array_column($result['months'], 'invoiced'), 'minor'))->toBe(array_column($expected, 'invoiced'))
            ->and($figures[0]['kind'])->toBe('bars')
            ->and($figures[0]['points'])->toHaveCount(4)
            ->and($figures[0]['series'])->toHaveCount(2);
    });

    it('keeps the number of months within 2 to 12', function () {
        expect(runInkyTool(MonthlyTrendTool::class, ['months' => 99])[0]['months'])->toHaveCount(12)
            ->and(runInkyTool(MonthlyTrendTool::class, ['months' => 0])[0]['months'])->toHaveCount(2);
    });
});

describe('outstanding_aging', function () {
    it('buckets what is owed by how late it is, one figure per currency', function () {
        inkyInvoice(['total' => 10000, 'due_at' => '2026-12-20'], $this->northwind);
        inkyInvoice(['total' => 20000, 'due_at' => '2026-11-24'], $this->northwind); // 10 days late
        inkyInvoice(['total' => 40000, 'due_at' => '2026-09-01'], $this->lakeside); // 94 days late
        inkyInvoice(['total' => 90000, 'currency' => 'AED', 'exchange_rate' => 22.5, 'due_at' => '2026-12-01'], $this->lakeside);
        inkyInvoice(['total' => 99900, 'status' => InvoiceStatus::PAID, 'amount_paid' => 99900, 'due_at' => '2026-01-01'], $this->lakeside);

        [$result, $figures] = runInkyTool(OutstandingAgingTool::class);

        $inr = collect($result['by_currency'])->firstWhere('currency', 'INR');
        $buckets = collect($inr['buckets'])->pluck('minor', 'label');

        expect($result['open_invoices'])->toBe(4)
            ->and($inr['total_owed']['minor'])->toBe(70000)
            ->and($buckets['Not yet due'])->toBe(10000)
            ->and($buckets['1-30 days overdue'])->toBe(20000)
            ->and($buckets['Over 90 days overdue'])->toBe(40000)
            ->and(collect($result['by_currency'])->pluck('currency')->sort()->values()->all())->toBe(['AED', 'INR'])
            ->and($figures)->toHaveCount(2);
    });

    it('narrows to one customer, by alias, and names them in the figure only', function () {
        inkyInvoice(['total' => 10000, 'due_at' => '2026-11-24'], $this->northwind);
        inkyInvoice(['total' => 70000, 'due_at' => '2026-11-24'], $this->lakeside);

        [$result, $figures] = runInkyTool(OutstandingAgingTool::class, ['customer' => 'Customer 2'], [$this->northwind, $this->lakeside]);

        expect($result['by_currency'][0]['total_owed']['minor'])->toBe(70000)
            ->and(json_encode($result))->not->toContain('Lakeside')
            ->and($figures[0]['title'])->toContain('Lakeside Clinic');
    });

    it('refuses a customer the conversation has not met', function () {
        [$result, $figures] = runInkyTool(OutstandingAgingTool::class, ['customer' => 'Customer 4'], [$this->northwind]);

        expect($result)->toHaveKey('error')
            ->and($figures)->toBe([]);
    });

    it('is empty for an organization nobody owes', function () {
        [$result, $figures] = runInkyTool(OutstandingAgingTool::class);

        expect($result['open_invoices'])->toBe(0)
            ->and($result['by_currency'])->toBe([])
            ->and($figures)->toBe([]);
    });
});

describe('emailed invoices', function () {
    beforeEach(function () {
        $this->sent = inkyInvoice([], $this->northwind, 'INV-26001');
        $this->thanked = inkyInvoice([], $this->northwind, 'INV-26002');
        $this->failed = inkyInvoice([], $this->lakeside, 'INV-26003');

        $delivery = fn ($invoice) => ['organization_id' => $invoice->organization_id, 'invoice_id' => $invoice->id];
        EmailDelivery::factory()->sent()->create([...$delivery($this->sent), 'template_type' => null, 'sent_at' => '2026-12-02 09:00:00']);
        EmailDelivery::factory()->sent()->create([...$delivery($this->thanked), 'template_type' => EmailTemplateType::InvoiceThankYou]);
        EmailDelivery::factory()->failed()->create([...$delivery($this->failed), 'template_type' => EmailTemplateType::InvoiceInitial]);
    });

    it('says when an invoice was emailed, and does not count a thank-you or a failure', function () {
        [$result, $figures] = runInkyTool(FindInvoicesTool::class, ['state' => 'open']);
        $rows = collect($result['invoices'])->keyBy('number');

        expect($rows['INV-26001'])->toMatchArray(['first_emailed' => '2026-12-02', 'last_emailed' => '2026-12-02', 'reminders_sent' => 0])
            ->and($rows['INV-26002']['last_emailed'])->toBeNull()
            ->and($rows['INV-26003'])->toMatchArray(['last_emailed' => null, 'last_email_failed' => true])
            ->and(array_column($figures[0]['columns'], 'key'))->toContain('emailed');
    });

    it('lists those never emailed, or those that were', function () {
        $numbers = fn (string $emailed) => array_column(runInkyTool(FindInvoicesTool::class, ['emailed' => $emailed])[0]['invoices'], 'number');

        expect($numbers('no'))->toEqualCanonicalizing(['INV-26002', 'INV-26003'])
            ->and($numbers('yes'))->toBe(['INV-26001']);
    });
});

describe('tax_summary', function () {
    it('adds up tax and TDS per currency for the period, leaving out drafts', function () {
        $invoice = inkyInvoice(['subtotal' => 10000, 'tax' => 1800, 'total' => 11800, 'tds_amount' => 1000], $this->northwind);
        inkyInvoice(['status' => InvoiceStatus::DRAFT, 'tax' => 9999], $this->northwind);
        inkyInvoice(['currency' => 'AED', 'subtotal' => 5000, 'tax' => 250, 'total' => 5250], $this->lakeside);
        Payment::create(['invoice_id' => $invoice->id, 'amount' => 5000, 'tds_amount' => 700, 'currency' => 'INR', 'payment_date' => '2026-12-03', 'payment_method' => 'bank_transfer']);

        [$result, $figures] = runInkyTool(TaxSummaryTool::class);
        $byCurrency = collect($result['by_currency'])->keyBy('currency');

        expect($byCurrency['INR']['tax_charged']['minor'])->toBe(1800)
            ->and($byCurrency['INR']['taxable_value']['minor'])->toBe(10000)
            ->and($byCurrency['INR']['tds_expected_on_invoices']['minor'])->toBe(1000)
            ->and($byCurrency['INR']['tds_withheld_on_payments']['minor'])->toBe(700)
            ->and($byCurrency['AED']['tax_charged']['minor'])->toBe(250)
            ->and($figures[0]['kind'])->toBe('table');
    });

    it('adds up the GST split saved on each invoice', function () {
        inkyInvoice(['tax' => 1800, 'tax_breakdown' => ['CGST @ (9%)' => 900, 'SGST @ (9%)' => 900]], $this->northwind);
        inkyInvoice(['tax' => 1800, 'tax_breakdown' => ['CGST @ (9%)' => 900, 'SGST @ (9%)' => 900]], $this->northwind);
        inkyInvoice(['tax' => 3600, 'tax_breakdown' => ['IGST @ (18%)' => 3600]], $this->lakeside);

        [$result] = runInkyTool(TaxSummaryTool::class);

        expect(array_map(fn (array $part) => $part['minor'], $result['by_currency'][0]['gst_split']))
            ->toBe(['CGST @ (9%)' => 1800, 'IGST @ (18%)' => 3600, 'SGST @ (9%)' => 1800]);
    });

    it('knows the financial year and last quarter from the calendar year', function () {
        inkyInvoice(['tax' => 100, 'issued_at' => '2026-03-31'], $this->northwind);
        inkyInvoice(['tax' => 200, 'issued_at' => '2026-04-01'], $this->northwind);
        inkyInvoice(['tax' => 400, 'issued_at' => '2026-09-30'], $this->northwind);
        inkyInvoice(['tax' => 800, 'issued_at' => '2026-12-01'], $this->northwind);

        $tax = fn (string $period) => runInkyTool(TaxSummaryTool::class, ['period' => $period])[0]['by_currency'][0]['tax_charged']['minor'];

        expect($tax('this_financial_year'))->toBe(1400)
            ->and($tax('last_financial_year'))->toBe(100)
            ->and($tax('last_quarter'))->toBe(400)
            ->and($tax('this_year'))->toBe(1500);
    });

    it('narrows to one customer', function () {
        inkyInvoice(['tax' => 1800], $this->northwind);
        inkyInvoice(['tax' => 900], $this->lakeside);

        [$result] = runInkyTool(TaxSummaryTool::class, ['customer' => 'Customer 1'], [$this->lakeside]);

        expect($result['by_currency'][0]['tax_charged']['minor'])->toBe(900);
    });
});

describe('top_items', function () {
    beforeEach(function () {
        $this->first = inkyInvoice([], $this->northwind);
        $this->second = inkyInvoice([], $this->lakeside);
        $this->draft = inkyInvoice(['status' => InvoiceStatus::DRAFT], $this->northwind);

        foreach ([$this->first, $this->second, $this->draft] as $invoice) {
            $invoice->items()->delete();
        }

        $this->first->items()->create(['description' => 'Hosting for Northwind', 'sac_code' => '998315', 'quantity' => 1, 'unit_price' => 3000]);
        $this->first->items()->create(['description' => 'Development', 'sac_code' => '998314', 'quantity' => 2, 'unit_price' => 5000]);
        $this->second->items()->create(['description' => 'development ', 'quantity' => 1, 'unit_price' => 4000]);
        $this->draft->items()->create(['description' => 'Never billed', 'quantity' => 1, 'unit_price' => 900000]);
    });

    it('ranks lines, joining the same description, and keeps the words from the model', function () {
        [$result, $figures] = runInkyTool(TopItemsTool::class);

        expect(array_column($result['items'], 'rank'))->toBe([1, 2])
            ->and($result['items'][0])->toMatchArray(['quantity' => 3, 'invoice_count' => 2, 'sac_code' => '998314'])
            ->and($result['items'][0]['amount']['minor'])->toBe(14000)
            ->and($result['all_matching_lines']['minor'])->toBe(17000)
            ->and(json_encode($result))->not->toContain('Hosting')->not->toContain('evelopment')->not->toContain('Northwind')
            ->and($figures[0]['rows'][1]['cells']['item'])->toBe('Hosting for Northwind');
    });

    it('narrows to descriptions containing a word', function () {
        [$result] = runInkyTool(TopItemsTool::class, ['matching' => 'HOSTING']);

        expect($result['all_matching_lines']['minor'])->toBe(3000);
    });
});

describe('find_invoices reminders', function () {
    function inkyDelivery(Invoice $invoice, EmailTemplateType $type, string $at, bool $failed = false): void
    {
        $factory = EmailDelivery::factory();

        ($failed ? $factory->failed() : $factory->sent())->create([
            'organization_id' => $invoice->organization_id,
            'invoice_id' => $invoice->id,
            'template_type' => $type,
            'queued_at' => $at,
            ...($failed ? [] : ['sent_at' => $at]),
        ]);
    }

    it('says how often an invoice was reminded, when last, and whether the latest try failed', function () {
        $chased = inkyInvoice(['due_at' => '2026-11-14'], $this->northwind, 'INV-26001');
        inkyInvoice(['due_at' => '2026-11-20'], $this->lakeside, 'INV-26002');
        inkyDelivery($chased, EmailTemplateType::InvoiceInitial, '2026-11-01 09:00:00');
        inkyDelivery($chased, EmailTemplateType::InvoiceOverdue, '2026-11-18 09:00:00');
        inkyDelivery($chased, EmailTemplateType::CustomerReminder, '2026-11-25 09:00:00');
        inkyDelivery($chased, EmailTemplateType::InvoiceReminder, '2026-12-02 09:00:00', failed: true);

        [$result, $figures] = runInkyTool(FindInvoicesTool::class, ['state' => 'overdue']);

        expect($result['invoices'][0])->toMatchArray(['reminders_sent' => 2, 'last_reminder' => '2026-11-25', 'last_reminder_failed' => true])
            ->and($result['invoices'][1])->toMatchArray(['reminders_sent' => 0, 'last_reminder' => null, 'last_reminder_failed' => false])
            ->and($figures[0]['rows'][0]['cells']['reminded'])->toBe('2026-11-25')
            ->and(json_encode($result))->not->toContain('@example.test');
    });

    it('counts a reminder sent from the invoice itself', function () {
        Mail::fake();
        $invoice = inkyInvoice(['due_at' => '2026-11-14'], $this->northwind, 'INV-26001');

        $this->post(route('invoices.send-email', $invoice), [
            'recipients' => ['billing@northwind.test'],
            'subject' => 'Payment overdue',
            'body' => 'Please pay.',
            'template_type' => EmailTemplateType::InvoiceOverdue->value,
        ])->assertSessionHasNoErrors();

        [$result] = runInkyTool(FindInvoicesTool::class, ['state' => 'overdue']);

        expect($result['invoices'][0])->toMatchArray(['reminders_sent' => 1, 'last_reminder' => '2026-12-04']);
    });

    it('leaves the reminded column out when nothing was reminded', function () {
        inkyInvoice([], $this->northwind, 'INV-26001');

        [, $figures] = runInkyTool(FindInvoicesTool::class, ['state' => 'open']);

        expect(array_column($figures[0]['columns'], 'key'))->not->toContain('reminded');
    });
});

describe('find_invoices', function () {
    beforeEach(function () {
        $this->late = inkyInvoice(['total' => 30000, 'due_at' => '2026-11-14'], $this->northwind, 'INV-26001');
        $this->soon = inkyInvoice(['total' => 20000, 'due_at' => '2026-12-08'], $this->lakeside, 'INV-26002');
        $this->far = inkyInvoice(['total' => 10000, 'due_at' => '2027-02-01'], $this->northwind, 'INV-26003');
        $this->paid = inkyInvoice(['total' => 50000, 'status' => InvoiceStatus::PAID, 'amount_paid' => 50000], $this->lakeside, 'INV-26004');
        $this->draft = inkyInvoice(['total' => 60000, 'status' => InvoiceStatus::DRAFT, 'due_at' => '2026-11-01'], $this->northwind, 'INV-26005');
        $this->void = inkyInvoice(['total' => 70000, 'status' => InvoiceStatus::VOID], $this->northwind, 'INV-26006');
        $this->estimate = inkyInvoice(['type' => 'estimate', 'status' => InvoiceStatus::SENT, 'total' => 80000], $this->northwind, 'EST-26001');
    });

    it('lists what is open, soonest due first, with what is owed in all', function () {
        [$result] = runInkyTool(FindInvoicesTool::class, ['state' => 'open']);

        expect(array_column($result['invoices'], 'number'))->toBe(['INV-26005', 'INV-26001', 'INV-26002', 'INV-26003'])
            ->and($result['matching'])->toBe(4)
            ->and($result['owed_on_matching'][0]['minor'])->toBe(120000);
    });

    it('finds the overdue, the soon due, the paid, drafts and voids on their own', function () {
        expect(array_column(runInkyTool(FindInvoicesTool::class, ['state' => 'overdue'])[0]['invoices'], 'number'))->toBe(['INV-26005', 'INV-26001'])
            ->and(array_column(runInkyTool(FindInvoicesTool::class, ['state' => 'due_soon', 'due_within_days' => 7])[0]['invoices'], 'number'))->toBe(['INV-26002'])
            ->and(array_column(runInkyTool(FindInvoicesTool::class, ['state' => 'paid'])[0]['invoices'], 'number'))->toBe(['INV-26004'])
            ->and(array_column(runInkyTool(FindInvoicesTool::class, ['state' => 'draft'])[0]['invoices'], 'number'))->toBe(['INV-26005'])
            ->and(array_column(runInkyTool(FindInvoicesTool::class, ['state' => 'void'])[0]['invoices'], 'number'))->toBe(['INV-26006']);
    });

    it('leaves out drafts, voids and estimates when asked for anything issued', function () {
        $numbers = array_column(runInkyTool(FindInvoicesTool::class, ['sort' => 'newest'])[0]['invoices'], 'number');

        expect($numbers)->not->toContain('INV-26005', 'INV-26006', 'EST-26001')
            ->and($numbers)->toHaveCount(4);
    });

    it('narrows by customer alias, by number and by issue date, and caps the list', function () {
        [$byCustomer] = runInkyTool(FindInvoicesTool::class, ['state' => 'open', 'customer' => 'Customer 2'], [$this->northwind, $this->lakeside]);
        [$byNumber] = runInkyTool(FindInvoicesTool::class, ['number' => '26003']);
        [$byDate] = runInkyTool(FindInvoicesTool::class, ['issued_from' => '2026-12-02']);
        [$capped] = runInkyTool(FindInvoicesTool::class, ['state' => 'open', 'limit' => 2]);

        expect(array_column($byCustomer['invoices'], 'number'))->toBe(['INV-26002'])
            ->and(array_column($byNumber['invoices'], 'number'))->toBe(['INV-26003'])
            ->and($byDate['matching'])->toBe(0)
            ->and($capped['showing'])->toBe(2)
            ->and($capped['matching'])->toBe(4);
    });

    it('gives the model aliases and the person names, links and real amounts', function () {
        [$result, $figures] = runInkyTool(FindInvoicesTool::class, ['state' => 'overdue']);

        expect(json_encode($result))->not->toContain('Northwind')->toContain('Customer 1')
            ->and($figures)->toHaveCount(1)
            ->and($figures[0]['kind'])->toBe('table')
            ->and($figures[0]['rows'][1]['cells']['customer'])->toBe('Northwind Traders')
            ->and($figures[0]['rows'][1]['href'])->toBe('/invoices/'.$this->late->id)
            ->and($figures[0]['rows'][1]['cells']['balance'])->toBe(['amount' => 30000, 'currency' => 'INR'])
            ->and($result['invoices'][1]['days_overdue'])->toBe(20);
    });

    it('never reaches another organization\'s invoices', function () {
        $other = createOrganizationWithLocation(['currency' => 'INR'], [], createUserWithTeam());
        $stranger = createCustomerWithLocation(['name' => 'Stranger Ltd'], [], $other);
        createInvoiceWithItems(['status' => InvoiceStatus::SENT, 'invoice_number' => 'INV-99999', 'currency' => 'INR', 'due_at' => '2026-01-01'], null, $other, $stranger);

        $numbers = array_column(runInkyTool(FindInvoicesTool::class, ['state' => 'open'])[0]['invoices'], 'number');

        expect($numbers)->not->toContain('INV-99999');
    });
});

describe('customers_owing', function () {
    it('ranks customers by what they owe in the home currency, converting at each invoice\'s own rate', function () {
        inkyInvoice(['total' => 50000], $this->northwind);
        inkyInvoice(['total' => 4000, 'currency' => 'AED', 'exchange_rate' => 22.5], $this->lakeside); // 90,000 paise-equivalent
        inkyInvoice(['total' => 1000, 'due_at' => '2026-11-01'], $this->lakeside);

        [$result, $figures] = runInkyTool(CustomersOwingTool::class);

        expect(array_column($result['customers'], 'customer'))->toBe(['Customer 1', 'Customer 2'])
            ->and($result['customers'][0]['owed']['minor'])->toBe(91000)
            ->and($result['customers'][0]['open_invoices'])->toBe(2)
            ->and($result['customers'][0]['overdue_invoices'])->toBe(1)
            ->and($result['customers'][1]['owed']['minor'])->toBe(50000)
            ->and($figures[0]['rows'][0]['cells']['customer'])->toBe('Lakeside Clinic')
            ->and($figures[0]['rows'][0]['href'])->toBe('/customers/'.$this->lakeside->id)
            ->and(json_encode($result))->not->toContain('Lakeside');
    });

    it('can count only what is already late', function () {
        inkyInvoice(['total' => 50000], $this->northwind);
        inkyInvoice(['total' => 1000, 'due_at' => '2026-11-01'], $this->lakeside);

        [$result] = runInkyTool(CustomersOwingTool::class, ['overdue_only' => true]);

        expect($result['customers'])->toHaveCount(1)
            ->and($result['customers'][0]['owed']['minor'])->toBe(1000);
    });
});

describe('customer_payment_habits', function () {
    function paidInvoice(Customer $customer, string $number, string $issued, string $due, string $paidOn): void
    {
        $invoice = inkyInvoice(['status' => InvoiceStatus::PAID, 'amount_paid' => 10000, 'issued_at' => $issued, 'due_at' => $due], $customer, $number);
        Payment::create(['invoice_id' => $invoice->id, 'amount' => 10000, 'tds_amount' => 0, 'currency' => 'INR', 'payment_date' => $paidOn, 'payment_method' => 'bank_transfer']);
    }

    it('reads how late a customer usually pays from what they have settled', function () {
        paidInvoice($this->northwind, 'INV-1', '2026-08-01', '2026-08-15', '2026-08-25'); // 10 late, 24 to pay
        paidInvoice($this->northwind, 'INV-2', '2026-09-01', '2026-09-15', '2026-09-27'); // 12 late, 26 to pay
        paidInvoice($this->northwind, 'INV-3', '2026-10-01', '2026-10-15', '2026-10-14'); // 1 early, 13 to pay
        inkyInvoice(['total' => 25000, 'due_at' => '2026-11-20'], $this->northwind);

        [$result, $figures] = runInkyTool(CustomerPaymentHabitsTool::class, ['customer' => 'Customer 1'], [$this->northwind]);

        expect($result['settled_invoices'])->toBe(3)
            ->and($result['average_days_to_pay_after_issue'])->toBe(21)
            ->and($result['average_days_after_due_date'])->toBe(7)
            ->and($result['paid_on_or_before_due_date'])->toBe(1)
            ->and($result['paid_after_due_date'])->toBe(2)
            ->and($result['longest_delay_days'])->toBe(12)
            ->and($result['pattern'])->toBe('pays_late')
            ->and($result['owes_now'][0]['owed']['minor'])->toBe(25000)
            ->and($result['owes_now'][0]['overdue_invoices'])->toBe(1)
            ->and($result['last_payment'])->toBe('2026-10-14')
            ->and(json_encode($result))->not->toContain('Northwind')
            ->and($figures)->toHaveCount(2)
            ->and($figures[0]['title'])->toBe('How Northwind Traders pays')
            ->and($figures[1]['rows'])->toHaveCount(3);
    });

    it('calls a customer who pays by the due date on time', function () {
        foreach (range(1, 4) as $n) {
            paidInvoice($this->lakeside, "INV-{$n}", '2026-0'.($n + 4).'-01', '2026-0'.($n + 4).'-15', '2026-0'.($n + 4).'-12');
        }

        expect(runInkyTool(CustomerPaymentHabitsTool::class, ['customer' => 'Customer 1'], [$this->lakeside])[0]['pattern'])->toBe('on_time');
    });

    it('words the note in the singular for a customer with one settled invoice', function () {
        paidInvoice($this->northwind, 'INV-1', '2026-08-01', '2026-08-15', '2026-08-25');

        [, $figures] = runInkyTool(CustomerPaymentHabitsTool::class, ['customer' => 'Customer 1'], [$this->northwind]);

        expect($figures[0]['note'])->toBe('From their one invoice paid in full.')
            ->and($figures[0]['note'])->not->toContain('1 invoices');
    });

    it('says plainly when there is nothing to go on', function () {
        inkyInvoice(['total' => 25000], $this->northwind);

        [$result, $figures] = runInkyTool(CustomerPaymentHabitsTool::class, ['customer' => 'Customer 1'], [$this->northwind]);

        expect($result['settled_invoices'])->toBe(0)
            ->and($result['note'])->toContain('no payment history')
            ->and($figures)->toBe([]);
    });

    it('needs a customer', function () {
        expect(runInkyTool(CustomerPaymentHabitsTool::class)[0])->toHaveKey('error');
    });
});

it('gives every tool its own name and a label to show while it runs', function () {
    $run = new InkyRun($this->organization, $this->organization->owner, new Masker($this->organization, new AliasBook), new FigureCollector, Carbon::now());

    $tools = collect([BusinessSnapshotTool::class, CustomersOwingTool::class, FindInvoicesTool::class, OutstandingAgingTool::class, CustomerPaymentHabitsTool::class, MonthlyTrendTool::class])
        ->map(fn (string $class) => new $class($run));

    expect($tools->map->name()->unique())->toHaveCount(6)
        ->and($tools->map->label()->filter()->unique())->toHaveCount(6)
        ->and($tools->every(fn (InkyTool $tool) => $tool->description() !== ''))->toBeTrue();
});

describe('payments_received', function () {
    function inkyPayment(Invoice $invoice, int $amount, string $date, array $attributes = []): Payment
    {
        return Payment::create(array_merge([
            'invoice_id' => $invoice->id,
            'amount' => $amount,
            'currency' => $invoice->currency,
            'payment_date' => $date,
            'payment_method' => 'bank_transfer',
        ], $attributes));
    }

    it('lists what came in this month, newest first, with totals per currency', function () {
        $invoice = inkyInvoice([], $this->northwind, 'INV-1');
        $dirhams = inkyInvoice(['currency' => 'AED'], $this->lakeside, 'INV-2');
        inkyPayment($invoice, 3000, '2026-12-01', ['tds_amount' => 500, 'payment_method' => 'upi']);
        inkyPayment($dirhams, 4000, '2026-12-03', ['payment_method' => null]);
        inkyPayment($invoice, 9999, '2026-11-30');
        $void = inkyInvoice(['status' => InvoiceStatus::VOID], $this->northwind, 'INV-3');
        inkyPayment($void, 8888, '2026-12-02');

        [$result, $figures] = runInkyTool(PaymentsReceivedTool::class);

        expect($result['matching'])->toBe(2)
            ->and(array_column($result['payments'], 'invoice'))->toBe(['INV-2', 'INV-1'])
            ->and(array_column($result['payments'], 'method'))->toBe([null, 'UPI'])
            ->and(array_map(fn (array $total) => [$total['currency'], $total['received']['minor'], $total['tds_withheld']['minor']], $result['total_by_currency']))
            ->toBe([['AED', 4000, 0], ['INR', 3000, 500]])
            ->and($figures[0]['rows'][0]['cells']['customer'])->toBe('Lakeside Clinic')
            ->and(array_column($figures[0]['columns'], 'key'))->toContain('tds');
    });

    it('looks at all time for one invoice number', function () {
        inkyPayment(inkyInvoice([], $this->northwind, 'INV-25009'), 3000, '2025-06-10');
        inkyPayment(inkyInvoice([], $this->northwind, 'INV-26001'), 4000, '2026-12-02');

        [$result] = runInkyTool(PaymentsReceivedTool::class, ['number' => '25009']);

        expect($result['period'])->toBe('All time')
            ->and(array_column($result['payments'], 'date'))->toBe(['2025-06-10']);
    });

    it('narrows to one customer and totals more than it lists', function () {
        $invoice = inkyInvoice(['total' => 90000], $this->northwind, 'INV-1');
        foreach ([1, 2, 3] as $day) {
            inkyPayment($invoice, 1000, "2026-12-0{$day}");
        }
        inkyPayment(inkyInvoice([], $this->lakeside, 'INV-2'), 7000, '2026-12-02');

        [$result, $figures] = runInkyTool(PaymentsReceivedTool::class, ['customer' => 'Customer 1', 'limit' => 2], [$this->northwind]);

        expect($result['matching'])->toBe(3)
            ->and($result['showing'])->toBe(2)
            ->and($result['total_by_currency'][0]['received']['minor'])->toBe(3000)
            ->and($figures[0]['note'])->toBe('Showing 2 of 3');
    });

    it('calls a method the app does not offer "Other"', function () {
        inkyPayment(inkyInvoice([], $this->northwind), 100, '2026-12-02', ['payment_method' => 'Cheque from Ramesh']);

        [$result] = runInkyTool(PaymentsReceivedTool::class);

        expect($result['payments'][0]['method'])->toBe('Other');
    });

    it('shows no figure when nothing came in', function () {
        [$result, $figures] = runInkyTool(PaymentsReceivedTool::class);

        expect($result['matching'])->toBe(0)->and($result['total_by_currency'])->toBe([])->and($figures)->toBe([]);
    });
});

describe('find_estimates', function () {
    beforeEach(function () {
        $estimate = fn (string $number, InvoiceStatus $status, string $due, int $total, Customer $customer) => inkyInvoice(
            ['type' => 'estimate', 'status' => $status, 'due_at' => $due, 'total' => $total, 'subtotal' => $total], $customer, $number,
        );

        $estimate('EST-1', InvoiceStatus::SENT, '2026-12-20', 1000, $this->northwind);
        $estimate('EST-2', InvoiceStatus::SENT, '2026-12-04', 2000, $this->lakeside);
        $estimate('EST-3', InvoiceStatus::SENT, '2026-12-03', 4000, $this->northwind);
        $estimate('EST-4', InvoiceStatus::ACCEPTED, '2026-11-01', 8000, $this->northwind);
        $estimate('EST-5', InvoiceStatus::DRAFT, '2026-12-30', 16000, $this->northwind);
        $estimate('EST-6', InvoiceStatus::VOID, '2026-12-30', 32000, $this->northwind);
        inkyInvoice([], $this->northwind, 'INV-1');
    });

    it('tells those awaiting an answer from those past their date', function () {
        $numbers = fn (string $state) => array_column(runInkyTool(FindEstimatesTool::class, ['state' => $state])[0]['estimates'], 'number');

        // Due today is still awaiting; soonest first.
        expect($numbers('awaiting'))->toBe(['EST-2', 'EST-1'])
            ->and($numbers('expired'))->toBe(['EST-3'])
            ->and($numbers('accepted'))->toBe(['EST-4'])
            ->and($numbers('draft'))->toBe(['EST-5'])
            ->and($numbers('void'))->toBe(['EST-6']);
    });

    it('values what matches, leaving out void ones and invoices', function () {
        [$result, $figures] = runInkyTool(FindEstimatesTool::class);

        expect($result['matching'])->toBe(5)
            ->and($result['value_of_matching'][0]['minor'])->toBe(31000)
            ->and($figures[0]['title'])->toBe('Estimates')
            ->and($figures[0]['rows'])->toHaveCount(5);
    });

    it('narrows to a customer and says when one was emailed', function () {
        $sent = Invoice::where('invoice_number', 'EST-2')->sole();
        EmailDelivery::factory()->sent()->create([
            'organization_id' => $this->organization->id,
            'invoice_id' => $sent->id,
            'template_type' => EmailTemplateType::EstimateInitial,
            'sent_at' => '2026-12-02 09:00:00',
        ]);

        [$result, $figures] = runInkyTool(FindEstimatesTool::class, ['customer' => 'Customer 1'], [$this->lakeside]);

        expect(array_column($result['estimates'], 'last_emailed'))->toBe(['2026-12-02'])
            ->and($result['estimates'][0]['customer'])->toBe('Customer 1')
            ->and($figures[0]['rows'][0]['cells']['emailed'])->toBe('2026-12-02');
    });
});
