<?php

use App\Models\User;

/**
 * Typing in the list's search box filters the rows from the server, across
 * pages, without a submit and without losing the box's focus.
 */
it('filters the list as the user types, by name and by amount', function () {
    $user = User::factory()->withPersonalTeam()->create(['email' => 'list-search@example.test']);
    $organization = createOrganizationWithLocation(['currency' => 'INR'], [], $user);

    $northwind = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $organization);
    $lakeside = createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $organization);

    // More than one page of Lakeside documents at ten a page, so a match on
    // page one only would not be enough.
    foreach (range(1, 12) as $n) {
        createInvoiceWithItems([
            'invoice_number' => sprintf('LC-%03d', $n),
            'status' => 'sent',
            'issued_at' => now()->subDays($n),
            'total' => 250000 + $n,
        ], null, $organization, $lakeside);
    }

    $northwindInvoice = createInvoiceWithItems([
        'invoice_number' => 'NW-001',
        'status' => 'sent',
        'issued_at' => now()->subDays(40),
        'subtotal' => 10000000,
        'tax' => 1800000,
        'total' => 11800000,
    ], null, $organization, $northwind);

    // The oldest, so the unsearched list leaves it on page two.
    $northwindInvoice->forceFill(['created_at' => now()->subMonths(2)])->saveQuietly();

    $this->actingAs($user);

    // Ten a page, so the Northwind invoice starts out on page two.
    $page = visit('/invoices?per_page=10')
        ->assertSee('Lakeside Clinic')
        ->assertDontSee('Northwind Traders');

    $page->type('#invoice-search', '1,18,000')
        ->waitForText('Northwind Traders')
        ->assertDontSee('Lakeside Clinic')
        ->assertQueryStringHas('search', '1,18,000')
        ->assertQueryStringHas('per_page', '10')
        ->assertValue('#invoice-search', '1,18,000');

    $page->clear('#invoice-search')
        ->type('#invoice-search', 'lakeside')
        ->waitForText('Lakeside Clinic')
        ->assertDontSee('Northwind Traders')
        ->assertQueryStringHas('search', 'lakeside');

    $page->clear('#invoice-search')
        ->type('#invoice-search', 'Zephyr')
        ->waitForText('No documents match')
        ->click('Clear search')
        ->waitForText('Lakeside Clinic')
        ->assertQueryStringMissing('search')
        ->assertQueryStringHas('per_page', '10')
        ->assertNoJavaScriptErrors();
});
