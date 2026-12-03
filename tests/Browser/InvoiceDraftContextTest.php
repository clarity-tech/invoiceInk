<?php

use App\Ai\Agents\InvoiceDrafter;
use App\Models\Invoice;
use App\Models\User;

/*
 * User story: as a business owner billing a regular client, I want to draft
 * this month's invoice from last month's by saying only what changed, so that
 * I don't retype the customer, the lines and the rates every time.
 *
 * Acceptance:
 * - In Draft with AI I can pick a customer, then one of their past documents
 *   to start from, and describe the change ("same as last month but 25 hours").
 * - The draft is for that customer, with their recipients, and a line whose
 *   rate the message doesn't give reuses the past rate, with a warning that
 *   names the invoice it came from.
 * - "Draft next with AI" on a document's page opens the dialog with its
 *   customer and the document already chosen; on a customer's page, with the
 *   customer chosen.
 * - Nothing is saved until I save the invoice.
 *
 * The AI is faked; the reused rate still comes from the database.
 */

beforeEach(function () {
    config(['ai.providers.anthropic.key' => 'test-key']);

    $this->user = User::factory()->withPersonalTeam()->create(['email' => 'ai-context@example.test']);
    $this->organization = createOrganizationWithLocation(['setup_completed_at' => now(), 'ai_drafting_enabled' => true], [], $this->user);
    $this->customer = createCustomerWithLocation([
        'name' => 'Northwind Traders Pvt Ltd',
        'emails' => [['name' => 'Accounts', 'email' => 'accounts@northwind.test']],
    ], [], $this->organization);
    createCustomerWithLocation(['name' => 'Globex Corporation'], [], $this->organization);
    $this->invoice = createInvoiceWithItems([
        'invoice_number' => 'INV-26012',
        'issued_at' => now()->subMonth(),
        'subject' => 'Development',
    ], [
        ['description' => 'Web application development', 'sac_code' => '998314', 'quantity' => 40, 'unit_price' => 200000, 'tax_rate' => 1800],
    ], $this->organization, $this->customer);

    // "Same as last month, but 25 hours": the AI points at the line, and
    // leaves the price to be read from it.
    InvoiceDrafter::fake([[
        'customer' => ['name' => null, 'tax_number' => null, 'email' => null],
        'subject' => 'Development',
        'order_number' => null,
        'due_date' => null,
        'payment_terms_days' => null,
        'currency' => null,
        'items' => [['description' => 'Web application development', 'sac_code' => null, 'quantity' => 25, 'unit_price' => '0', 'tax_rate_percent' => null, 'reference_line' => 'R1']],
        'stated_total' => null,
    ]]);

    $this->actingAs($this->user);
});

it('drafts for a customer and a document picked in the dialog', function () {
    $this->visit('/invoices')
        ->click('[aria-label="More ways to create"]')
        ->click('Draft with AI')
        ->waitForText('Draft from a document')
        ->assertSee('Customer (optional)')
        ->select('#draft-customer', (string) $this->customer->id)
        ->waitForText("AI sees this customer's recent documents")
        ->select('#draft-template', (string) $this->invoice->id)
        ->waitForText('AI starts from INV-26012 and changes only what you describe.')
        ->fill('#draft-text', 'Same as last month but 25 hours.')
        ->screenshot(fullPage: false, filename: 'ai-draft-context-dialog-picker')
        ->click('[role="dialog"] button:has-text("Draft invoice")')
        ->waitForText('Drafted from pasted text')
        ->assertSee('Rate ₹2,000.00 for "Web application development" taken from INV-26012; check it.')
        ->assertSee('accounts@northwind.test')
        ->screenshot(fullPage: true, filename: 'ai-draft-context-draft-result')
        ->assertNoJavaScriptErrors();

    expect(Invoice::count())->toBe(1);
});

it("opens the dialog from a document's page with its customer and the document chosen", function () {
    $this->visit("/invoices/{$this->invoice->id}")
        ->click('Draft next with AI')
        ->waitForText('Draft from a document')
        ->assertSelected('#draft-customer', $this->customer->id)
        ->assertSelected('#draft-template', $this->invoice->id)
        ->assertSee('AI starts from INV-26012 and changes only what you describe.')
        ->screenshot(fullPage: false, filename: 'ai-draft-context-draft-next-shortcut')
        ->fill('#draft-text', 'Same again, 25 hours this time.')
        ->click('[role="dialog"] button:has-text("Draft invoice")')
        ->waitForText('Drafted from pasted text')
        ->assertPathIs('/invoices/create')
        ->assertSee('taken from INV-26012')
        ->assertNoJavaScriptErrors();
});

it("opens the dialog from a customer's page with the customer chosen", function () {
    $this->visit("/customers/{$this->customer->id}")
        ->assertSee('Draft with AI')
        ->screenshot(fullPage: false, filename: 'ai-draft-context-customer-page')
        ->click('Draft with AI')
        ->waitForText('Draft from a document')
        ->assertSelected('#draft-customer', $this->customer->id)
        ->assertSelected('#draft-template', 'Nothing, just their history')
        ->assertNoJavaScriptErrors();
});
