<?php

use App\Enums\EmailTemplateType;
use App\Mcp\Servers\InvoicingServer;
use App\Mcp\Tools\GetInvoiceTool;
use App\Mcp\Tools\ListInvoicesTool;
use App\Mcp\Tools\ListPaymentsTool;
use App\Mcp\Tools\TaxSummaryTool;
use App\Mcp\Tools\TopItemsTool;
use App\Models\EmailDelivery;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use Illuminate\Testing\Fluent\AssertableJson;

// A fixed day in the middle of a month, a quarter and an April-March
// financial year, so no named period here depends on when the suite runs.
beforeEach(fn () => $this->travelTo('2026-08-15 10:00:00'));

/**
 * @param  array<string, mixed>  $attributes
 * @param  list<array<string, mixed>>|null  $items
 */
function issuedInvoice(Organization $organization, array $attributes = [], ?array $items = null): Invoice
{
    return createInvoiceWithItems(['status' => 'sent', 'issued_at' => now(), ...$attributes], $items, $organization);
}

/** @param  array<string, mixed>  $attributes */
function mcpPaymentOn(Invoice $invoice, array $attributes = []): Payment
{
    return Payment::factory()->forInvoice($invoice)->create([
        'amount' => 1000,
        'payment_date' => now()->toDateString(),
        'reference' => null,
        'notes' => null,
        ...$attributes,
    ]);
}

/** @param  array<string, mixed>  $attributes */
function emailAbout(Invoice $invoice, EmailTemplateType $type, string $on, bool $failed = false, array $attributes = []): EmailDelivery
{
    $factory = EmailDelivery::factory();

    return ($failed ? $factory->failed('Rejected by leaky-error@example.test') : $factory->sent())->create([
        'organization_id' => $invoice->organization_id,
        'invoice_id' => $invoice->id,
        'template_type' => $type,
        'recipients' => ['secret-recipient@example.test'],
        'queued_at' => $on,
        'sent_at' => $failed ? null : $on,
        ...$attributes,
    ]);
}

/**
 * @param  class-string  $tool
 * @param  array<string, mixed>  $arguments
 */
function askMcp(Organization $organization, string $tool, array $arguments = [])
{
    return InvoicingServer::actingAs($organization->owner)->tool($tool, $arguments);
}

/*
|--------------------------------------------------------------------------
| tax-summary
|--------------------------------------------------------------------------
*/

test('tax-summary reports tax, TCS and TDS apart for each currency', function () {
    $organization = createOrganizationWithLocation();

    $rupees = issuedInvoice($organization, [
        'subtotal' => 100000,
        'tax' => 18000,
        'total' => 118100,
        'tax_breakdown' => ['CGST @ (9%)' => 9000, 'SGST @ (9%)' => 9000],
        'tcs_amount' => 100,
        'tds_amount' => 10000,
    ]);
    issuedInvoice($organization, ['currency' => 'USD', 'exchange_rate' => 83, 'subtotal' => 5000, 'tax' => 0, 'total' => 5000]);
    mcpPaymentOn($rupees, ['tds_amount' => 2000, 'tds_section' => '194J']);

    askMcp($organization, TaxSummaryTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('from', '2026-08-01')
            ->where('to', '2026-08-31')
            ->has('by_currency', 2)
            ->where('by_currency.0.currency', 'INR')
            ->where('by_currency.0.invoice_count', 1)
            ->where('by_currency.0.taxable_value_cents', 100000)
            ->where('by_currency.0.taxable_value', '₹1,000.00')
            ->where('by_currency.0.tax_cents', 18000)
            ->where('by_currency.0.tax_components.0.label', 'CGST @ (9%)')
            ->where('by_currency.0.tax_components.0.amount_cents', 9000)
            ->where('by_currency.0.tax_components.1.label', 'SGST @ (9%)')
            ->where('by_currency.0.tcs_cents', 100)
            ->where('by_currency.0.tds_expected_on_invoices_cents', 10000)
            ->where('by_currency.0.tds_withheld_cents', 2000)
            ->where('by_currency.1.currency', 'USD')
            ->where('by_currency.1.taxable_value_cents', 5000)
            ->where('by_currency.1.tax_components', [])
            ->etc());
});

test('tax-summary leaves out drafts, voided invoices and estimates', function () {
    $organization = createOrganizationWithLocation();
    issuedInvoice($organization, ['subtotal' => 100]);
    issuedInvoice($organization, ['status' => 'draft', 'subtotal' => 7000]);
    issuedInvoice($organization, ['status' => 'void', 'subtotal' => 8000]);
    issuedInvoice($organization, ['type' => 'estimate', 'subtotal' => 9000]);

    askMcp($organization, TaxSummaryTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('by_currency.0.invoice_count', 1)
            ->where('by_currency.0.taxable_value_cents', 100)
            ->etc());
});

test('tax-summary takes the periods a return is filed by', function (string $period, string $from, string $to, int $taxable) {
    $organization = createOrganizationWithLocation();
    issuedInvoice($organization, ['issued_at' => '2026-05-10', 'subtotal' => 100]);
    issuedInvoice($organization, ['issued_at' => '2026-02-10', 'subtotal' => 200]);

    askMcp($organization, TaxSummaryTool::class, ['period' => $period])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('from', $from)
            ->where('to', $to)
            ->where('by_currency.0.taxable_value_cents', $taxable)
            ->etc());
})->with([
    'last quarter' => ['last_quarter', '2026-04-01', '2026-06-30', 100],
    'this financial year' => ['this_financial_year', '2026-04-01', '2027-03-31', 100],
    'last financial year' => ['last_financial_year', '2025-04-01', '2026-03-31', 200],
]);

test('tax-summary lets an explicit range override the period, open on either side', function () {
    $organization = createOrganizationWithLocation();
    issuedInvoice($organization, ['issued_at' => '2023-03-31', 'subtotal' => 100]);
    issuedInvoice($organization, ['issued_at' => '2026-05-10', 'subtotal' => 200]);

    askMcp($organization, TaxSummaryTool::class, ['period' => 'this_month', 'from' => '2026-05-10', 'to' => '2026-05-10'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('by_currency.0.taxable_value_cents', 200)
            ->etc());

    // Only "to", and years ago: everything up to it, not an inverted range.
    askMcp($organization, TaxSummaryTool::class, ['to' => '2023-03-31'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('from', '2000-01-01')
            ->where('by_currency.0.taxable_value_cents', 100)
            ->etc());

    askMcp($organization, TaxSummaryTool::class, ['from' => '2026-01-01'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('to', '2026-08-15')
            ->where('by_currency.0.taxable_value_cents', 200)
            ->etc());
});

test('tax-summary says nothing was billed rather than inventing a currency', function () {
    askMcp(createOrganizationWithLocation(), TaxSummaryTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json->where('by_currency', [])->etc());
});

test('the period tools reject a period or range they cannot read', function (string $tool, array $arguments) {
    askMcp(createOrganizationWithLocation(), $tool, $arguments)->assertHasErrors();
})->with([
    TaxSummaryTool::class,
    ListPaymentsTool::class,
    TopItemsTool::class,
])->with([
    'unknown period' => [['period' => 'last_12_months']],
    'ends before it starts' => [['from' => '2026-08-01', 'to' => '2026-07-01']],
    'not a date' => [['from' => 'soon-ish']],
]);

/*
|--------------------------------------------------------------------------
| list-payments
|--------------------------------------------------------------------------
*/

test('list-payments shows each payment with its TDS and what was credited', function () {
    $organization = createOrganizationWithLocation();
    $rupees = issuedInvoice($organization, ['invoice_number' => 'INV-INR', 'total' => 500000]);
    $dollars = issuedInvoice($organization, ['invoice_number' => 'INV-USD', 'currency' => 'USD', 'exchange_rate' => 83, 'total' => 500000]);

    mcpPaymentOn($rupees, ['amount' => 90000, 'tds_amount' => 10000, 'tds_section' => '194J', 'payment_date' => '2026-08-01', 'reference' => 'NEFT-1', 'notes' => 'private note']);
    mcpPaymentOn($dollars, ['amount' => 1000, 'received_amount' => 84000, 'payment_date' => '2026-08-02']);
    mcpPaymentOn($dollars, ['amount' => 2000, 'payment_date' => '2026-08-31']);

    askMcp($organization, ListPaymentsTool::class)
        ->assertOk()
        ->assertDontSee('private note')
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('matching_count', 3)
            ->where('returned_count', 3)
            ->where('truncated', false)
            ->where('home_currency', 'INR')
            // Newest first; nothing recorded for a foreign payment stays unknown.
            ->where('payments.0.payment_date', '2026-08-31')
            ->where('payments.0.currency', 'USD')
            ->where('payments.0.credited_cents', null)
            ->where('payments.0.credited', null)
            ->where('payments.1.credited_cents', 84000)
            ->where('payments.1.credited', '₹840.00')
            ->where('payments.2.invoice_number', 'INV-INR')
            ->where('payments.2.amount_cents', 90000)
            ->where('payments.2.tds_amount_cents', 10000)
            ->where('payments.2.tds_section', '194J')
            ->where('payments.2.credited_cents', 90000)
            ->where('payments.2.reference', 'NEFT-1')
            ->has('by_currency', 2)
            ->where('by_currency.0.currency', 'INR')
            ->where('by_currency.0.amount_cents', 90000)
            ->where('by_currency.0.tds_amount_cents', 10000)
            ->where('by_currency.1.currency', 'USD')
            ->where('by_currency.1.payment_count', 2)
            ->where('by_currency.1.amount_cents', 3000)
            ->where('credited_total.currency', 'INR')
            ->where('credited_total.amount_cents', 174000)
            ->where('credited_total.unrecorded_payment_count', 1)
            ->etc());
});

test('list-payments does not call a TDS-only foreign payment unrecorded', function () {
    $organization = createOrganizationWithLocation();
    $dollars = issuedInvoice($organization, ['currency' => 'USD', 'exchange_rate' => 83]);
    mcpPaymentOn($dollars, ['amount' => 0, 'tds_amount' => 500]);

    askMcp($organization, ListPaymentsTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('payments.0.credited_cents', 0)
            ->where('credited_total.unrecorded_payment_count', 0)
            ->etc());
});

test('list-payments leaves out other periods and voided, trashed or estimate documents', function () {
    $organization = createOrganizationWithLocation();
    mcpPaymentOn(issuedInvoice($organization, ['invoice_number' => 'INV-KEPT']));
    mcpPaymentOn(issuedInvoice($organization, ['invoice_number' => 'INV-EARLY']), ['payment_date' => '2026-07-31']);
    mcpPaymentOn(issuedInvoice($organization, ['invoice_number' => 'INV-VOID', 'status' => 'void']));
    mcpPaymentOn(issuedInvoice($organization, ['invoice_number' => 'EST-PAID', 'type' => 'estimate']));
    $trashed = issuedInvoice($organization, ['invoice_number' => 'INV-GONE']);
    mcpPaymentOn($trashed);
    $trashed->delete();

    askMcp($organization, ListPaymentsTool::class)
        ->assertOk()
        ->assertSee('INV-KEPT')
        ->assertDontSee(['INV-EARLY', 'INV-VOID', 'EST-PAID', 'INV-GONE']);

    askMcp($organization, ListPaymentsTool::class, ['period' => 'last_month'])
        ->assertOk()
        ->assertSee('INV-EARLY')
        ->assertDontSee('INV-KEPT');
});

test('list-payments filters by part of a customer name, whatever its case', function () {
    $organization = createOrganizationWithLocation();
    $acme = createCustomerWithLocation(['name' => 'Acme Industries'], [], $organization);
    $globex = createCustomerWithLocation(['name' => 'Globex Corp'], [], $organization);
    mcpPaymentOn(createInvoiceWithItems(['invoice_number' => 'INV-ACME', 'status' => 'sent'], null, $organization, $acme));
    mcpPaymentOn(createInvoiceWithItems(['invoice_number' => 'INV-GLOBEX', 'status' => 'sent'], null, $organization, $globex));

    askMcp($organization, ListPaymentsTool::class, ['customer' => 'acme'])
        ->assertOk()
        ->assertSee('INV-ACME')
        ->assertDontSee('INV-GLOBEX')
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('matching_count', 1)
            ->where('by_currency.0.amount_cents', 1000)
            ->etc());
});

test('list-payments looks across all time when given an invoice number and no period', function () {
    $organization = createOrganizationWithLocation();
    $old = issuedInvoice($organization, ['invoice_number' => 'INV-1', 'issued_at' => '2025-01-01']);
    mcpPaymentOn($old, ['payment_date' => '2025-02-01', 'amount' => 111]);
    mcpPaymentOn(issuedInvoice($organization, ['invoice_number' => 'INV-10']));

    // The number is matched whole: INV-10 is another invoice.
    askMcp($organization, ListPaymentsTool::class, ['invoice_number' => 'INV-1'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('matching_count', 1)
            ->where('payments.0.amount_cents', 111)
            ->etc());

    askMcp($organization, ListPaymentsTool::class, ['invoice_number' => 'INV-1', 'period' => 'this_month'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json->where('matching_count', 0)->etc());
});

test('list-payments totals every match, not only the rows returned', function () {
    $organization = createOrganizationWithLocation();
    $invoice = issuedInvoice($organization, ['total' => 500000]);

    foreach ([100, 200, 300] as $amount) {
        mcpPaymentOn($invoice, ['amount' => $amount]);
    }

    askMcp($organization, ListPaymentsTool::class, ['limit' => 2])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('matching_count', 3)
            ->where('returned_count', 2)
            ->where('truncated', true)
            ->has('payments', 2)
            ->where('by_currency.0.amount_cents', 600)
            ->where('credited_total.amount_cents', 600)
            ->etc());
});

test('list-payments rejects a limit above the maximum', function () {
    askMcp(createOrganizationWithLocation(), ListPaymentsTool::class, ['limit' => 101])->assertHasErrors();
});

/*
|--------------------------------------------------------------------------
| top-items
|--------------------------------------------------------------------------
*/

test('top-items ranks line descriptions by pre-tax amount within each currency', function () {
    $organization = createOrganizationWithLocation();

    issuedInvoice($organization, [], [
        ['description' => 'Cloud hosting', 'sac_code' => '998315', 'quantity' => 1, 'unit_price' => 3000],
        ['description' => 'Consulting', 'quantity' => 2, 'unit_price' => 5000],
    ]);
    issuedInvoice($organization, [], [['description' => '  cloud HOSTING ', 'quantity' => 4, 'unit_price' => 3000]]);
    issuedInvoice($organization, ['currency' => 'USD', 'exchange_rate' => 83], [['description' => 'Consulting', 'unit_price' => 700]]);
    issuedInvoice($organization, ['status' => 'draft'], [['description' => 'Drafted', 'unit_price' => 900000]]);
    issuedInvoice($organization, ['status' => 'void'], [['description' => 'Voided', 'unit_price' => 900000]]);
    issuedInvoice($organization, ['type' => 'estimate'], [['description' => 'Quoted', 'unit_price' => 900000]]);
    issuedInvoice($organization, ['issued_at' => '2025-12-31'], [['description' => 'Last year', 'unit_price' => 900000]]);

    askMcp($organization, TopItemsTool::class)
        ->assertOk()
        ->assertDontSee(['Drafted', 'Voided', 'Quoted', 'Last year'])
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('from', '2026-01-01')
            ->has('by_currency', 2)
            ->where('by_currency.0.currency', 'INR')
            ->where('by_currency.0.total_cents', 25000)
            ->where('by_currency.0.item_count', 2)
            ->where('by_currency.0.items.0.rank', 1)
            ->where('by_currency.0.items.0.amount_cents', 15000)
            ->where('by_currency.0.items.0.amount', '₹150.00')
            ->where('by_currency.0.items.0.sac_code', '998315')
            ->where('by_currency.0.items.0.quantity', 5)
            ->where('by_currency.0.items.0.invoice_count', 2)
            ->where('by_currency.0.items.1.description', 'Consulting')
            ->where('by_currency.0.items.1.amount_cents', 10000)
            ->where('by_currency.1.currency', 'USD')
            ->where('by_currency.1.total_cents', 700)
            ->etc());
});

test('top-items limits each currency and says how many items there were', function () {
    $organization = createOrganizationWithLocation();
    issuedInvoice($organization, [], [
        ['description' => 'Small', 'unit_price' => 100],
        ['description' => 'Large', 'unit_price' => 300],
        ['description' => 'Medium', 'unit_price' => 200],
    ]);
    issuedInvoice($organization, ['currency' => 'USD', 'exchange_rate' => 83], [['description' => 'Abroad', 'unit_price' => 1]]);

    askMcp($organization, TopItemsTool::class, ['limit' => 2])
        ->assertOk()
        ->assertDontSee('Small')
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('by_currency.0.item_count', 3)
            ->where('by_currency.0.returned_count', 2)
            ->where('by_currency.0.truncated', true)
            ->where('by_currency.0.total_cents', 600)
            ->where('by_currency.0.items.0.description', 'Large')
            ->where('by_currency.0.items.1.description', 'Medium')
            ->where('by_currency.1.returned_count', 1)
            ->where('by_currency.1.truncated', false)
            ->etc());
});

test('top-items narrows to descriptions containing a word', function () {
    $organization = createOrganizationWithLocation();
    issuedInvoice($organization, [], [
        ['description' => 'Web Hosting', 'unit_price' => 100],
        ['description' => 'Design', 'unit_price' => 900],
    ]);

    askMcp($organization, TopItemsTool::class, ['matching' => 'hosting'])
        ->assertOk()
        ->assertDontSee('Design')
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('by_currency.0.total_cents', 100)
            ->etc());
});

test('top-items rejects a limit above the maximum', function () {
    askMcp(createOrganizationWithLocation(), TopItemsTool::class, ['limit' => 51])->assertHasErrors();
});

/*
|--------------------------------------------------------------------------
| Email history
|--------------------------------------------------------------------------
*/

test('get-invoice says when the document was emailed and reminded', function () {
    $organization = createOrganizationWithLocation();
    $invoice = issuedInvoice($organization, ['invoice_number' => 'INV-MAIL']);

    emailAbout($invoice, EmailTemplateType::InvoiceInitial, '2026-07-01 09:00:00');
    emailAbout($invoice, EmailTemplateType::InvoiceReminder, '2026-07-20 09:00:00');
    emailAbout($invoice, EmailTemplateType::InvoiceThankYou, '2026-08-01 09:00:00');
    emailAbout($invoice, EmailTemplateType::InvoiceOverdue, '2026-08-10 09:00:00', failed: true);

    askMcp($organization, GetInvoiceTool::class, ['identifier' => 'INV-MAIL'])
        ->assertOk()
        ->assertDontSee(['secret-recipient', 'leaky-error', 'Payment Thank You'])
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('email_history.emailed', true)
            ->where('email_history.first_emailed_at', '2026-07-01')
            ->where('email_history.last_emailed_at', '2026-07-20')
            ->where('email_history.reminders_sent', 1)
            ->where('email_history.last_reminder_at', '2026-07-20')
            ->where('email_history.latest_attempt_failed', true)
            ->where('email_history.attempt_count', 3)
            ->has('email_history.attempts', 3)
            ->where('email_history.attempts.2.email', 'Overdue Notice')
            ->where('email_history.attempts.2.status', 'failed')
            ->where('email_history.attempts.2.queued_at', '2026-08-10')
            ->where('email_history.attempts.2.sent_at', null)
            ->etc());
});

test('get-invoice counts the reminders that chase the document\'s own type', function () {
    $organization = createOrganizationWithLocation();

    // An estimate edited into an invoice keeps the emails it had.
    $invoice = issuedInvoice($organization, ['invoice_number' => 'INV-WAS-QUOTE']);
    emailAbout($invoice, EmailTemplateType::EstimateReminder, '2026-07-01');

    $estimate = issuedInvoice($organization, ['invoice_number' => 'EST-CHASED', 'type' => 'estimate']);
    emailAbout($estimate, EmailTemplateType::EstimateReminder, '2026-07-02');

    askMcp($organization, GetInvoiceTool::class, ['identifier' => 'INV-WAS-QUOTE'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('email_history.emailed', true)
            ->where('email_history.reminders_sent', 0)
            ->etc());

    askMcp($organization, GetInvoiceTool::class, ['identifier' => 'EST-CHASED'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('email_history.reminders_sent', 1)
            ->where('email_history.last_reminder_at', '2026-07-02')
            ->etc());
});

test('get-invoice says a document was never emailed', function () {
    $organization = createOrganizationWithLocation();
    issuedInvoice($organization, ['invoice_number' => 'INV-QUIET']);

    askMcp($organization, GetInvoiceTool::class, ['identifier' => 'INV-QUIET'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('email_history.emailed', false)
            ->where('email_history.first_emailed_at', null)
            ->where('email_history.reminders_sent', 0)
            ->where('email_history.latest_attempt_failed', false)
            ->where('email_history.attempts', [])
            ->etc());
});

test('list-invoices filters by whether a document was emailed', function () {
    $organization = createOrganizationWithLocation();

    emailAbout(issuedInvoice($organization, ['invoice_number' => 'INV-SENT']), EmailTemplateType::InvoiceInitial, '2026-08-01');
    emailAbout(issuedInvoice($organization, ['invoice_number' => 'INV-BOUNCED']), EmailTemplateType::InvoiceInitial, '2026-08-01', failed: true);
    emailAbout(issuedInvoice($organization, ['invoice_number' => 'INV-THANKED']), EmailTemplateType::InvoiceThankYou, '2026-08-01');
    // Sent before the template was recorded: still an email about the invoice.
    emailAbout(issuedInvoice($organization, ['invoice_number' => 'INV-LEGACY']), EmailTemplateType::InvoiceInitial, '2026-08-01', attributes: ['template_type' => null]);
    issuedInvoice($organization, ['invoice_number' => 'INV-NEVER']);

    askMcp($organization, ListInvoicesTool::class, ['emailed' => true])
        ->assertOk()
        ->assertSee(['INV-SENT', 'INV-LEGACY'])
        ->assertDontSee(['INV-BOUNCED', 'INV-THANKED', 'INV-NEVER']);

    askMcp($organization, ListInvoicesTool::class, ['emailed' => false])
        ->assertOk()
        ->assertSee(['INV-BOUNCED', 'INV-THANKED', 'INV-NEVER'])
        ->assertDontSee(['INV-SENT', 'INV-LEGACY']);

    askMcp($organization, ListInvoicesTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json->where('matching_count', 5)->etc());
});

test('list-invoices rejects an emailed filter that is not yes or no', function () {
    askMcp(createOrganizationWithLocation(), ListInvoicesTool::class, ['emailed' => 'maybe'])->assertHasErrors();
});
