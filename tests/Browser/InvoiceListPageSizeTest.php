<?php

use App\Models\User;

/**
 * The list shows 25 documents a page, with a picker for 10, 25 or 50 that
 * lives in the query string, and its rows are tighter than they were.
 */
function seedPageSizeFixture(): User
{
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'invoice-list-page-size@example.test',
    ]);

    $organization = createOrganizationWithLocation([
        'currency' => 'INR',
        'setup_completed_at' => now(),
    ], [], $user);

    $customer = createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $organization);

    for ($i = 1; $i <= 30; $i++) {
        createInvoiceWithItems([
            'invoice_number' => sprintf($i <= 22 ? 'CT-INV-%03d' : 'CT-EST-%03d', $i),
            'type' => $i <= 22 ? 'invoice' : 'estimate',
            'subject' => 'Monthly support',
            'issued_at' => now()->subDays($i),
            'due_at' => now()->addDays(30 - $i),
        ], null, $organization, $customer);
    }

    return $user;
}

it('pages 25 at a time and keeps a chosen page size in the URL', function () {
    $this->actingAs(seedPageSizeFixture());

    $page = visit('/invoices')->resize(1440, 900);

    $page->assertSee('Showing page 1 of 2 (30 total)')
        ->assertScript("document.querySelectorAll('tbody tr').length", 25)
        ->assertQueryStringMissing('per_page')
        ->assertNoJavaScriptErrors();

    $page->select('#per-page', '10')
        ->waitForText('Showing page 1 of 3 (30 total)')
        ->assertQueryStringHas('per_page', '10')
        ->assertScript("document.querySelectorAll('tbody tr').length", 10);

    // The paginator's links carry it...
    $page->click('a[aria-label="Go to page 2"]')
        ->waitForText('Showing page 2 of 3')
        ->assertQueryStringHas('per_page', '10')
        ->assertQueryStringHas('page', '2')
        ->assertScript("document.querySelectorAll('tbody tr').length", 10);

    // ...and so does a filter, which starts again from the first page.
    $page->click('[role="group"] button:has-text("Invoices")')
        ->waitForText('Showing page 1 of 3 (22 total)')
        ->assertQueryStringHas('per_page', '10')
        ->assertQueryStringHas('type', 'invoice')
        ->assertQueryStringMissing('page')
        ->assertValue('#per-page', '10');

    // Back to the default, which leaves the URL clean.
    $page->select('#per-page', '25')
        ->waitForText('Showing page 1 of 1 (22 total)')
        ->assertQueryStringMissing('per_page')
        ->assertScript("document.querySelectorAll('tbody tr').length", 22)
        ->assertNoJavaScriptErrors();
});

it('tightens desktop rows and leaves the phone card as it was', function () {
    $this->actingAs(seedPageSizeFixture());

    $page = visit('/invoices');

    $measure = <<<'JS'
    function () {
        const rows = Array.from(document.querySelectorAll('tbody tr'));
        const first = rows[0];

        return {
            tallest: Math.max(...rows.map(r => r.getBoundingClientRect().height)),
            rowPadding: getComputedStyle(first).paddingTop,
            cellPadding: getComputedStyle(first.querySelector('td')).paddingTop,
        };
    }
    JS;

    // The number with its type badge underneath is the tallest cell. With the
    // cells' own py-4 a row was about 85px tall; it is about 73px now.
    $desktop = $page->resize(1440, 900)->script($measure);
    expect($desktop['tallest'])->toBeLessThanOrEqual(76)
        ->and($desktop['cellPadding'])->toBe('10px');

    // The card is padded by the row, not the cells, exactly as before.
    $phone = $page->resize(390, 844)->script($measure);
    expect($phone['rowPadding'])->toBe('12px')
        ->and($phone['cellPadding'])->toBe('0px');
});
