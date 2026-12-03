<?php

use App\Contracts\Services\PdfServiceInterface;
use App\Currency;
use App\Enums\InvoiceStatus;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use App\Services\CustomerStatements;
use App\ValueObjects\CustomerStatement;
use App\ValueObjects\StatementLine;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A statement of account: the opening balance at the start of a period, every
 * invoice (debit) and payment (credit) in it with a running balance, and the
 * closing balance.
 */

function statementOrganization(array $attributes = []): Organization
{
    return createOrganizationWithLocation(array_merge([
        'company_name' => 'Brightline Studio Pvt Ltd',
    ], $attributes), [], createUserWithTeam());
}

function statementCustomer(Organization $organization, string $name = 'Northwind Traders'): Customer
{
    return createCustomerWithLocation(['name' => $name, 'currency' => 'INR'], [], $organization);
}

/**
 * @param  array<string, mixed>  $attributes
 * @param  list<array<string, mixed>>  $payments
 */
function statementInvoice(Customer $customer, int $total, array $attributes = [], array $payments = []): Invoice
{
    $invoice = createInvoiceWithItems(array_merge([
        'status' => InvoiceStatus::SENT,
        'currency' => 'INR',
        'issued_at' => '2026-05-01',
        'due_at' => '2026-05-31',
        'subtotal' => $total,
        'tax' => 0,
        'total' => $total,
    ], $attributes), [], $customer->organization, $customer);

    foreach ($payments as $payment) {
        $invoice->payments()->create(array_merge(['currency' => $invoice->currency, 'tds_amount' => 0], $payment));
    }

    if ($payments !== []) {
        $invoice->recalculatePaymentStatus();
    }

    return $invoice;
}

/** @return list<array{string, string, string, int, int, int}> */
function statementRows(CustomerStatement $statement): array
{
    return array_map(fn (StatementLine $line): array => [
        $line->date->toDateString(),
        $line->type->value,
        $line->invoiceNumber,
        $line->debit,
        $line->credit,
        $line->balance,
    ], $statement->lines);
}

beforeEach(function () {
    $this->travelTo('2026-12-04 10:00:00');
});

describe('the statement', function () {
    it('runs from the opening balance through each invoice and payment to the closing balance', function () {
        $organization = statementOrganization();
        $customer = statementCustomer($organization);

        // Before the period: billed 50,000 + 10,000, paid 20,000.
        statementInvoice($customer, 50000, ['invoice_number' => 'INV-26001', 'issued_at' => '2026-02-10'], [
            ['amount' => 20000, 'payment_date' => '2026-03-05'],
            ['amount' => 15000, 'payment_date' => '2026-04-01'],
        ]);
        statementInvoice($customer, 10000, ['invoice_number' => 'INV-26002', 'issued_at' => '2026-03-31'], [
            ['amount' => 5000, 'payment_date' => '2026-09-30'],
        ]);
        // In the period, settled the same day with TDS withheld.
        statementInvoice($customer, 25000, ['invoice_number' => 'INV-26003', 'issued_at' => '2026-05-01'], [
            ['amount' => 9000, 'tds_amount' => 1000, 'payment_date' => '2026-05-01', 'tds_section' => '194J'],
        ]);
        // After the period: no part of this statement.
        statementInvoice($customer, 7000, ['invoice_number' => 'INV-26009', 'issued_at' => '2026-10-01']);

        $statement = app(CustomerStatements::class)->build($customer, Currency::INR, Carbon::parse('2026-04-01'), Carbon::parse('2026-09-30'));

        expect($statement->openingBalance)->toBe(50000 + 10000 - 20000)
            ->and(statementRows($statement))->toBe([
                ['2026-04-01', 'payment', 'INV-26001', 0, 15000, 25000],
                ['2026-05-01', 'invoice', 'INV-26003', 25000, 0, 50000],
                ['2026-05-01', 'payment', 'INV-26003', 0, 9000, 41000],
                ['2026-05-01', 'tds', 'INV-26003', 0, 1000, 40000],
                ['2026-09-30', 'payment', 'INV-26002', 0, 5000, 35000],
            ])
            ->and($statement->invoiced())->toBe(25000)
            ->and($statement->received())->toBe(30000)
            ->and($statement->closingBalance())->toBe($statement->openingBalance + 25000 - 30000)
            ->and($statement->closingBalance())->toBe($statement->lines[array_key_last($statement->lines)]->balance)
            ->and($statement->lines[3]->details)->toBe('Section 194J');
    });

    it('leaves out void and draft invoices, estimates, other currencies and other customers, with their payments', function () {
        $organization = statementOrganization();
        $customer = statementCustomer($organization);

        statementInvoice($customer, 10000, ['invoice_number' => 'INV-26010', 'issued_at' => '2026-03-01']);
        statementInvoice($customer, 4000, ['invoice_number' => 'INV-26011', 'issued_at' => '2026-06-01']);

        // Paid, then voided: neither the bill nor the payment shows.
        statementInvoice($customer, 30000, ['issued_at' => '2026-02-01'], [
            ['amount' => 30000, 'payment_date' => '2026-06-02'],
        ])->update(['status' => InvoiceStatus::VOID]);
        statementInvoice($customer, 8000, ['status' => InvoiceStatus::DRAFT, 'issued_at' => '2026-06-03']);
        statementInvoice($customer, 9000, ['type' => 'estimate', 'status' => InvoiceStatus::ACCEPTED, 'issued_at' => '2026-06-04']);
        statementInvoice($customer, 6000, ['currency' => 'USD', 'issued_at' => '2026-06-05'], [
            ['amount' => 6000, 'payment_date' => '2026-06-06'],
        ]);
        statementInvoice(statementCustomer($organization, 'Globex Corporation'), 5000, ['issued_at' => '2026-06-07']);
        // In the trash.
        statementInvoice($customer, 3000, ['issued_at' => '2026-06-08'])->delete();

        $statement = app(CustomerStatements::class)->build($customer, Currency::INR, Carbon::parse('2026-04-01'), Carbon::parse('2026-09-30'));

        expect($statement->openingBalance)->toBe(10000)
            ->and(statementRows($statement))->toBe([
                ['2026-06-01', 'invoice', 'INV-26011', 4000, 0, 14000],
            ])
            ->and($statement->closingBalance())->toBe(14000);
    });

    it('bills an invoice that deducts TDS itself at its net total', function () {
        $organization = statementOrganization();
        $customer = statementCustomer($organization);

        // 10,000 + 18% GST, less 10% TDS on 10,000.
        statementInvoice($customer, 10800, [
            'invoice_number' => 'INV-26020',
            'subtotal' => 10000,
            'tax' => 1800,
            'tds_rate' => 1000,
            'tds_amount' => 1000,
        ], [
            ['amount' => 10800, 'payment_date' => '2026-05-20'],
        ]);

        $statement = app(CustomerStatements::class)->build($customer, Currency::INR, Carbon::parse('2026-04-01'), Carbon::parse('2026-09-30'));

        expect(statementRows($statement))->toBe([
            ['2026-05-01', 'invoice', 'INV-26020', 10800, 0, 10800],
            ['2026-05-20', 'payment', 'INV-26020', 0, 10800, 0],
        ])
            ->and($statement->lines[0]->details)->toContain('Net of TDS ₹10.00')
            ->and($statement->closingBalance())->toBe(0);
    });
});

describe('the statement options on the customer page', function () {
    it('default to the financial year to date, and offer the year before', function (string $today, string $type, array $thisYear, array $lastYear) {
        $this->travelTo($today);
        $organization = statementOrganization(['financial_year_type' => $type]);
        $customer = statementCustomer($organization);

        $this->actingAs($organization->owner)
            ->get(route('customers.show', $customer))
            ->assertInertia(fn (Assert $page) => $page
                ->where('statement.periods.this_year', $thisYear)
                ->where('statement.periods.last_year', $lastYear));
    })->with([
        'April to March, in December' => ['2026-12-04 10:00', 'april_march', ['from' => '2026-04-01', 'to' => '2026-12-04'], ['from' => '2025-04-01', 'to' => '2026-03-31']],
        'April to March, in February' => ['2027-02-10 10:00', 'april_march', ['from' => '2026-04-01', 'to' => '2027-02-10'], ['from' => '2025-04-01', 'to' => '2026-03-31']],
        'April to March, on its first day' => ['2027-04-01 10:00', 'april_march', ['from' => '2027-04-01', 'to' => '2027-04-01'], ['from' => '2026-04-01', 'to' => '2027-03-31']],
        'January to December' => ['2026-12-04 10:00', 'january_december', ['from' => '2026-01-01', 'to' => '2026-12-04'], ['from' => '2025-01-01', 'to' => '2025-12-31']],
    ]);

    it('offer the currencies the customer was billed in, their own first', function () {
        $organization = statementOrganization();
        $customer = statementCustomer($organization);
        statementInvoice($customer, 1000, ['currency' => 'USD']);
        statementInvoice($customer, 1000, ['currency' => 'AED']);
        statementInvoice($customer, 1000, ['currency' => 'EUR', 'status' => InvoiceStatus::VOID]);

        $this->actingAs($organization->owner)
            ->get(route('customers.show', $customer))
            ->assertInertia(fn (Assert $page) => $page->where('statement.currencies', ['INR', 'AED', 'USD']));
    });
});

describe('downloading a statement', function () {
    it('renders it through Gotenberg and sends it as a PDF', function () {
        config(['services.gotenberg.enabled' => true, 'services.gotenberg.url' => 'http://gotenberg:3000']);
        Http::preventStrayRequests();
        Http::fake(['gotenberg:3000/forms/chromium/convert/html' => Http::response('%PDF-1.4 /Count 1', 200)]);

        $organization = statementOrganization();
        $customer = statementCustomer($organization);
        statementInvoice($customer, 11800, ['invoice_number' => 'INV-26014', 'issued_at' => '2026-05-01']);

        $this->actingAs($organization->owner)
            ->get(route('customers.statement', ['customer' => $customer, 'from' => '2026-04-01', 'to' => '2026-12-04', 'currency' => 'INR']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('statement-northwind-traders-2026-04-01-to-2026-12-04.pdf');

        Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->body(), 'STATEMENT OF ACCOUNT')
            && str_contains($request->body(), 'INV-26014')
            && str_contains($request->body(), 'Northwind Traders'));
    });

    it('is drawn up for the period and currency asked for', function () {
        $organization = statementOrganization();
        $customer = statementCustomer($organization);
        statementInvoice($customer, 4200, ['currency' => 'USD']);

        $this->mock(PdfServiceInterface::class)
            ->shouldReceive('downloadStatementPdf')
            ->once()
            ->withArgs(fn (CustomerStatement $statement): bool => $statement->customer->is($customer)
                && $statement->currency === Currency::USD
                && $statement->from->toDateString() === '2025-04-01'
                && $statement->to->toDateString() === '2026-03-31')
            ->andReturn(response('%PDF-1.4'));

        $this->actingAs($organization->owner)
            ->get(route('customers.statement', ['customer' => $customer, 'from' => '2025-04-01', 'to' => '2026-03-31', 'currency' => 'USD']))
            ->assertOk();
    });

    it('is open to every member, viewers included', function () {
        $organization = statementOrganization();
        $customer = statementCustomer($organization);
        $viewer = User::factory()->create();
        $organization->users()->attach($viewer, ['role' => 'viewer']);
        $viewer->forceFill(['current_team_id' => $organization->id])->save();

        $this->mock(PdfServiceInterface::class)
            ->shouldReceive('downloadStatementPdf')->once()->andReturn(response('%PDF-1.4'));

        $this->actingAs($viewer)
            ->get(route('customers.statement', ['customer' => $customer, 'from' => '2026-04-01', 'to' => '2026-12-04', 'currency' => 'INR']))
            ->assertOk();
    });

    it("is not available for another organization's customer", function () {
        $organization = statementOrganization();
        $theirs = statementCustomer(statementOrganization(), 'Globex Corporation');

        $this->mock(PdfServiceInterface::class)->shouldNotReceive('downloadStatementPdf');

        $this->actingAs($organization->owner)
            ->get(route('customers.statement', ['customer' => $theirs, 'from' => '2026-04-01', 'to' => '2026-12-04', 'currency' => 'INR']))
            ->assertNotFound();
    });

    it('needs a period that ends after it starts, in a currency the customer was billed in', function () {
        $organization = statementOrganization();
        $customer = statementCustomer($organization);

        $this->mock(PdfServiceInterface::class)->shouldNotReceive('downloadStatementPdf');

        $this->actingAs($organization->owner)
            ->get(route('customers.statement', ['customer' => $customer, 'from' => '2026-12-04', 'to' => '2026-04-01', 'currency' => 'GBP']))
            ->assertSessionHasErrors(['to', 'currency']);
    });
});

describe('the statement template', function () {
    it('lays out the header, the summary and every line', function () {
        $organization = statementOrganization();
        $customer = statementCustomer($organization);
        statementInvoice($customer, 50000, ['invoice_number' => 'INV-26001', 'issued_at' => '2026-03-10']);
        statementInvoice($customer, 11800, ['invoice_number' => 'INV-26014', 'issued_at' => '2026-05-01', 'subject' => 'Website design'], [
            ['amount' => 10000, 'payment_date' => '2026-06-15', 'payment_method' => 'upi', 'reference' => 'UPI-30418877'],
        ]);

        $statement = app(CustomerStatements::class)->build($customer, Currency::INR, Carbon::parse('2026-04-01'), Carbon::parse('2026-12-04'));

        $html = view('pdf.statement', ['statement' => $statement, 'fillPages' => 1])->render();

        expect($html)
            ->toContain('STATEMENT OF ACCOUNT')
            ->toContain('01/04/2026 to 04/12/2026')
            ->toContain('Brightline Studio Pvt Ltd')
            ->toContain('Northwind Traders')
            ->toContain('Customer City')
            // Opening, invoiced, received and balance due.
            ->toContain('₹500.00')
            ->toContain('₹118.00')
            ->toContain('₹100.00')
            ->toContain('₹518.00')
            ->toContain('Website design · Due 31/05/2026')
            ->toContain('Payment received')
            ->toContain('UPI · UPI-30418877')
            ->toContain('All amounts in INR')
            ->toContain('doc-bottom-reserve');
    });

    it('stands without a customer address or anything in the period', function () {
        $organization = statementOrganization();
        $customer = Customer::factory()->create(['name' => 'Locationless Ltd', 'organization_id' => $organization->id, 'currency' => 'INR']);

        $statement = app(CustomerStatements::class)->build($customer, Currency::INR, Carbon::parse('2026-04-01'), Carbon::parse('2026-12-04'));

        $html = view('pdf.statement', ['statement' => $statement])->render();

        expect($html)
            ->toContain('Locationless Ltd')
            ->toContain('No invoices or payments in this period.')
            ->not->toContain('doc-bottom-reserve');
    });
});
