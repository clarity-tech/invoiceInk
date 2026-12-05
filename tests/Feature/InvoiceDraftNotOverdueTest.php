<?php

use App\Enums\EmailTemplateType;
use App\Enums\InvoiceStatus;
use App\Mail\Templates\EmailTemplateService;
use App\Mail\Templates\TemplateVariableResolver;
use App\Mcp\Servers\InvoicingServer;
use App\Mcp\Tools\ListInvoicesTool;
use App\Mcp\Tools\OutstandingReportTool;
use App\Models\Invoice;
use Illuminate\Testing\Fluent\AssertableJson;

/**
 * A draft has not gone to the customer, so it cannot be late, however long
 * ago its due date passed. It becomes overdue the moment it is sent, like any
 * other invoice. The rule is written twice (Invoice::scopeOverdue() and
 * isOverdue()); every surface below reads one or the other.
 */
beforeEach(function () {
    $this->travelTo('2026-12-04 10:00:00');

    $this->organization = createOrganizationWithLocation();
    $this->customer = createCustomerWithLocation([], [], $this->organization);
});

function draftDueOn(string $dueAt, array $attributes = []): Invoice
{
    return createInvoiceWithItems(array_merge([
        'status' => InvoiceStatus::DRAFT,
        'issued_at' => '2026-10-01',
        'due_at' => $dueAt,
    ], $attributes), null, test()->organization, test()->customer);
}

it('is neither overdue nor due today while it is a draft', function () {
    $pastDue = draftDueOn('2026-11-20');
    $dueToday = draftDueOn('2026-12-04');

    expect($pastDue->isOverdue())->toBeFalse()
        ->and($pastDue->daysOverdue())->toBeNull()
        ->and($dueToday->isDueToday())->toBeFalse()
        ->and(Invoice::invoices()->overdue()->pluck('id')->all())->toBe([]);
});

it('becomes overdue once it is sent', function () {
    $invoice = draftDueOn('2026-11-20');

    $invoice->update(['status' => InvoiceStatus::SENT]);

    expect($invoice->isOverdue())->toBeTrue()
        ->and($invoice->daysOverdue())->toBe(14)
        ->and(Invoice::invoices()->overdue()->pluck('id')->all())->toBe([$invoice->id]);
});

it('stays out of the dashboard overdue figures until it is sent', function () {
    $draft = draftDueOn('2026-11-20', ['invoice_number' => 'DRAFT-LATE-1']);
    createInvoiceWithItems([
        'invoice_number' => 'SENT-LATE-1',
        'status' => InvoiceStatus::SENT,
        'issued_at' => '2026-10-01',
        'due_at' => '2026-11-25',
    ], null, $this->organization, $this->customer);

    $this->actingAs($this->organization->owner)
        ->get('/dashboard')
        ->assertInertia(fn ($page) => $page
            ->where('stats.overdue_count', 1)
            ->has('overdueInvoices', 1)
            ->where('overdueInvoices.0.invoice_number', 'SENT-LATE-1')
            ->etc());

    $draft->update(['status' => InvoiceStatus::SENT]);

    $this->get('/dashboard')
        ->assertInertia(fn ($page) => $page
            ->where('stats.overdue_count', 2)
            ->where('overdueInvoices.0.invoice_number', 'DRAFT-LATE-1')
            ->etc());
});

it('is not labelled overdue in the list, or offered a reminder, until it is sent', function () {
    $pastDue = draftDueOn('2026-11-20');
    $dueToday = draftDueOn('2026-12-04');

    $rows = fn () => collect($this->actingAs($this->organization->owner)
        ->get('/invoices')
        ->assertOk()
        ->inertiaProps('invoices.data'))
        ->keyBy('id');

    expect($rows()[$pastDue->id])->toMatchArray(['is_overdue' => false, 'days_overdue' => null, 'is_due_today' => false, 'can_remind' => false])
        ->and($rows()[$dueToday->id])->toMatchArray(['is_overdue' => false, 'days_overdue' => null, 'is_due_today' => false, 'can_remind' => false]);

    $pastDue->update(['status' => InvoiceStatus::SENT]);
    $dueToday->update(['status' => InvoiceStatus::SENT]);

    expect($rows()[$pastDue->id])->toMatchArray(['is_overdue' => true, 'days_overdue' => 14, 'is_due_today' => false, 'can_remind' => true])
        ->and($rows()[$dueToday->id])->toMatchArray(['is_overdue' => false, 'days_overdue' => null, 'is_due_today' => true, 'can_remind' => true]);
});

it('is not reported overdue on its own page', function () {
    $draft = draftDueOn('2026-11-20');

    $this->actingAs($this->organization->owner)
        ->get("/invoices/{$draft->id}")
        ->assertInertia(fn ($page) => $page
            ->where('invoice.is_overdue', false)
            ->where('invoice.days_overdue', null)
            ->where('invoice.can_remind', false)
            ->etc());
});

it('is kept out of the AI overdue filter and flag', function () {
    draftDueOn('2026-11-20', ['invoice_number' => 'MCP-DRAFT-LATE']);
    createInvoiceWithItems([
        'invoice_number' => 'MCP-SENT-LATE',
        'status' => InvoiceStatus::SENT,
        'issued_at' => '2026-10-01',
        'due_at' => '2026-11-20',
    ], null, $this->organization, $this->customer);

    InvoicingServer::actingAs($this->organization->owner)
        ->tool(ListInvoicesTool::class, ['overdue' => true])
        ->assertOk()
        ->assertSee('MCP-SENT-LATE')
        ->assertDontSee('MCP-DRAFT-LATE');

    InvoicingServer::actingAs($this->organization->owner)
        ->tool(ListInvoicesTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('invoices', fn ($invoices) => collect($invoices)
                ->pluck('is_overdue', 'invoice_number')
                ->sortKeys()
                ->all() === ['MCP-DRAFT-LATE' => false, 'MCP-SENT-LATE' => true])
            ->etc());
});

// The report is accounts receivable: what customers owe. A draft was never
// billed, so it is not owed yet, overdue or otherwise.
it('is left out of the outstanding report', function () {
    draftDueOn('2026-11-20', ['total' => 10000]);
    createInvoiceWithItems([
        'status' => InvoiceStatus::SENT,
        'issued_at' => '2026-10-01',
        'due_at' => '2026-11-20',
        'total' => 20000,
    ], null, $this->organization, $this->customer);

    InvoicingServer::actingAs($this->organization->owner)
        ->tool(OutstandingReportTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('open_invoice_count', 1)
            ->where('by_currency.0.total_outstanding_cents', 20000)
            ->where('by_currency.0.buckets.1.key', 'overdue_1_30')
            ->where('by_currency.0.buckets.1.balance_cents', 20000)
            ->etc());
});

// The email that sends a draft is read as sent: picking the overdue template
// for a draft first sent late still says how late it is, in the same words a
// sent invoice gets.
it('counts as sent in the email that sends it', function () {
    $draft = draftDueOn('2026-11-20');
    $dayLate = draftDueOn('2026-12-03', ['invoice_number' => 'INV-DRAFT-1DAY']);

    $rendered = app(EmailTemplateService::class)->render($dayLate, EmailTemplateType::InvoiceOverdue);

    expect(TemplateVariableResolver::resolve($draft)['{{days_overdue}}'])->toBe('14')
        ->and($draft->status)->toBe(InvoiceStatus::DRAFT)
        ->and($draft->isOverdue())->toBeFalse()
        ->and($rendered['subject'])->toBe('Overdue: Invoice #INV-DRAFT-1DAY — 1 day past due')
        ->and($rendered['body'])->toContain('<strong>1 day overdue</strong>')
        ->not->toContain('1 days');
});
