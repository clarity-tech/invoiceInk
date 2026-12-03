<?php

use App\Models\User;

/**
 * Waits for the list to show exactly these documents, then checks it does.
 * Every filter is a client-side visit, so the rows change some time after the
 * click; polling the table avoids a fixed sleep.
 *
 * @param  list<string>  $expected
 */
function assertFilteredListShows($page, array $expected): void
{
    sort($expected);

    $numbers = $page->script(sprintf(<<<'JS'
        new Promise(function (resolve) {
            const expected = JSON.stringify(%s);
            const started = Date.now();
            (function check() {
                const numbers = Array.from(document.querySelectorAll('tbody tr td:first-child a'))
                    .map(function (link) { return link.textContent.trim(); })
                    .sort();
                if (JSON.stringify(numbers) === expected || Date.now() - started > 4000) {
                    resolve(numbers);
                } else {
                    setTimeout(check, 50);
                }
            })();
        })
        JS, json_encode($expected)));

    expect($numbers)->toBe($expected);
}

it('narrows the list by customer, overdue, currency and dates, and clears back', function () {
    $user = User::factory()->withPersonalTeam()->create(['email' => 'list-filters@example.test']);
    $organization = createOrganizationWithLocation(['currency' => 'INR'], [], $user);

    $northwind = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $organization);
    $lakeside = createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $organization);

    $document = fn (string $number, $customer, array $attributes) => createInvoiceWithItems(
        array_merge(['invoice_number' => $number, 'status' => 'sent'], $attributes),
        null,
        $organization,
        $customer,
    );

    $document('NW-001', $northwind, ['currency' => 'INR', 'issued_at' => now()->subDays(5), 'due_at' => now()->addDays(25)]);
    $document('NW-002', $northwind, ['currency' => 'AED', 'issued_at' => now()->subDays(10), 'due_at' => now()->subDays(3)]);
    $document('LC-001', $lakeside, ['currency' => 'INR', 'issued_at' => now()->subDays(20), 'due_at' => now()->subDays(5)]);
    $document('LC-002', $lakeside, ['currency' => 'INR', 'status' => 'paid', 'amount_paid' => 11800, 'issued_at' => now()->subDays(60), 'due_at' => now()->subDays(45)]);
    $document('LC-003', $lakeside, ['currency' => 'AED', 'issued_at' => now()->subDays(2), 'due_at' => now()->subDay()]);

    $this->actingAs($user);

    // A page size chosen first rides along with every filter.
    $page = visit('/invoices?per_page=10');
    assertFilteredListShows($page, ['LC-001', 'LC-002', 'LC-003', 'NW-001', 'NW-002']);

    // Customer, from the search box.
    $page->type('#customer-filter', 'lake')
        ->click('#customer-filter-option-0');
    assertFilteredListShows($page, ['LC-001', 'LC-002', 'LC-003']);
    $page->assertQueryStringHas('customer', (string) $lakeside->id)
        ->assertQueryStringHas('per_page', '10')
        ->assertValue('#customer-filter', 'Lakeside Clinic');

    // Overdue, on top of it.
    $page->click('#overdue-filter');
    assertFilteredListShows($page, ['LC-001', 'LC-003']);
    $page->assertQueryStringHas('overdue', '1')
        ->assertAttribute('#overdue-filter', 'aria-pressed', 'true');

    // Currency, offered because there are two.
    $page->select('#currency-filter', 'AED');
    assertFilteredListShows($page, ['LC-003']);
    $page->assertQueryStringHas('currency', 'AED');

    $page->click('Clear filters');
    assertFilteredListShows($page, ['LC-001', 'LC-002', 'LC-003', 'NW-001', 'NW-002']);
    $page->assertQueryStringMissing('customer')
        ->assertQueryStringMissing('overdue')
        ->assertQueryStringMissing('currency')
        ->assertQueryStringHas('per_page', '10');

    // A custom range: the last 30 days leaves out the paid one from 60 days ago.
    $page->select('#period-filter', 'custom')
        ->fill('#period-from', now()->subDays(30)->toDateString());
    assertFilteredListShows($page, ['LC-001', 'LC-003', 'NW-001', 'NW-002']);
    $page->assertQueryStringHas('period', 'custom')
        ->assertQueryStringHas('from', now()->subDays(30)->toDateString())
        ->assertNoJavaScriptErrors();
});
