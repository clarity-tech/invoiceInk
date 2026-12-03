<?php

use App\Models\User;

/**
 * Waits for the list to show these documents in this order, then checks it
 * does. Sorting is a client-side visit, so the rows change some time after
 * the click.
 *
 * @param  list<string>  $expected
 */
function assertSortedListShows($page, array $expected): void
{
    $numbers = $page->script(sprintf(<<<'JS'
        new Promise(function (resolve) {
            const expected = JSON.stringify(%s);
            const started = Date.now();
            (function check() {
                const numbers = Array.from(document.querySelectorAll('tbody tr td:first-child a'))
                    .map(function (link) { return link.textContent.trim(); });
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

it('sorts by a column header from the mouse and the keyboard', function () {
    $user = User::factory()->withPersonalTeam()->create(['email' => 'list-sort@example.test']);
    $organization = createOrganizationWithLocation(['currency' => 'INR'], [], $user);
    $customer = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $organization);

    foreach ([
        ['INV-003', 5000000, now()->subDays(1), now()->addDays(20)],
        ['INV-001', 20000000, now()->subDays(9), now()->addDays(5)],
        ['INV-002', 1200000, now()->subDays(4), now()->addDays(40)],
    ] as [$number, $total, $issuedAt, $dueAt]) {
        createInvoiceWithItems([
            'invoice_number' => $number,
            'status' => 'sent',
            'total' => $total,
            'issued_at' => $issuedAt,
            'due_at' => $dueAt,
        ], null, $organization, $customer);
    }

    $this->actingAs($user);

    $page = visit('/invoices')->resize(1440, 900);

    // A first click puts the biggest total first.
    $page->click('thead th:nth-child(3) button');
    assertSortedListShows($page, ['INV-001', 'INV-003', 'INV-002']);
    $page->assertAttribute('thead th:nth-child(3)', 'aria-sort', 'descending')
        ->assertQueryStringHas('sort', 'total')
        ->assertQueryStringHas('direction', 'desc');

    // Enter on the focused header button reverses it.
    $page->keys('thead th:nth-child(3) button', 'Enter');
    assertSortedListShows($page, ['INV-002', 'INV-003', 'INV-001']);
    $page->assertAttribute('thead th:nth-child(3)', 'aria-sort', 'ascending');

    // Due date, from the second button in the Date header.
    $page->click('thead th:nth-child(5) button >> nth=1');
    assertSortedListShows($page, ['INV-001', 'INV-003', 'INV-002']);
    $page->assertAttribute('thead th:nth-child(5)', 'aria-sort', 'ascending')
        ->assertAttributeMissing('thead th:nth-child(3)', 'aria-sort')
        ->assertQueryStringHas('sort', 'due')
        ->assertNoJavaScriptErrors();
});

it('sorts from a select on a phone, where the headers are hidden', function () {
    $user = User::factory()->withPersonalTeam()->create(['email' => 'list-sort-phone@example.test']);
    $organization = createOrganizationWithLocation(['currency' => 'INR'], [], $user);
    $customer = createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $organization);

    foreach ([['INV-002', now()->subDays(4)], ['INV-001', now()->subDays(9)], ['INV-003', now()->subDay()]] as [$number, $issuedAt]) {
        createInvoiceWithItems(['invoice_number' => $number, 'status' => 'sent', 'issued_at' => $issuedAt], null, $organization, $customer);
    }

    $this->actingAs($user);

    $page = visit('/invoices')->resize(390, 844)
        ->assertVisible('#sort-order')
        ->select('#sort-order', 'issued:asc');

    assertSortedListShows($page, ['INV-001', 'INV-002', 'INV-003']);
    $page->assertQueryStringHas('sort', 'issued')
        ->assertNoJavaScriptErrors();
});
