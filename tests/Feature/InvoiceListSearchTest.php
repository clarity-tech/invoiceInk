<?php

use App\Models\Invoice;

/*
 * The list's search box: what a term matches, that it narrows the tab and
 * status rather than replacing them, and that it never reaches another
 * organization's documents.
 */

beforeEach(function () {
    $this->organization = createOrganizationWithLocation();
    $this->actingAs($this->organization->owner);

    $this->northwind = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $this->organization);
    $this->lakeside = createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $this->organization);
});

/**
 * A document in the test organization; invoice by default.
 *
 * @param  array<string, mixed>  $attributes
 */
function searchableDocument(array $attributes, ?object $customer = null): Invoice
{
    return createInvoiceWithItems($attributes, null, test()->organization, $customer ?? test()->northwind);
}

/**
 * The numbers the list shows for a query, in no particular order.
 *
 * @param  array<string, string>  $query
 * @return list<string>
 */
function searchedNumbers(array $query): array
{
    return collect(test()->get(route('invoices.index', $query))->assertOk()->inertiaProps('invoices.data'))
        ->pluck('invoice_number')
        ->sort()
        ->values()
        ->all();
}

it('finds a document by part of its number', function () {
    searchableDocument(['invoice_number' => 'NW-2026-041']);
    searchableDocument(['invoice_number' => 'NW-2026-112']);

    expect(searchedNumbers(['search' => '041']))->toBe(['NW-2026-041']);
});

it('finds documents by the customer name, archived customers included', function () {
    searchableDocument(['invoice_number' => 'INV-001'], $this->northwind);
    searchableDocument(['invoice_number' => 'INV-002'], $this->lakeside);
    $this->lakeside->delete();

    expect(searchedNumbers(['search' => 'northwind']))->toBe(['INV-001'])
        ->and(searchedNumbers(['search' => 'Lakeside']))->toBe(['INV-002']);
});

it('finds documents by subject and by notes', function () {
    searchableDocument(['invoice_number' => 'INV-001', 'subject' => 'Annual cold-chain audit']);
    searchableDocument(['invoice_number' => 'INV-002', 'notes' => 'Includes the cold-chain sensor refit.']);
    searchableDocument(['invoice_number' => 'INV-003', 'subject' => 'Website maintenance', 'notes' => 'Monthly retainer']);

    expect(searchedNumbers(['search' => 'cold-chain']))->toBe(['INV-001', 'INV-002']);
});

it('finds a total however the amount is typed', function (string $term) {
    searchableDocument(['invoice_number' => 'INV-001', 'subtotal' => 10000000, 'tax' => 1800000, 'total' => 11800000]);
    searchableDocument(['invoice_number' => 'INV-002', 'subtotal' => 100000, 'tax' => 18000, 'total' => 118000]);

    expect(searchedNumbers(['search' => $term]))->toBe(['INV-001']);
})->with([
    'plain' => '118000',
    'Indian grouping' => '1,18,000',
    'Western grouping' => '118,000',
    'with paise' => '1,18,000.00',
    'with the rupee sign' => '₹1,18,000',
    'with Rs' => 'Rs. 118000',
]);

it('matches paise exactly', function () {
    searchableDocument(['invoice_number' => 'INV-001', 'total' => 11800050]);
    searchableDocument(['invoice_number' => 'INV-002', 'total' => 11800000]);

    expect(searchedNumbers(['search' => '118000.50']))->toBe(['INV-001'])
        ->and(searchedNumbers(['search' => '118000.5']))->toBe(['INV-001']);
});

it('finds an AED total by the dirham amount', function () {
    searchableDocument(['invoice_number' => 'INV-001', 'currency' => 'AED', 'total' => 2625000]);

    expect(searchedNumbers(['search' => 'AED 26,250']))->toBe(['INV-001']);
});

it('compares yen totals in whole yen, which is how they are stored', function () {
    searchableDocument(['invoice_number' => 'INV-001', 'currency' => 'JPY', 'total' => 118000]);
    searchableDocument(['invoice_number' => 'INV-002', 'currency' => 'INR', 'total' => 118000]);

    // ¥118,000 is stored as 118000; ₹1,180.00 is stored as the same integer
    // but is a different amount, so only the yen document matches.
    expect(searchedNumbers(['search' => '118000']))->toBe(['INV-001'])
        ->and(searchedNumbers(['search' => '1180']))->toBe(['INV-002']);
});

it('searches a number-like term as text and as an amount at once', function () {
    searchableDocument(['invoice_number' => 'INV-26001', 'total' => 500000]);
    searchableDocument(['invoice_number' => 'INV-31002', 'total' => 2600100]);
    searchableDocument(['invoice_number' => 'INV-31003', 'total' => 900000]);

    expect(searchedNumbers(['search' => '26001']))->toBe(['INV-26001', 'INV-31002']);
});

it('matches % and _ literally', function () {
    searchableDocument(['invoice_number' => 'INV-001', 'subject' => '100% advance']);
    searchableDocument(['invoice_number' => 'INV-002', 'subject' => 'Phase one']);
    searchableDocument(['invoice_number' => 'INV_003', 'subject' => 'Phase two']);

    expect(searchedNumbers(['search' => '%']))->toBe(['INV-001'])
        ->and(searchedNumbers(['search' => '_']))->toBe(['INV_003']);
});

it('narrows the tab and the status rather than replacing them', function () {
    searchableDocument(['invoice_number' => 'INV-001', 'status' => 'sent', 'subject' => 'Northwind refit']);
    searchableDocument(['invoice_number' => 'INV-002', 'status' => 'paid', 'subject' => 'Northwind refit']);
    searchableDocument(['invoice_number' => 'EST-001', 'type' => 'estimate', 'status' => 'sent', 'subject' => 'Northwind refit']);

    expect(searchedNumbers(['search' => 'refit', 'type' => 'invoice']))->toBe(['INV-001', 'INV-002'])
        ->and(searchedNumbers(['search' => 'refit', 'status' => 'sent']))->toBe(['EST-001', 'INV-001'])
        ->and(searchedNumbers(['search' => 'refit', 'type' => 'invoice', 'status' => 'paid']))->toBe(['INV-002']);
});

it('narrows the filter bar\'s filters rather than replacing them', function () {
    searchableDocument(['invoice_number' => 'NW-001', 'subject' => 'Cold-room refit'], $this->northwind);
    searchableDocument(['invoice_number' => 'LC-001', 'subject' => 'Cold-room refit'], $this->lakeside);
    searchableDocument(['invoice_number' => 'LC-002', 'subject' => 'Website maintenance'], $this->lakeside);

    $lakeside = (string) $this->lakeside->id;

    expect(searchedNumbers(['search' => 'refit', 'customer' => $lakeside]))->toBe(['LC-001'])
        ->and(searchedNumbers(['search' => 'Northwind', 'customer' => $lakeside]))->toBe([]);
});

it('never finds another organization\'s documents', function () {
    searchableDocument(['invoice_number' => 'INV-001', 'subject' => 'Northwind refit', 'total' => 11800000]);

    $otherOrganization = createOrganizationWithLocation([], [], createUserWithTeam());
    $otherCustomer = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $otherOrganization);
    createInvoiceWithItems(
        ['invoice_number' => 'INV-001-OTHER', 'subject' => 'Northwind refit', 'total' => 11800000],
        null,
        $otherOrganization,
        $otherCustomer,
    );

    expect(searchedNumbers(['search' => 'Northwind']))->toBe(['INV-001'])
        ->and(searchedNumbers(['search' => 'INV-001']))->toBe(['INV-001'])
        ->and(searchedNumbers(['search' => '1,18,000']))->toBe(['INV-001']);
});

it('keeps the search and the page size in the page links, and hands back the trimmed term', function () {
    foreach (range(1, 12) as $n) {
        searchableDocument(['invoice_number' => sprintf('NW-%03d', $n)]);
    }
    searchableDocument(['invoice_number' => 'LC-001'], $this->lakeside);

    $this->get(route('invoices.index', ['search' => '  NW-  ', 'per_page' => '10']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.search', 'NW-')
            ->where('filters.per_page', 10)
            ->where('invoices.total', 12)
            ->has('invoices.data', 10)
            ->where('invoices.next_page_url', fn (string $url) => str_contains($url, 'search=NW-')
                && str_contains($url, 'per_page=10'))
        );
});

it('treats a blank search as no search', function () {
    searchableDocument(['invoice_number' => 'INV-001']);
    searchableDocument(['invoice_number' => 'INV-002']);

    $this->get(route('invoices.index', ['search' => '   ']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.search', null)
            ->has('invoices.data', 2)
        );
});

it('ignores a search sent as an array rather than failing', function () {
    $organization = createOrganizationWithLocation();
    $this->actingAs($organization->owner);

    // A hand-edited URL such as ?search[]=x; the box itself only sends text.
    $this->get('/invoices?search[]=acme')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('filters.search', null));
});
