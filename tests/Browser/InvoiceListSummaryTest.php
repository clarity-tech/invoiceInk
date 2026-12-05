<?php

use App\Models\User;

/**
 * Waits for the list to show exactly these documents, then checks it does.
 *
 * @param  list<string>  $expected
 */
function assertSummaryListShows($page, array $expected): void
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

it('opens the list on the invoices a summary figure adds up', function () {
    $user = User::factory()->withPersonalTeam()->create(['email' => 'list-summary@example.test']);
    $organization = createOrganizationWithLocation(['currency' => 'INR'], [], $user);
    $customer = createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $organization);

    $document = fn (string $number, array $attributes) => createInvoiceWithItems(
        array_merge(['invoice_number' => $number, 'status' => 'sent', 'issued_at' => now()->subDays(20)], $attributes),
        null,
        $organization,
        $customer,
    );

    $document('INV-LATE', ['currency' => 'INR', 'total' => 11800000, 'due_at' => now()->subDays(5)]);
    $document('INV-LATE-AED', ['currency' => 'AED', 'total' => 2625000, 'due_at' => now()->subDays(2)]);
    $document('INV-OPEN', ['currency' => 'INR', 'total' => 5900000, 'due_at' => now()->addDays(10)]);
    $document('INV-PAID', ['currency' => 'INR', 'status' => 'paid', 'amount_paid' => 11800, 'due_at' => now()->subDays(5)]);
    $document('EST-SENT', ['type' => 'estimate', 'currency' => 'INR', 'due_at' => now()->subDays(5)]);

    $this->actingAs($user);

    $page = visit('/invoices')->resize(1440, 900);

    $page->assertSeeIn('[data-figure="outstanding"]', '₹1,77,000.00')
        ->assertSeeIn('[data-figure="outstanding"]', 'AED 26,250.00')
        ->assertSeeIn('[data-figure="overdue"]', '₹1,18,000.00')
        ->assertSeeIn('[data-figure="paid"]', 'Nothing yet this month');

    $page->click('[data-figure="overdue"]');
    assertSummaryListShows($page, ['INV-LATE', 'INV-LATE-AED']);
    $page->assertQueryStringHas('type', 'invoice')
        ->assertQueryStringHas('overdue', '1')
        ->assertAttribute('[data-figure="overdue"]', 'aria-current', 'true')
        ->assertAttribute('#overdue-filter', 'aria-pressed', 'true');

    $page->click('[data-figure="outstanding"]');
    assertSummaryListShows($page, ['INV-LATE', 'INV-LATE-AED', 'INV-OPEN']);
    $page->assertQueryStringHas('outstanding', '1')
        ->assertQueryStringMissing('overdue')
        ->assertNoJavaScriptErrors();
});

it('fits the strip on a phone without scrolling sideways', function () {
    $user = User::factory()->withPersonalTeam()->create(['email' => 'list-summary-phone@example.test']);
    $organization = createOrganizationWithLocation(['currency' => 'INR'], [], $user);
    $customer = createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $organization);

    createInvoiceWithItems(['status' => 'sent', 'currency' => 'INR', 'total' => 1234567890, 'due_at' => now()->subDays(3)], null, $organization, $customer);
    createInvoiceWithItems(['status' => 'sent', 'currency' => 'AED', 'total' => 98765400, 'due_at' => now()->subDays(3)], null, $organization, $customer);

    $this->actingAs($user);

    $overflow = visit('/invoices')->resize(390, 844)
        ->assertVisible('[data-figure="outstanding"]')
        ->script('document.documentElement.scrollWidth - document.documentElement.clientWidth');

    expect($overflow)->toBeLessThanOrEqual(0);
});

it('leaves the strip out for an organization with no invoices', function () {
    $user = User::factory()->withPersonalTeam()->create(['email' => 'list-summary-empty@example.test']);
    createOrganizationWithLocation(['currency' => 'INR'], [], $user);

    $this->actingAs($user);

    visit('/invoices')
        ->assertSee('No documents yet')
        ->assertMissing('[data-figure="outstanding"]')
        ->assertNoJavaScriptErrors();
});
