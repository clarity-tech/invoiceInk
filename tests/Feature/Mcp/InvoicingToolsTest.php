<?php

use App\Mcp\Servers\InvoicingServer;
use App\Mcp\Tools\GetInvoiceTool;
use App\Mcp\Tools\ListCustomersTool;
use App\Mcp\Tools\ListInvoicesTool;
use App\Mcp\Tools\ListOrganizationsTool;
use App\Mcp\Tools\OutstandingReportTool;
use App\Mcp\Tools\RevenueSummaryTool;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use App\Services\DashboardFigures;
use Illuminate\Testing\Fluent\AssertableJson;

/*
|--------------------------------------------------------------------------
| list-invoices
|--------------------------------------------------------------------------
*/

test('list-invoices returns the organization\'s invoices', function () {
    $organization = createOrganizationWithLocation();
    createInvoiceWithItems(['invoice_number' => 'INV-1001'], null, $organization);

    InvoicingServer::actingAs($organization->owner)
        ->tool(ListInvoicesTool::class)
        ->assertOk()
        ->assertSee('INV-1001');
});

test('list-invoices excludes estimates unless asked for them', function () {
    $organization = createOrganizationWithLocation();
    createInvoiceWithItems(['invoice_number' => 'INV-2001'], null, $organization);
    createInvoiceWithItems(['invoice_number' => 'EST-2001', 'type' => 'estimate'], null, $organization);

    $server = InvoicingServer::actingAs($organization->owner);

    $server->tool(ListInvoicesTool::class)
        ->assertOk()
        ->assertSee('INV-2001')
        ->assertDontSee('EST-2001');

    InvoicingServer::actingAs($organization->owner)
        ->tool(ListInvoicesTool::class, ['type' => 'estimate'])
        ->assertOk()
        ->assertSee('EST-2001')
        ->assertDontSee('INV-2001');

    InvoicingServer::actingAs($organization->owner)
        ->tool(ListInvoicesTool::class, ['type' => 'all'])
        ->assertOk()
        ->assertSee('INV-2001')
        ->assertSee('EST-2001');
});

test('list-invoices filters by status', function () {
    $organization = createOrganizationWithLocation();
    createInvoiceWithItems(['invoice_number' => 'INV-DRAFT', 'status' => 'draft'], null, $organization);
    createInvoiceWithItems(['invoice_number' => 'INV-PAID', 'status' => 'paid'], null, $organization);

    InvoicingServer::actingAs($organization->owner)
        ->tool(ListInvoicesTool::class, ['status' => 'paid'])
        ->assertOk()
        ->assertSee('INV-PAID')
        ->assertDontSee('INV-DRAFT');
});

test('list-invoices can return only overdue invoices', function () {
    $organization = createOrganizationWithLocation();

    createInvoiceWithItems([
        'invoice_number' => 'INV-LATE',
        'status' => 'sent',
        'due_at' => now()->subDays(10),
    ], null, $organization);

    createInvoiceWithItems([
        'invoice_number' => 'INV-FUTURE',
        'status' => 'sent',
        'due_at' => now()->addDays(10),
    ], null, $organization);

    InvoicingServer::actingAs($organization->owner)
        ->tool(ListInvoicesTool::class, ['overdue' => true])
        ->assertOk()
        ->assertSee('INV-LATE')
        ->assertDontSee('INV-FUTURE');
});

test('list-invoices filters by customer name', function () {
    $organization = createOrganizationWithLocation();
    $acme = createCustomerWithLocation(['name' => 'Acme Industries'], [], $organization);
    $globex = createCustomerWithLocation(['name' => 'Globex Corp'], [], $organization);

    createInvoiceWithItems(['invoice_number' => 'INV-ACME'], null, $organization, $acme);
    createInvoiceWithItems(['invoice_number' => 'INV-GLOBEX'], null, $organization, $globex);

    InvoicingServer::actingAs($organization->owner)
        ->tool(ListInvoicesTool::class, ['customer' => 'Acme'])
        ->assertOk()
        ->assertSee('INV-ACME')
        ->assertDontSee('INV-GLOBEX');
});

test('list-invoices reports when results were truncated by the limit', function () {
    $organization = createOrganizationWithLocation();

    foreach (range(1, 5) as $i) {
        createInvoiceWithItems(['invoice_number' => "INV-30{$i}"], null, $organization);
    }

    InvoicingServer::actingAs($organization->owner)
        ->tool(ListInvoicesTool::class, ['limit' => 2])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('matching_count', 5)
            ->where('returned_count', 2)
            ->where('truncated', true)
            ->etc());
});

test('list-invoices rejects a limit above the maximum with a usable message', function () {
    $organization = createOrganizationWithLocation();

    InvoicingServer::actingAs($organization->owner)
        ->tool(ListInvoicesTool::class, ['limit' => 5000])
        ->assertHasErrors();
});

/*
|--------------------------------------------------------------------------
| get-invoice
|--------------------------------------------------------------------------
*/

test('get-invoice returns line items and payments', function () {
    $organization = createOrganizationWithLocation();

    $invoice = createInvoiceWithItems([
        'invoice_number' => 'INV-4001',
        'status' => 'partially_paid',
        'total' => 11800,
        'amount_paid' => 3000,
    ], [
        ['description' => 'Consulting retainer', 'quantity' => 2, 'unit_price' => 5000, 'tax_rate' => 18.00],
    ], $organization);

    Payment::create([
        'invoice_id' => $invoice->id,
        'amount' => 2400,
        'tds_amount' => 600,
        'currency' => 'INR',
        'payment_date' => now(),
        'payment_method' => 'bank_transfer',
        'reference' => 'NEFT-99',
    ]);

    InvoicingServer::actingAs($organization->owner)
        ->tool(GetInvoiceTool::class, ['identifier' => 'INV-4001'])
        ->assertOk()
        ->assertSee('Consulting retainer')
        ->assertSee('NEFT-99')
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('invoice_number', 'INV-4001')
            ->where('totals.total_cents', 11800)
            ->where('totals.amount_paid_cents', 3000)
            ->where('totals.balance_cents', 8800)
            ->where('payments.0.amount_cents', 2400)
            ->where('payments.0.tds_amount_cents', 600)
            ->etc());
});

test('get-invoice states a line total before tax, as its cents do', function () {
    $organization = createOrganizationWithLocation();
    createInvoiceWithItems(['invoice_number' => 'INV-4003'], [
        ['description' => 'Retainer', 'quantity' => 2, 'unit_price' => 5000, 'tax_rate' => 1800],
    ], $organization);

    InvoicingServer::actingAs($organization->owner)
        ->tool(GetInvoiceTool::class, ['identifier' => 'INV-4003'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('items.0.line_total_cents', 10000)
            ->where('items.0.line_total', '₹100.00')
            ->where('items.0.tax_amount_cents', 1800)
            ->etc());
});

test('get-invoice can be looked up by ulid', function () {
    $organization = createOrganizationWithLocation();
    $invoice = createInvoiceWithItems(['invoice_number' => 'INV-4002'], null, $organization);

    InvoicingServer::actingAs($organization->owner)
        ->tool(GetInvoiceTool::class, ['identifier' => $invoice->ulid])
        ->assertOk()
        ->assertSee('INV-4002');
});

test('get-invoice explains itself when the identifier matches nothing', function () {
    $organization = createOrganizationWithLocation();

    InvoicingServer::actingAs($organization->owner)
        ->tool(GetInvoiceTool::class, ['identifier' => 'INV-NOPE'])
        ->assertHasErrors()
        ->assertSee('list-invoices');
});

/*
|--------------------------------------------------------------------------
| list-customers
|--------------------------------------------------------------------------
*/

test('list-customers returns customers with their invoice counts', function () {
    $organization = createOrganizationWithLocation();
    $customer = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $organization);

    createInvoiceWithItems(['invoice_number' => 'INV-5001'], null, $organization, $customer);
    createInvoiceWithItems(['invoice_number' => 'INV-5002'], null, $organization, $customer);
    createInvoiceWithItems(['invoice_number' => 'EST-5001', 'type' => 'estimate'], null, $organization, $customer);

    InvoicingServer::actingAs($organization->owner)
        ->tool(ListCustomersTool::class)
        ->assertOk()
        ->assertSee('Northwind Traders')
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('customers.0.name', 'Northwind Traders')
            // Estimates are not invoices and must not inflate the count.
            ->where('customers.0.invoice_count', 2)
            ->etc());
});

test('list-customers searches by name', function () {
    $organization = createOrganizationWithLocation();
    createCustomerWithLocation(['name' => 'Contoso Ltd'], [], $organization);
    createCustomerWithLocation(['name' => 'Fabrikam Inc'], [], $organization);

    InvoicingServer::actingAs($organization->owner)
        ->tool(ListCustomersTool::class, ['search' => 'Contoso'])
        ->assertOk()
        ->assertSee('Contoso Ltd')
        ->assertDontSee('Fabrikam Inc');
});

/*
|--------------------------------------------------------------------------
| list-organizations
|--------------------------------------------------------------------------
*/

test('list-organizations marks which organization is current', function () {
    $organization = createOrganizationWithLocation(['name' => 'Primary Org']);

    InvoicingServer::actingAs($organization->owner)
        ->tool(ListOrganizationsTool::class)
        ->assertOk()
        ->assertSee('Primary Org')
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('current_organization_id', $organization->id)
            ->where('organizations.0.is_current', true)
            ->etc());
});

/*
|--------------------------------------------------------------------------
| outstanding-report
|--------------------------------------------------------------------------
*/

test('outstanding-report buckets invoices by how overdue they are', function () {
    $organization = createOrganizationWithLocation();

    $ages = [
        'INV-NOTDUE' => now()->addDays(5),
        'INV-15D' => now()->subDays(15),
        'INV-45D' => now()->subDays(45),
        'INV-75D' => now()->subDays(75),
        'INV-200D' => now()->subDays(200),
    ];

    foreach ($ages as $number => $dueAt) {
        createInvoiceWithItems([
            'invoice_number' => $number,
            'status' => 'sent',
            'due_at' => $dueAt,
            'total' => 10000,
            'amount_paid' => 0,
        ], null, $organization);
    }

    InvoicingServer::actingAs($organization->owner)
        ->tool(OutstandingReportTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('open_invoice_count', 5)
            ->where('by_currency.0.total_outstanding_cents', 50000)
            ->where('by_currency.0.buckets.0.key', 'not_yet_due')
            ->where('by_currency.0.buckets.0.invoice_count', 1)
            ->where('by_currency.0.buckets.1.key', 'overdue_1_30')
            ->where('by_currency.0.buckets.1.invoice_count', 1)
            ->where('by_currency.0.buckets.2.key', 'overdue_31_60')
            ->where('by_currency.0.buckets.2.invoice_count', 1)
            ->where('by_currency.0.buckets.3.key', 'overdue_61_90')
            ->where('by_currency.0.buckets.3.invoice_count', 1)
            ->where('by_currency.0.buckets.4.key', 'overdue_90_plus')
            ->where('by_currency.0.buckets.4.invoice_count', 1)
            ->etc());
});

test('outstanding-report counts partially paid invoices, not just wholly unpaid ones', function () {
    $organization = createOrganizationWithLocation();

    // Invoice::unpaid() means "amount_paid = 0"; using it here would drop this
    // invoice entirely and understate what is owed.
    createInvoiceWithItems([
        'invoice_number' => 'INV-PART',
        'status' => 'partially_paid',
        'due_at' => now()->subDays(5),
        'total' => 10000,
        'amount_paid' => 4000,
    ], null, $organization);

    InvoicingServer::actingAs($organization->owner)
        ->tool(OutstandingReportTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('open_invoice_count', 1)
            ->where('by_currency.0.total_outstanding_cents', 6000)
            ->etc());
});

test('outstanding-report excludes paid, void, and estimate documents', function () {
    $organization = createOrganizationWithLocation();

    createInvoiceWithItems([
        'invoice_number' => 'INV-SETTLED', 'status' => 'paid',
        'total' => 10000, 'amount_paid' => 10000, 'due_at' => now()->subDays(5),
    ], null, $organization);

    createInvoiceWithItems([
        'invoice_number' => 'INV-CANCELLED', 'status' => 'void',
        'total' => 10000, 'amount_paid' => 0, 'due_at' => now()->subDays(5),
    ], null, $organization);

    createInvoiceWithItems([
        'invoice_number' => 'EST-OPEN', 'type' => 'estimate', 'status' => 'sent',
        'total' => 10000, 'amount_paid' => 0, 'due_at' => now()->subDays(5),
    ], null, $organization);

    InvoicingServer::actingAs($organization->owner)
        ->tool(OutstandingReportTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('open_invoice_count', 0)
            ->etc());
});

/*
|--------------------------------------------------------------------------
| revenue-summary
|--------------------------------------------------------------------------
*/

test('revenue-summary separates what was invoiced from what was collected', function () {
    $organization = createOrganizationWithLocation();

    // Raised last year, paid this month: collected counts it, invoiced does not.
    $old = createInvoiceWithItems([
        'invoice_number' => 'INV-OLD',
        'status' => 'paid',
        'issued_at' => now()->subYear(),
        'total' => 20000,
        'amount_paid' => 20000,
    ], null, $organization);

    Payment::create([
        'invoice_id' => $old->id,
        'amount' => 20000,
        'currency' => 'INR',
        'payment_date' => now(),
        'payment_method' => 'bank_transfer',
    ]);

    // Raised this month, unpaid: invoiced counts it, collected does not.
    createInvoiceWithItems([
        'invoice_number' => 'INV-NEW',
        'status' => 'sent',
        'issued_at' => now(),
        'total' => 30000,
        'amount_paid' => 0,
    ], null, $organization);

    InvoicingServer::actingAs($organization->owner)
        ->tool(RevenueSummaryTool::class, ['period' => 'this_month'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('by_currency.0.invoiced_cents', 30000)
            ->where('by_currency.0.collected_cents', 20000)
            ->where('by_currency.0.outstanding_on_period_invoices_cents', 30000)
            ->etc());
});

test('revenue-summary reports TDS withheld apart from the cash collected', function () {
    $organization = createOrganizationWithLocation();

    $invoice = createInvoiceWithItems([
        'status' => 'paid',
        'issued_at' => now(),
        'total' => 20000,
        'amount_paid' => 20000,
    ], null, $organization);

    Payment::create([
        'invoice_id' => $invoice->id,
        'amount' => 19600,
        'tds_amount' => 400,
        'currency' => 'INR',
        'payment_date' => now(),
    ]);

    InvoicingServer::actingAs($organization->owner)
        ->tool(RevenueSummaryTool::class, ['period' => 'this_month'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('by_currency.0.collected_cents', 19600)
            ->where('by_currency.0.tds_withheld_cents', 400)
            ->where('by_currency.0.outstanding_on_period_invoices_cents', 0)
            ->etc());
});

test('revenue-summary excludes void invoices and estimates', function () {
    $organization = createOrganizationWithLocation();

    createInvoiceWithItems([
        'invoice_number' => 'INV-OK', 'status' => 'sent',
        'issued_at' => now(), 'total' => 10000, 'amount_paid' => 0,
    ], null, $organization);

    createInvoiceWithItems([
        'invoice_number' => 'INV-VOID', 'status' => 'void',
        'issued_at' => now(), 'total' => 55000, 'amount_paid' => 0,
    ], null, $organization);

    createInvoiceWithItems([
        'invoice_number' => 'EST-1', 'type' => 'estimate', 'status' => 'sent',
        'issued_at' => now(), 'total' => 77000, 'amount_paid' => 0,
    ], null, $organization);

    InvoicingServer::actingAs($organization->owner)
        ->tool(RevenueSummaryTool::class, ['period' => 'this_month'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('by_currency.0.invoiced_cents', 10000)
            ->etc());
});

test('revenue-summary honours an explicit date range over the named period', function () {
    $organization = createOrganizationWithLocation();

    createInvoiceWithItems([
        'invoice_number' => 'INV-JAN', 'status' => 'sent',
        'issued_at' => now()->subMonths(6), 'total' => 12345, 'amount_paid' => 0,
    ], null, $organization);

    InvoicingServer::actingAs($organization->owner)
        ->tool(RevenueSummaryTool::class, [
            'from' => now()->subMonths(7)->toDateString(),
            'to' => now()->subMonths(5)->toDateString(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('by_currency.0.invoiced_cents', 12345)
            ->etc());
});

test('revenue-summary rejects a range that ends before it starts', function () {
    $organization = createOrganizationWithLocation();

    InvoicingServer::actingAs($organization->owner)
        ->tool(RevenueSummaryTool::class, [
            'from' => now()->toDateString(),
            'to' => now()->subMonth()->toDateString(),
        ])
        ->assertHasErrors();
});

/**
 * One payment counts towards what was collected, on a sent invoice; the other
 * three are on documents that do not. All four invoices are a year old, so only
 * their payments fall in this month.
 */
function organizationWithPaymentsThatDoNotCount(): Organization
{
    $organization = createOrganizationWithLocation();

    $paid = function (array $attributes, int $amount) use ($organization): Invoice {
        $invoice = createInvoiceWithItems(
            ['status' => 'sent', 'issued_at' => now()->subYear(), ...$attributes],
            null,
            $organization,
        );
        Payment::factory()->forInvoice($invoice)->create([
            'amount' => $amount,
            'tds_amount' => intdiv($amount, 10),
            'payment_date' => now(),
        ]);

        return $invoice;
    };

    $paid([], 1000);
    $paid(['status' => 'void'], 2000);
    $paid(['type' => 'estimate'], 4000);
    $paid([], 8000)->delete();

    return $organization;
}

test('revenue-summary does not count a draft as invoiced', function () {
    $organization = createOrganizationWithLocation();

    foreach (['sent' => 10000, 'draft' => 90000] as $status => $total) {
        createInvoiceWithItems([
            'status' => $status, 'issued_at' => now(), 'total' => $total, 'amount_paid' => 0,
        ], null, $organization);
    }

    InvoicingServer::actingAs($organization->owner)
        ->tool(RevenueSummaryTool::class, ['period' => 'this_month'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('by_currency.0.invoiced_cents', 10000)
            ->where('by_currency.0.invoiced_document_count', 1)
            ->where('by_currency.0.outstanding_on_period_invoices_cents', 10000)
            ->etc());
});

test('revenue-summary does not count payments on voided or deleted documents as collected', function () {
    $organization = organizationWithPaymentsThatDoNotCount();

    InvoicingServer::actingAs($organization->owner)
        ->tool(RevenueSummaryTool::class, ['period' => 'this_month'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('by_currency.0.collected_cents', 1000)
            ->where('by_currency.0.collected_payment_count', 1)
            ->where('by_currency.0.tds_withheld_cents', 100)
            ->etc());
});

test('revenue-summary counts what the dashboard counts', function () {
    $organization = organizationWithPaymentsThatDoNotCount();
    createInvoiceWithItems(['status' => 'sent', 'issued_at' => now(), 'total' => 30000], null, $organization);
    createInvoiceWithItems(['status' => 'draft', 'issued_at' => now(), 'total' => 70000], null, $organization);

    $figures = app(DashboardFigures::class);
    $dashboard = $figures->stats($figures->range('this_month'), $organization);

    InvoicingServer::actingAs($organization->owner)
        ->tool(RevenueSummaryTool::class, ['period' => 'this_month'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('by_currency.0.invoiced_cents', $dashboard['total_revenue'])
            ->where('by_currency.0.invoiced_document_count', $dashboard['invoice_count'])
            // The dashboard's Collected includes TDS; the tool states it apart.
            ->where('by_currency.0.collected_cents', $dashboard['total_collected'] - 100)
            ->where('by_currency.0.tds_withheld_cents', 100)
            ->where('by_currency.0.collected_payment_count', $dashboard['payment_count'])
            ->etc());
});

test('revenue-summary stays inside the organization over the local stdio server', function () {
    $mine = organizationWithPaymentsThatDoNotCount();
    organizationWithPaymentsThatDoNotCount();

    config()->set('mcp.local_user_email', $mine->owner->email);
    expect(auth()->check())->toBeFalse();

    InvoicingServer::tool(RevenueSummaryTool::class, ['period' => 'this_month'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('organization', $mine->name)
            ->where('by_currency.0.collected_cents', 1000)
            ->where('by_currency.0.collected_payment_count', 1)
            ->etc());
});
