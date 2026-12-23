<?php

use App\Enums\InvoiceStatus;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use App\ValueObjects\ContactCollection;

/**
 * The widest a row's "Owes" cell gets: crore-sized figures, overdue, in two
 * currencies.
 */
function owingALot(Customer $customer, Organization $organization): void
{
    foreach (['INR' => 123456789000, 'AED' => 987654300] as $currency => $total) {
        createInvoiceWithItems([
            'status' => InvoiceStatus::SENT,
            'currency' => $currency,
            'due_at' => today()->subDays(30),
            'subtotal' => $total,
            'tax' => 0,
            'total' => $total,
        ], [], $organization, $customer);
    }
}

/**
 * Visual snapshot + overflow regression guard for the customer list table.
 *
 * The customer table repeated the defect fixed for the invoice list in f6550132:
 * seven columns at `px-6`, three of them (`Name`, `Email`, `Location`) unbounded and
 * `whitespace-nowrap`, inside a `max-w-7xl` container. The Actions column was pushed
 * off the right edge — `overflow-x-auto` kept it in the DOM but scrolled out of view,
 * so the "Actions" header rendered as "AC" and Delete was clipped on every row.
 *
 * As with the invoice guard, the `scrollWidth <= clientWidth` assertion is the real
 * test. `assertSee` alone passes on the broken layout, because clipped content is
 * still present in the DOM.
 */
it('renders the customer list actions without clipping at desktop width', function () {
    $screenshotDir = base_path('tests/Browser/Screenshots/layout');
    if (! is_dir($screenshotDir)) {
        mkdir($screenshotDir, 0755, true);
    }

    $user = User::factory()->withPersonalTeam()->create([
        'name' => 'Maya Sharma',
        'email' => 'customer-list-layout@example.test',
    ]);

    $org = createOrganizationWithLocation([
        'name' => 'Clarity Technologies',
        'currency' => 'INR',
        'country_code' => 'IN',
        'setup_completed_at' => now(),
    ], [], $user);

    // Worst case: the longest name, a long email, a mobile (it gets a WhatsApp link
    // beside it, and the seeded demo data uses "-", which understates the width), a
    // long two-part location summary and a large balance.
    $riverbend = createCustomerWithLocation([
        'name' => 'Riverbend Institute of Medical Sciences Limited',
        'phone' => '+919812345678',
        'phone_country' => 'IN',
        'emails' => new ContactCollection([['name' => 'Accounts Payable', 'email' => 'accounts.payable@riverbend-hospitals.test']]),
    ], [
        'city' => 'Secunderabad',
        'state' => 'Telangana',
        'country' => 'IN',
    ], $org);
    owingALot($riverbend, $org);

    createCustomerWithLocation([
        'name' => 'BRIGHTCARE HEALTH INDIA PRIVATE LIMITED',
        'phone' => '+914066778899',
        'phone_country' => 'IN',
    ], [
        'city' => 'Bangalore',
        'state' => 'Karnataka',
        'country' => 'IN',
    ], $org);

    // A customer with no locations at all — and no archived ones either, so the
    // disclosure label is unambiguously "Locations (0)". This is the case that had no
    // expander whatsoever before the fix, leaving the location manager unreachable.
    Customer::factory()->create([
        'name' => 'Locationless Trading Company Limited',
        'organization_id' => $org->id,
    ]);

    $this->actingAs($user);

    $page = visit('/customers')->resize(1440, 900);

    $page->assertPathIs('/customers')
        ->assertNoJavaScriptErrors()
        // Confirms the action set renders at all. Note: presence in the DOM does NOT
        // prove the actions are un-clipped — the scrollWidth guard below does that.
        ->assertSee('Actions')
        ->assertVisible('[aria-label="More actions for Riverbend Institute of Medical Sciences Limited"]')
        ->assertSee('Riverbend Institute of Medical Sciences Limited')
        // The zero-location customer is still listed; managing its locations
        // happens on the detail page the name links to.
        ->assertSee('Locationless Trading Company Limited')
        ->assertSee('No locations yet')
        // Names wrap to a second line rather than being cut off at the first:
        // the longest one is shown whole, not clipped to a fixed width.
        ->assertScript(
            "function() { const a = document.querySelector('tbody a[title=\"Riverbend Institute of Medical Sciences Limited\"]'); return !!a && a.scrollWidth <= a.clientWidth && a.scrollHeight <= a.clientHeight; }",
        )
        // The real regression guard: the table's scroll container must not overflow
        // horizontally at desktop width (1px tolerance for sub-pixel rounding).
        ->assertScript(
            "function() { const el = document.querySelector('.overflow-x-auto'); return el ? (el.scrollWidth - el.clientWidth) <= 1 : false; }",
        )
        ->screenshot(fullPage: true, filename: 'layout/customer-list-desktop');

    // A small laptop and a tablet too: the Currency column, then Location, give
    // way to the balance, so the Actions column still fits without scrolling.
    foreach ([1024, 768] as $width) {
        $page->resize($width, 768)
            ->assertScript(
                "function() { const el = document.querySelector('.overflow-x-auto'); return el ? (el.scrollWidth - el.clientWidth) <= 1 : false; }",
            );
    }
});

it('reaches the location manager from the listing for a customer with no locations', function () {
    // The case that was previously unreachable: with no locations there was no
    // expander at all, so there was no way to add the first one.
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'customer-list-empty-locations@example.test',
    ]);

    $org = createOrganizationWithLocation([
        'country_code' => 'IN',
        'setup_completed_at' => now(),
    ], [], $user);

    Customer::factory()->create([
        'name' => 'Locationless Trading Company Limited',
        'organization_id' => $org->id,
    ]);

    $this->actingAs($user);

    // The list and the detail page both say "No locations yet", so wait for
    // the detail page by its own path and its add button.
    visit('/customers')
        ->assertSee('No locations yet')
        ->click('a:has-text("Locationless Trading Company Limited")')
        ->waitForText('+ Add location')
        ->assertPathBeginsWith('/customers/')
        ->assertSee('No locations yet');
});

it('lays each customer out as a card on a phone, with nothing scrolled out of reach', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'customer-list-phone@example.test',
    ]);

    $org = createOrganizationWithLocation([
        'name' => 'Clarity Technologies',
        'currency' => 'INR',
        'country_code' => 'IN',
        'setup_completed_at' => now(),
    ], [], $user);

    // The same worst case as the desktop test: long name, long email, a phone and a
    // large balance.
    $riverbend = createCustomerWithLocation([
        'name' => 'Riverbend Institute of Medical Sciences Limited',
        'phone' => '+914012345678',
        'phone_country' => 'IN',
        'emails' => new ContactCollection([['name' => 'Accounts Payable', 'email' => 'accounts.payable@riverbend-hospitals.test']]),
    ], [
        'city' => 'Secunderabad',
        'state' => 'Telangana',
        'country' => 'IN',
    ], $org);
    owingALot($riverbend, $org);

    // No email and no phone: their cells drop out of the card rather than
    // leaving gaps or a lone "-".
    Customer::factory()->create([
        'name' => 'Locationless Trading Company Limited',
        'organization_id' => $org->id,
        'phone' => null,
    ]);

    $this->actingAs($user);

    $page = visit('/customers')->resize(390, 844)
        ->screenshot(fullPage: true, filename: 'layout/customer-list-phone');

    $layout = $page->script(<<<'JS'
    function () {
        const region = document.querySelector('[aria-label="Customers list"]');
        const rows = Array.from(region.querySelectorAll('tbody tr'));
        const controls = rows.flatMap(row => Array.from(row.querySelectorAll('a, button')));

        return {
            regionOverflow: region.scrollWidth - region.clientWidth,
            headerShown: getComputedStyle(region.querySelector('thead')).display !== 'none',
            cards: rows.filter(row => getComputedStyle(row).display === 'grid').length,
            controlsOffScreen: controls.filter(el => {
                const r = el.getBoundingClientRect();
                return r.left < 0 || r.right > window.innerWidth;
            }).map(el => el.textContent.trim()),
        };
    }
    JS);

    expect($layout['regionOverflow'])->toBeLessThanOrEqual(1);
    expect($layout['headerShown'])->toBeFalse();
    expect($layout['cards'])->toBe(2);
    expect($layout['controlsOffScreen'])->toBe([]);
});

it('opens the row menu in full on the last row, outside the scrolling table', function () {
    // The table sits in an overflow-x-auto container, which clips anything
    // positioned inside it. A menu opened from the last row hangs below the
    // container's bottom edge, so it would be cut off unless it is rendered
    // outside the table. The guard is that the menu is the element actually
    // under its own bottom edge, the part that would be cut off, at both
    // widths.
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'customer-list-menu@example.test',
    ]);

    $org = createOrganizationWithLocation([
        'country_code' => 'IN',
        'setup_completed_at' => now(),
    ], [], $user);

    createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $org);
    createCustomerWithLocation(['name' => 'Northwind Traders'], [], $org);

    $this->actingAs($user);

    $menuIsUncut = <<<'JS'
    function () {
        const menu = document.querySelector('[role="menu"]');
        if (!menu) { return false; }
        const r = menu.getBoundingClientRect();
        const onScreen = r.top >= 0 && r.left >= 0 && r.bottom <= window.innerHeight && r.right <= window.innerWidth;
        return onScreen && menu.contains(document.elementFromPoint(r.left + r.width / 2, r.bottom - 2));
    }
    JS;

    foreach ([[1440, 900], [390, 844]] as [$width, $height]) {
        $page = visit('/customers')->resize($width, $height);

        $page->click('tbody tr:last-child [aria-haspopup=menu]')
            ->assertVisible('[role=menu]')
            ->assertScript($menuIsUncut)
            ->assertNoJavaScriptErrors();
    }
});

it('opens the overdue invoices behind a figure on the list', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'customer-list-overdue@example.test',
    ]);

    $org = createOrganizationWithLocation([
        'currency' => 'INR',
        'country_code' => 'IN',
        'setup_completed_at' => now(),
    ], [], $user);

    $customer = createCustomerWithLocation(['name' => 'Northwind Traders', 'currency' => 'INR'], [], $org);
    foreach (['LATE-001' => today()->subDays(10), 'NOTYET-002' => today()->addDays(10)] as $number => $due) {
        createInvoiceWithItems([
            'invoice_number' => $number,
            'status' => InvoiceStatus::SENT,
            'currency' => 'INR',
            'due_at' => $due,
            'subtotal' => 5000000,
            'tax' => 0,
            'total' => 5000000,
        ], [], $org, $customer);
    }

    $this->actingAs($user);

    visit('/customers')
        ->assertSee('₹1,00,000.00')
        ->click('a:has-text("overdue")')
        ->assertPathIs('/invoices')
        ->assertSee('LATE-001')
        ->assertDontSee('NOTYET-002')
        ->assertNoJavaScriptErrors();
});
