<?php

use App\Models\Organization;

/**
 * The list pages 25 documents at a time by default, and takes 10 or 50 from
 * `per_page`. Any other value falls back to 25 rather than being trusted or
 * turned into an error page.
 */
function organizationWithDocuments(int $count): Organization
{
    $organization = createOrganizationWithLocation();
    $customer = createCustomerWithLocation([], [], $organization);

    for ($i = 0; $i < $count; $i++) {
        createInvoiceWithItems([], null, $organization, $customer);
    }

    return $organization;
}

test('the invoice list shows 25 documents a page by default', function () {
    $organization = organizationWithDocuments(30);
    $this->actingAs($organization->owner);

    $this->get('/invoices')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Invoices/Index')
            ->has('invoices.data', 25)
            ->where('invoices.per_page', 25)
            ->where('invoices.last_page', 2)
            ->where('filters.per_page', 25)
            ->where('pageSizes', ['options' => [10, 25, 50], 'default' => 25])
        );
});

test('the invoice list takes each offered page size', function (int $size, int $rows) {
    $organization = organizationWithDocuments(30);
    $this->actingAs($organization->owner);

    $this->get("/invoices?per_page={$size}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('invoices.data', $rows)
            ->where('invoices.per_page', $size)
            ->where('filters.per_page', $size)
        );
})->with([
    'ten' => [10, 10],
    'twenty-five' => [25, 25],
    'fifty' => [50, 30],
]);

test('the invoice list falls back to 25 for a page size it does not offer', function (string $query) {
    $organization = organizationWithDocuments(30);
    $this->actingAs($organization->owner);

    $this->get("/invoices?{$query}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('invoices.data', 25)
            ->where('filters.per_page', 25)
        );
})->with([
    'too many' => ['per_page=1000'],
    'not a number' => ['per_page=abc'],
    'negative' => ['per_page=-1'],
    'zero' => ['per_page=0'],
    'number with junk' => ['per_page=10abc'],
    'an array' => ['per_page[]=10'],
]);

test('the invoice list carries the page size into its page links', function () {
    $organization = organizationWithDocuments(12);
    $this->actingAs($organization->owner);

    $this->get('/invoices?per_page=10&type=invoice')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('invoices.data', 10)
            ->where('invoices.next_page_url', fn (string $url) => str_contains($url, 'per_page=10')
                && str_contains($url, 'type=invoice')
                && str_contains($url, 'page=2'))
        );
});
