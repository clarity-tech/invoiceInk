<?php

use App\Enums\InvoiceStatus;
use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The Reports page: the tax figures of a period and the CSV files an
 * accountant works from. "Today" is 15 December 2026, so the period shown
 * unasked is November.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');

    $this->organization = createOrganizationWithLocation(['company_name' => 'Brightline Studio'], [], createUserWithTeam());
    $this->customer = createCustomerWithLocation(['name' => 'Northwind Traders'], ['tax_id' => '29ABCDE1234F1Z5'], $this->organization);
    $this->actingAs($this->organization->owner);
});

/**
 * An invoice of ₹10,000.00 plus 18% GST, split within the state.
 *
 * @param  array<string, mixed>  $attributes
 */
function taxedInvoice(Customer $customer, string $number, array $attributes = []): Invoice
{
    return createInvoiceWithItems(array_merge([
        'invoice_number' => $number,
        'status' => InvoiceStatus::SENT,
        'issued_at' => '2026-11-10',
        'due_at' => '2026-11-25',
        'place_of_supply' => '29',
        'subtotal' => 1_000_000,
        'tax' => 180_000,
        'total' => 1_180_000,
        'tax_breakdown' => ['CGST @ (9%)' => 90_000, 'SGST @ (9%)' => 90_000],
    ], $attributes), [
        ['description' => 'Design retainer', 'sac_code' => '998314', 'quantity' => 2, 'unit_price' => 500_000, 'tax_rate' => 1800],
    ], $customer->organization, $customer);
}

/** @return list<list<string>> The downloaded file, without its byte order mark. */
function csvRows(TestResponse $response): array
{
    $content = $response->assertOk()->streamedContent();
    expect($content)->toStartWith("\xEF\xBB\xBF");

    $stream = fopen('php://memory', 'w+');
    fwrite($stream, substr($content, 3));
    rewind($stream);

    $rows = [];
    while (($row = fgetcsv($stream, escape: '')) !== false) {
        $rows[] = $row;
    }
    fclose($stream);

    return $rows;
}

/** @return list<array<string, string>> Each row keyed by its column heading. */
function csvRecords(TestResponse $response): array
{
    $rows = csvRows($response);
    $headings = array_shift($rows);

    return array_map(fn (array $row): array => array_combine($headings, $row), $rows);
}

it('asks a visitor to sign in', function () {
    auth()->logout();

    $this->get(route('reports.tax'))->assertRedirect(route('login'));
    $this->get(route('reports.tax.download', 'sales'))->assertRedirect(route('login'));
});

it('adds up last month unless asked otherwise, leaving out what was not billed', function () {
    taxedInvoice($this->customer, 'INV-1');
    taxedInvoice($this->customer, 'INV-2', ['status' => InvoiceStatus::DRAFT]);
    taxedInvoice($this->customer, 'INV-3', ['status' => InvoiceStatus::VOID]);
    taxedInvoice($this->customer, 'EST-1', ['type' => 'estimate']);
    taxedInvoice($this->customer, 'INV-4')->delete();
    taxedInvoice($this->customer, 'INV-5', ['issued_at' => '2026-12-01']);

    $this->get(route('reports.tax'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Reports/Tax')
        ->where('period', 'last_month')
        ->where('from', '2026-11-01')
        ->where('to', '2026-11-30')
        ->has('totals', 1)
        ->where('totals.0.invoiceCount', 1)
        ->where('totals.0.taxable', 1_000_000)
        ->where('totals.0.tax', 180_000)
        ->where('totals.0.components.0', ['label' => 'CGST @ (9%)', 'amount' => 90_000])
        ->where('totals.0.components.1', ['label' => 'SGST @ (9%)', 'amount' => 90_000])
        ->where('counts', ['sales' => 1, 'items' => 1, 'payments' => 0]));
});

it('keeps currencies apart and counts TDS by the date it was withheld', function () {
    taxedInvoice($this->customer, 'INV-1');
    taxedInvoice($this->customer, 'INV-2', ['currency' => 'USD', 'exchange_rate' => 83, 'tax' => 0, 'total' => 1_000_000, 'tax_breakdown' => null]);
    taxedInvoice($this->customer, 'INV-3', ['issued_at' => '2026-09-05'])
        ->payments()->create(['amount' => 500_000, 'tds_amount' => 100_000, 'currency' => 'INR', 'payment_date' => '2026-11-30']);

    $this->get(route('reports.tax'))->assertInertia(fn (Assert $page) => $page
        ->has('totals', 2)
        ->where('totals.0.currency', 'INR')
        ->where('totals.0.invoiceCount', 1)
        ->where('totals.0.tdsWithheld', 100_000)
        ->where('totals.1.currency', 'USD')
        ->where('totals.1.tax', 0)
        ->where('counts.payments', 1));
});

it('takes a financial year or a range of dates', function () {
    taxedInvoice($this->customer, 'INV-1', ['issued_at' => '2026-03-31']);
    taxedInvoice($this->customer, 'INV-2', ['issued_at' => '2026-04-01']);

    $this->get(route('reports.tax', ['period' => 'this_financial_year']))->assertInertia(fn (Assert $page) => $page
        ->where('from', '2026-04-01')
        ->where('to', '2027-03-31')
        ->where('totals.0.invoiceCount', 1));

    $this->get(route('reports.tax', ['period' => 'custom', 'from' => '2026-03-31', 'to' => '2026-04-01']))
        ->assertInertia(fn (Assert $page) => $page->where('totals.0.invoiceCount', 2));
});

it('refuses a range that is missing a date or runs backwards', function (array $query, string $field) {
    $this->get(route('reports.tax', ['period' => 'custom', ...$query]))->assertSessionHasErrors($field);
})->with([
    'no end' => [['from' => '2026-11-01'], 'to'],
    'backwards' => [['from' => '2026-11-30', 'to' => '2026-11-01'], 'to'],
    'not a date' => [['from' => 'yesterday', 'to' => '2026-11-01'], 'from'],
]);

it('writes a sales register an accountant can add up', function () {
    taxedInvoice($this->customer, 'INV-1', ['tds_amount' => 100_000, 'total' => 1_080_000, 'amount_paid' => 80_000]);

    $response = $this->get(route('reports.tax.download', 'sales'));
    $response->assertHeader('content-disposition', 'attachment; filename=brightline-studio-sales-register-2026-11-01-to-2026-11-30.csv');

    [$row] = csvRecords($response);

    expect($row)->toMatchArray([
        'Invoice number' => 'INV-1',
        'Invoice date' => '2026-11-10',
        'Status' => 'Sent',
        'Customer' => 'Northwind Traders',
        'Customer tax ID' => '29ABCDE1234F1Z5',
        'Place of supply' => 'Karnataka',
        'Currency' => 'INR',
        'Taxable value' => '10000.00',
        'CGST' => '900.00',
        'SGST' => '900.00',
        'UTGST' => '0.00',
        'IGST' => '0.00',
        'Total tax' => '1800.00',
        'Gross total' => '11800.00',
        'TDS' => '1000.00',
        'Net receivable' => '10800.00',
        'Paid (incl. TDS)' => '800.00',
        'Balance' => '10000.00',
        'Net receivable (INR)' => '10800.00',
    ]);
});

it('states no rate or home value for a foreign invoice that has no rate', function () {
    taxedInvoice($this->customer, 'INV-1', ['currency' => 'USD', 'exchange_rate' => 1, 'tax_breakdown' => null]);
    taxedInvoice($this->customer, 'INV-2', ['currency' => 'USD', 'exchange_rate' => 83, 'tax_breakdown' => null, 'issued_at' => '2026-11-11']);

    [$without, $with] = csvRecords($this->get(route('reports.tax.download', 'sales')));

    expect($without['Exchange rate'])->toBe('')
        ->and($without['Net receivable (INR)'])->toBe('')
        ->and($with['Net receivable (INR)'])->toBe('979400.00');
});

it('lists every line with its code and rate', function () {
    taxedInvoice($this->customer, 'INV-1');

    [$row] = csvRecords($this->get(route('reports.tax.download', 'items')));

    expect($row)->toMatchArray([
        'Invoice number' => 'INV-1',
        'HSN/SAC' => '998314',
        'Description' => 'Design retainer',
        'Quantity' => '2',
        'Unit price' => '5000.00',
        'Taxable value' => '10000.00',
        'Tax rate %' => '18',
        'Tax amount' => '1800.00',
    ]);
});

it('lists the payments dated in the period, whenever the invoice was issued', function () {
    $older = taxedInvoice($this->customer, 'INV-1', ['issued_at' => '2026-08-01']);
    $older->payments()->create(['amount' => 900_000, 'tds_amount' => 100_000, 'tds_section' => '194J', 'currency' => 'INR', 'payment_date' => '2026-11-05', 'payment_method' => 'bank_transfer', 'reference' => 'UTR-77']);
    $older->payments()->create(['amount' => 1, 'currency' => 'INR', 'payment_date' => '2026-12-01']);
    taxedInvoice($this->customer, 'INV-2', ['status' => InvoiceStatus::VOID])
        ->payments()->create(['amount' => 5, 'currency' => 'INR', 'payment_date' => '2026-11-06']);

    $rows = csvRecords($this->get(route('reports.tax.download', 'payments')));

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'Payment date' => '2026-11-05',
            'Invoice number' => 'INV-1',
            'Invoice date' => '2026-08-01',
            'Amount received' => '9000.00',
            'TDS withheld' => '1000.00',
            'TDS section' => '194J',
            'Reference' => 'UTR-77',
        ]);
});

it('keeps text from running as a formula in a spreadsheet', function () {
    $this->customer->update(['name' => '=HYPERLINK("https://example.test","x")']);
    taxedInvoice($this->customer, 'INV-1')->payments()
        ->create(['amount' => 100, 'currency' => 'INR', 'payment_date' => '2026-11-12', 'reference' => '@SUM(A1)']);

    [$sale] = csvRecords($this->get(route('reports.tax.download', 'sales')));
    [$payment] = csvRecords($this->get(route('reports.tax.download', 'payments')));

    expect($sale['Customer'])->toStartWith("'=HYPERLINK")
        ->and($payment['Reference'])->toBe("'@SUM(A1)");
});

it('leaves out every other organization\'s records', function () {
    $other = createOrganizationWithLocation([], [], createUserWithTeam());
    $theirs = createCustomerWithLocation(['name' => 'Lakeside Foods'], [], $other);
    taxedInvoice($theirs, 'THEIRS-1')->payments()
        ->create(['amount' => 100, 'tds_amount' => 10, 'currency' => 'INR', 'payment_date' => '2026-11-12']);
    taxedInvoice($this->customer, 'OURS-1');

    $this->get(route('reports.tax'))->assertInertia(fn (Assert $page) => $page
        ->where('totals.0.invoiceCount', 1)
        ->where('totals.0.tdsWithheld', 0)
        ->where('counts', ['sales' => 1, 'items' => 1, 'payments' => 0]));

    foreach (['sales', 'items', 'payments'] as $file) {
        $content = $this->get(route('reports.tax.download', $file))->streamedContent();
        expect($content)->not->toContain('THEIRS-1')->not->toContain('Lakeside');
    }
});

it('has no GST columns for an organization outside India', function () {
    $this->organization->update(['country_code' => 'AE', 'currency' => 'AED']);

    $headings = csvRows($this->get(route('reports.tax.download', 'sales')))[0];

    expect($headings)->not->toContain('CGST')->not->toContain('IGST')
        ->toContain('Total tax')
        ->toContain('Net receivable (AED)');
});

it('knows no other file', function () {
    $this->get('/reports/tax/everything')->assertNotFound();
});
