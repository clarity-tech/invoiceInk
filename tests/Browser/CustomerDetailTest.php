<?php

use App\Contracts\Services\PdfServiceInterface;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Organization;
use App\Models\User;
use App\ValueObjects\CustomerStatement;

/**
 * The customer detail page owns editing and the full location lifecycle. Before it
 * existed, all of this was crammed into an expandable listing row behind an
 * unlabeled chevron that did not render at all when a customer had no locations.
 */
function detailPageOrganization(User $user): Organization
{
    return createOrganizationWithLocation([
        'country_code' => 'IN',
        'setup_completed_at' => now(),
    ], [], $user);
}

it('shows customer details and locations', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'customer-detail@example.test',
    ]);

    $org = detailPageOrganization($user);

    $customer = createCustomerWithLocation([
        'name' => 'Riverbend Institute of Medical Sciences Limited',
        'phone' => '+914012345678',
        'phone_country' => 'IN',
        'currency' => 'INR',
    ], [
        'name' => 'Head Office',
        'city' => 'Secunderabad',
        'state' => 'Telangana',
        'country' => 'IN',
    ], $org);

    $this->actingAs($user);

    visit("/customers/{$customer->id}")
        ->assertNoJavaScriptErrors()
        ->assertSee('Riverbend Institute of Medical Sciences Limited')
        ->assertSee('Locations (1)')
        ->assertSee('Head Office')
        ->assertSee('Primary')
        ->assertSee('Secunderabad')
        ->assertSee('Edit Customer');
});

it('adds a location from the detail page', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'customer-detail-add@example.test',
    ]);

    $org = detailPageOrganization($user);

    $customer = Customer::factory()->create([
        'name' => 'Locationless Trading Company',
        'organization_id' => $org->id,
    ]);

    $this->actingAs($user);

    visit("/customers/{$customer->id}")
        ->assertSee('No locations yet')
        ->click('button:has-text("+ Add location")')
        ->waitForText('Add Location')
        ->fill('#location-name', 'Head Office')
        ->select('#location-country', 'IN')
        ->fill('#location-address-line-1', '1 Banjara Hills Road')
        ->fill('#location-city', 'Hyderabad')
        ->fill('#location-state', 'Telangana')
        ->fill('#location-postal-code', '500034')
        // Scoped to the submit button: "+ Add location" also matches loosely.
        ->click('button[type="submit"]:has-text("Add Location")')
        ->waitForText('Locations (1)')
        ->assertSee('Head Office');

    expect($customer->fresh()->locations()->count())->toBe(1);
    // The first location becomes primary automatically.
    expect($customer->fresh()->primary_location_id)->not->toBeNull();
});

it('promotes a second location to primary', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'customer-detail-primary@example.test',
    ]);

    $org = detailPageOrganization($user);
    $customer = createCustomerWithLocation(['name' => 'Two Site Corp'], [
        'name' => 'Head Office',
    ], $org);

    Location::create([
        'name' => 'Branch Office',
        'address_line_1' => '2 Branch Road',
        'city' => 'Chennai',
        'state' => 'Tamil Nadu',
        'country' => 'IN',
        'postal_code' => '600001',
        'locatable_type' => Customer::class,
        'locatable_id' => $customer->id,
    ]);

    $this->actingAs($user);

    visit("/customers/{$customer->id}")
        ->assertSee('Branch Office')
        ->click('button:has-text("Set Primary")')
        ->waitForText('Primary');

    expect($customer->fresh()->primaryLocation->name)->toBe('Branch Office');
});

it('shows archived locations in a collapsed section', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'customer-detail-archived@example.test',
    ]);

    $org = detailPageOrganization($user);
    $customer = createCustomerWithLocation(['name' => 'Archive Corp'], [
        'name' => 'Head Office',
    ], $org);

    $archived = Location::create([
        'name' => 'Old Warehouse',
        'address_line_1' => '9 Disused Road',
        'city' => 'Pune',
        'state' => 'Maharashtra',
        'country' => 'IN',
        'postal_code' => '411001',
        'locatable_type' => Customer::class,
        'locatable_id' => $customer->id,
    ]);
    $archived->delete();

    $this->actingAs($user);

    visit("/customers/{$customer->id}")
        ->assertSee('Archived (1)')
        // Collapsed by default so archived rows do not compete with live ones.
        ->assertDontSee('Old Warehouse')
        ->click('button:has-text("Archived (1)")')
        ->waitForText('Old Warehouse')
        ->assertSee('Restore');
});

it('edits a customer from the detail page', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'customer-detail-edit@example.test',
    ]);

    $org = detailPageOrganization($user);
    $customer = createCustomerWithLocation(['name' => 'Before Rename Ltd'], [], $org);

    $this->actingAs($user);

    visit("/customers/{$customer->id}")
        ->click('button:has-text("Edit Customer")')
        ->waitForText('Edit Customer')
        ->fill('#customer-name', 'After Rename Ltd')
        ->click('button:has-text("Update Customer")')
        ->waitForText('After Rename Ltd');

    expect($customer->fresh()->name)->toBe('After Rename Ltd');
});

it('downloads a statement for the financial year from the detail page', function () {
    $this->travelTo('2026-12-04 10:00:00');

    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'customer-detail-statement@example.test',
    ]);

    $org = detailPageOrganization($user);
    $customer = createCustomerWithLocation(['name' => 'Northwind Traders', 'currency' => 'INR'], [], $org);
    createInvoiceWithItems(['status' => 'sent', 'currency' => 'USD', 'issued_at' => '2026-11-01'], null, $org, $customer);

    // Gotenberg is not part of the browser run; the PDF itself is covered by
    // CustomerStatementTest. This checks the dialog asks for the right one.
    $this->mock(PdfServiceInterface::class)
        ->shouldReceive('downloadStatementPdf')
        ->andReturnUsing(fn (CustomerStatement $statement) => response('%PDF-1.4')
            ->header('Content-Type', 'application/pdf')
            ->header('X-Statement', "{$statement->currency->value} {$statement->from->toDateString()} {$statement->to->toDateString()}"));

    $this->actingAs($user);

    $page = visit("/customers/{$customer->id}")
        ->click('button:has-text("Statement")')
        ->waitForText('Statement of account')
        ->assertNoJavaScriptErrors()
        ->assertValue('input[name="from"]', '2026-04-01')
        ->assertValue('input[name="to"]', '2026-12-04')
        ->click('button:has-text("Last financial year")')
        ->select('select[name="currency"]', 'USD')
        ->assertScript(
            "async () => (await fetch(document.querySelector('a[download]').href)).headers.get('X-Statement')",
            'USD 2025-04-01 2026-03-31',
        );
});

it('shows where the account stands and starts an invoice for the customer', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'customer-detail-account@example.test',
    ]);

    $org = detailPageOrganization($user);
    $customer = createCustomerWithLocation(['name' => 'Northwind Traders', 'currency' => 'INR'], [
        'name' => 'Northwind Chennai',
        'city' => 'Chennai',
        'state' => 'Tamil Nadu',
        'country' => 'IN',
    ], $org);

    $invoice = createInvoiceWithItems([
        'invoice_number' => 'INV-26014',
        'status' => 'sent',
        'currency' => 'INR',
        'issued_at' => now()->subDays(40),
        'due_at' => now()->subDays(10),
        'subtotal' => 10000000,
        'tax' => 1800000,
        'total' => 11800000,
    ], [], $org, $customer);
    $invoice->payments()->create([
        'amount' => 5000000,
        'currency' => 'INR',
        'payment_date' => now()->subDays(5)->toDateString(),
        'payment_method' => 'upi',
    ]);
    $invoice->recalculatePaymentStatus();

    createInvoiceWithItems([
        'invoice_number' => 'INV-26023',
        'status' => 'sent',
        'currency' => 'INR',
        'issued_at' => now()->subDays(2),
        'due_at' => now()->addDays(28),
        'subtotal' => 2000000,
        'tax' => 360000,
        'total' => 2360000,
    ], [], $org, $customer);

    createInvoiceWithItems([
        'invoice_number' => 'INV-26021',
        'status' => 'sent',
        'currency' => 'USD',
        'issued_at' => now()->subDays(3),
        'due_at' => now()->addDays(27),
        'subtotal' => 420000,
        'tax' => 0,
        'total' => 420000,
    ], [], $org, $customer);

    $this->actingAs($user);

    $page = visit("/customers/{$customer->id}")
        ->assertNoJavaScriptErrors()
        // Outstanding: the ₹68,000 left on the overdue one plus the new one.
        ->assertSeeIn('[data-testid="balance-INR"]', '₹91,600.00')
        ->assertSeeIn('[data-testid="balance-USD"]', '$4,200.00')
        ->assertSeeIn("[data-testid=\"document-{$invoice->id}\"]", 'Partially Paid')
        ->assertSee('INV-26021')
        ->assertSee('Recent payments')
        ->assertSee('UPI');

    // The form opens with the customer chosen and their address filled in,
    // which the form only does by itself when its select is changed.
    $page->click('a:has-text("New invoice")')
        ->waitForText('New Invoice')
        ->assertNoJavaScriptErrors()
        ->assertSelected('select:has(option:text("Select customer"))', (string) $customer->id)
        ->assertSelected('select[aria-label="Billing Address"]', (string) $customer->primary_location_id)
        ->assertSee('Shipping address is the same as the billing address.');
});
