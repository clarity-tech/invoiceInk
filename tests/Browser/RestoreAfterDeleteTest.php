<?php

use App\Models\Customer;
use App\Models\User;

/**
 * Deleting a document or a customer moves it to Trash, and the message that
 * says so carries a Restore button. Before it, the only way back was a visit
 * to Trash.
 */

/** How many list rows mention the given text, as a script for assertScript. */
function rowsMentioning(string $text): string
{
    return 'function () {
        return Array.from(document.querySelectorAll("tbody tr"))
            .filter((row) => (row.textContent || "").includes('.json_encode($text).'))
            .length;
    }';
}

it('restores an invoice from the message its delete leaves', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'restore-invoice@example.test',
    ]);

    $organization = createOrganizationWithLocation([], [], $user);
    $customer = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $organization);
    $invoice = createInvoiceWithItems(['invoice_number' => 'INV-26014'], null, $organization, $customer);

    $this->actingAs($user);

    $page = visit("/invoices/{$invoice->id}");

    $page->click('button[aria-label="Delete invoice INV-26014"]')
        ->waitForText('moves to Trash')
        ->click('[role=dialog] button:has-text("Delete")')
        ->waitForText('Invoice INV-26014 moved to Trash.')
        ->assertPathIs('/invoices')
        ->assertScript(rowsMentioning('INV-26014'), 0)
        ->click('[role=status] button:has-text("Restore")')
        ->waitForText('Invoice restored successfully.')
        ->assertPathIs('/invoices')
        ->assertScript(rowsMentioning('INV-26014'), 1)
        ->assertNoJavascriptErrors();

    expect($invoice->fresh()->trashed())->toBeFalse();

    visit('/invoices/trash')
        ->assertSee('Trash')
        ->assertDontSee('INV-26014');
});

it('brings a customer row back after the list removed it optimistically', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'restore-customer@example.test',
    ]);

    $organization = createOrganizationWithLocation([], [], $user);

    // Eleven customers make the list paginate, so the server's own total is
    // on screen: the optimistic delete only guesses at it.
    Customer::factory()->count(10)->create(['organization_id' => $organization->id]);
    $customer = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $organization);
    $customer->forceFill(['created_at' => now()->addMinute()])->save();

    $this->actingAs($user);

    $page = visit('/customers')->waitForText('Northwind Traders');

    $page->assertSee('(11 total)')
        ->click('[aria-label="More actions for Northwind Traders"]')
        ->click('[role=menuitem]:has-text("Move to trash")')
        ->waitForText('Northwind Traders moves to Trash')
        ->click('[role=dialog] button:has-text("Move to trash")')
        ->waitForText('Northwind Traders moved to Trash.')
        ->assertScript(rowsMentioning('Northwind Traders'), 0)
        // Ten left fit on one page, so the pager is gone.
        ->assertDontSee('total)')
        ->click('[role=status] button:has-text("Restore")')
        ->waitForText('Customer restored successfully!')
        ->assertPathIs('/customers')
        ->assertScript(rowsMentioning('Northwind Traders'), 1)
        ->assertSee('(11 total)')
        ->assertNoJavascriptErrors();

    expect($customer->fresh()->trashed())->toBeFalse();
});
