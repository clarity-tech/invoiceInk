<?php

use App\Enums\InvoiceStatus;
use App\Mail\Templates\TemplateVariableResolver;
use App\Mcp\Servers\InvoicingServer;
use App\Mcp\Tools\ListInvoicesTool;
use App\Mcp\Tools\OutstandingReportTool;
use App\Models\Invoice;
use Illuminate\Testing\Fluent\AssertableJson;

/**
 * On its due date a document is due, not overdue, on every surface that
 * reports it, and from the next day it is one day late.
 *
 * `due_at` holds midnight UTC of the due date, so comparing it with the
 * current instant made a document overdue from 00:00 UTC -- 05:30 in India --
 * on the day it fell due. Every test here runs at 02:00 UTC, inside that
 * window, where the old rule and the new one disagree.
 */
beforeEach(function () {
    $this->travelTo('2026-12-04 02:00:00');

    $this->organization = createOrganizationWithLocation();
    $this->customer = createCustomerWithLocation([], [], $this->organization);
});

function sentInvoiceDueOn(string $dueAt, array $attributes = []): Invoice
{
    return createInvoiceWithItems(array_merge([
        'status' => InvoiceStatus::SENT,
        'issued_at' => '2026-11-04',
        'due_at' => $dueAt,
    ], $attributes), null, test()->organization, test()->customer);
}

it('tells the list a document is due today rather than overdue', function () {
    $today = sentInvoiceDueOn('2026-12-04');
    $yesterday = sentInvoiceDueOn('2026-12-03');
    $paid = sentInvoiceDueOn('2026-12-04', ['status' => InvoiceStatus::PAID, 'amount_paid' => 11800]);

    $rows = collect($this->actingAs($this->organization->owner)
        ->get('/invoices')
        ->assertOk()
        ->inertiaProps('invoices.data'))
        ->keyBy('id');

    expect($rows[$today->id])->toMatchArray(['is_overdue' => false, 'days_overdue' => null, 'is_due_today' => true])
        ->and($rows[$yesterday->id])->toMatchArray(['is_overdue' => true, 'days_overdue' => 1, 'is_due_today' => false])
        ->and($rows[$paid->id])->toMatchArray(['is_overdue' => false, 'days_overdue' => null, 'is_due_today' => false]);
});

it('tells the document page it is due today rather than overdue', function () {
    $invoice = sentInvoiceDueOn('2026-12-04');

    $this->actingAs($this->organization->owner)
        ->get("/invoices/{$invoice->id}")
        ->assertInertia(fn ($page) => $page
            ->where('invoice.is_overdue', false)
            ->where('invoice.days_overdue', null)
            ->where('invoice.is_due_today', true)
            ->etc());
});

it('leaves a document due today out of the dashboard overdue figures', function () {
    sentInvoiceDueOn('2026-12-04', ['invoice_number' => 'DUE-TODAY-1']);
    sentInvoiceDueOn('2026-12-03', ['invoice_number' => 'DUE-YESTERDAY-1']);

    $this->actingAs($this->organization->owner)
        ->get('/dashboard')
        ->assertInertia(fn ($page) => $page
            ->where('stats.overdue_count', 1)
            ->has('overdueInvoices', 1)
            ->where('overdueInvoices.0.invoice_number', 'DUE-YESTERDAY-1')
            ->etc());
});

it('offers an ordinary reminder on the due date and an overdue notice the day after', function () {
    $today = sentInvoiceDueOn('2026-12-04');
    $yesterday = sentInvoiceDueOn('2026-12-03');

    $this->actingAs($this->organization->owner);

    $this->get("/invoices/{$today->id}/edit")
        ->assertInertia(fn ($page) => $page->where('reminder.template_type', 'invoice_reminder')->etc());

    $this->get("/invoices/{$yesterday->id}/edit")
        ->assertInertia(fn ($page) => $page->where('reminder.template_type', 'invoice_overdue')->etc());
});

it('marks a document due today in the customer reminder list without calling it overdue', function () {
    $today = sentInvoiceDueOn('2026-12-04');
    $yesterday = sentInvoiceDueOn('2026-12-03');

    $this->actingAs($this->organization->owner)
        ->get("/customers/{$this->customer->id}")
        ->assertInertia(fn ($page) => $page
            // Oldest due first.
            ->where('reminder.invoices.0.id', $yesterday->id)
            ->where('reminder.invoices.0.days_overdue', 1)
            ->where('reminder.invoices.0.is_due_today', false)
            ->where('reminder.invoices.1.id', $today->id)
            ->where('reminder.invoices.1.days_overdue', null)
            ->where('reminder.invoices.1.is_due_today', true)
            ->etc());
});

it('fills days_overdue in an email with the count the app shows', function (string $dueAt, string $days) {
    expect(TemplateVariableResolver::resolve(sentInvoiceDueOn($dueAt))['{{days_overdue}}'])->toBe($days);
})->with([
    'due today' => ['2026-12-04', '0'],
    'due yesterday' => ['2026-12-03', '1'],
    'due a week ago' => ['2026-11-27', '7'],
]);

it('keeps a document due today out of the AI overdue filter and flag', function () {
    sentInvoiceDueOn('2026-12-04', ['invoice_number' => 'MCP-DUE-TODAY']);
    sentInvoiceDueOn('2026-12-03', ['invoice_number' => 'MCP-DUE-YESTERDAY']);

    InvoicingServer::actingAs($this->organization->owner)
        ->tool(ListInvoicesTool::class, ['overdue' => true])
        ->assertOk()
        ->assertSee('MCP-DUE-YESTERDAY')
        ->assertDontSee('MCP-DUE-TODAY');

    InvoicingServer::actingAs($this->organization->owner)
        ->tool(ListInvoicesTool::class, ['sort' => 'oldest'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('invoices', fn ($invoices) => collect($invoices)
                ->pluck('is_overdue', 'invoice_number')
                ->all() === ['MCP-DUE-TODAY' => false, 'MCP-DUE-YESTERDAY' => true])
            ->etc());
});

it('ages a document due today as not yet due in the outstanding report', function () {
    sentInvoiceDueOn('2026-12-04', ['total' => 10000]);
    sentInvoiceDueOn('2026-12-03', ['total' => 20000]);

    InvoicingServer::actingAs($this->organization->owner)
        ->tool(OutstandingReportTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('by_currency.0.buckets.0.key', 'not_yet_due')
            ->where('by_currency.0.buckets.0.balance_cents', 10000)
            ->where('by_currency.0.buckets.1.key', 'overdue_1_30')
            ->where('by_currency.0.buckets.1.balance_cents', 20000)
            ->etc());
});
