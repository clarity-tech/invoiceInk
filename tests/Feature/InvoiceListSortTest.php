<?php

use App\Models\Invoice;

/*
 * Sorting the list by its column headers. Only the whitelisted columns are
 * accepted, and without one the list stays newest first, as it always was.
 */

beforeEach(function () {
    $this->organization = createOrganizationWithLocation(['currency' => 'INR']);
    $this->actingAs($this->organization->owner);
    $this->customer = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $this->organization);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function sortableDocument(string $number, array $attributes = []): Invoice
{
    $createdAt = $attributes['created_at'] ?? null;
    unset($attributes['created_at']);

    $invoice = createInvoiceWithItems(
        array_merge(['invoice_number' => $number, 'status' => 'sent'], $attributes),
        null,
        test()->organization,
        test()->customer,
    );

    if ($createdAt) {
        $invoice->forceFill(['created_at' => $createdAt])->saveQuietly();
    }

    return $invoice;
}

/**
 * The numbers on the list, in the order shown.
 *
 * @param  array<string, string>  $query
 * @return list<string>
 */
function sortedNumbers(array $query): array
{
    return collect(test()->get(route('invoices.index', $query))->assertOk()->inertiaProps('invoices.data'))
        ->pluck('invoice_number')
        ->all();
}

it('stays newest first without a sort', function () {
    sortableDocument('INV-B', ['created_at' => now()->subDays(2)]);
    sortableDocument('INV-A', ['created_at' => now()->subDay()]);
    sortableDocument('INV-C', ['created_at' => now()->subDays(3)]);

    expect(sortedNumbers([]))->toBe(['INV-A', 'INV-B', 'INV-C'])
        ->and(sortedNumbers(['sort' => 'created_at']))->toBe(['INV-A', 'INV-B', 'INV-C'])
        ->and(sortedNumbers(['sort' => 'total; drop table invoices']))->toBe(['INV-A', 'INV-B', 'INV-C']);
});

it('sorts numbers in sequence, even past the padding', function () {
    sortableDocument('INV-261000');
    sortableDocument('INV-26001');
    sortableDocument('INV-26999');

    expect(sortedNumbers(['sort' => 'number', 'direction' => 'asc']))->toBe(['INV-26001', 'INV-26999', 'INV-261000'])
        ->and(sortedNumbers(['sort' => 'number', 'direction' => 'desc']))->toBe(['INV-261000', 'INV-26999', 'INV-26001']);
});

it('sorts totals by what they are worth in the organization\'s currency', function () {
    sortableDocument('INR-SMALL', ['currency' => 'INR', 'total' => 5000000]);
    sortableDocument('INR-BIG', ['currency' => 'INR', 'total' => 20000000]);
    // AED 10,000 at 22.70 is worth ₹2,27,000: more than the biggest INR total,
    // though its stored number (1000000 fils) is the smallest.
    sortableDocument('AED', ['currency' => 'AED', 'total' => 1000000, 'exchange_rate' => 22.7]);

    expect(sortedNumbers(['sort' => 'total', 'direction' => 'desc']))->toBe(['AED', 'INR-BIG', 'INR-SMALL'])
        ->and(sortedNumbers(['sort' => 'total', 'direction' => 'asc']))->toBe(['INR-SMALL', 'INR-BIG', 'AED']);
});

it('keeps a total too large for a BIGINT product sortable', function () {
    // ₹1,000 crore at a micro-unit rate of 22.7 multiplies past 2^63.
    sortableDocument('HUGE', ['currency' => 'AED', 'total' => 1_000_000_000_000, 'exchange_rate' => 22.7]);
    sortableDocument('SMALL', ['currency' => 'INR', 'total' => 100]);

    expect(sortedNumbers(['sort' => 'total', 'direction' => 'desc']))->toBe(['HUGE', 'SMALL']);
});

it('sorts by issue date with undated drafts last either way', function () {
    sortableDocument('NOV', ['issued_at' => '2026-11-10']);
    sortableDocument('DRAFT', ['status' => 'draft', 'issued_at' => null]);
    sortableDocument('OCT', ['issued_at' => '2026-10-05']);

    expect(sortedNumbers(['sort' => 'issued', 'direction' => 'desc']))->toBe(['NOV', 'OCT', 'DRAFT'])
        ->and(sortedNumbers(['sort' => 'issued', 'direction' => 'asc']))->toBe(['OCT', 'NOV', 'DRAFT']);
});

it('sorts by due date with documents that have none last either way', function () {
    sortableDocument('DEC', ['due_at' => '2026-12-20']);
    sortableDocument('NONE', ['due_at' => null]);
    sortableDocument('NOV', ['due_at' => '2026-11-20']);

    expect(sortedNumbers(['sort' => 'due', 'direction' => 'asc']))->toBe(['NOV', 'DEC', 'NONE'])
        ->and(sortedNumbers(['sort' => 'due', 'direction' => 'desc']))->toBe(['DEC', 'NOV', 'NONE']);
});

it('sorts in the column\'s first direction when none or a bad one is given', function () {
    sortableDocument('SMALL', ['total' => 100]);
    sortableDocument('BIG', ['total' => 900]);

    expect(sortedNumbers(['sort' => 'total']))->toBe(['BIG', 'SMALL'])
        ->and(sortedNumbers(['sort' => 'total', 'direction' => 'sideways']))->toBe(['BIG', 'SMALL']);

    $this->get(route('invoices.index', ['sort' => 'total', 'direction' => 'sideways']))
        ->assertInertia(fn ($page) => $page
            ->where('filters.sort', 'total')
            ->where('filters.direction', 'desc'));
});

it('hands back no sort when it ignored one', function () {
    $this->get(route('invoices.index', ['sort' => 'customer', 'direction' => 'asc']))
        ->assertInertia(fn ($page) => $page
            ->where('filters.sort', null)
            ->where('filters.direction', null));
});

it('breaks ties the same way on every page', function () {
    foreach (range(1, 12) as $n) {
        sortableDocument(sprintf('SAME-%02d', $n), ['total' => 50000]);
    }

    $pageOne = sortedNumbers(['sort' => 'total', 'direction' => 'desc', 'per_page' => '10']);
    $pageTwo = sortedNumbers(['sort' => 'total', 'direction' => 'desc', 'per_page' => '10', 'page' => '2']);

    expect($pageOne)->toHaveCount(10)
        ->and($pageTwo)->toHaveCount(2)
        ->and([...$pageOne, ...$pageTwo])->toHaveCount(12)
        ->and(array_unique([...$pageOne, ...$pageTwo]))->toHaveCount(12)
        ->and($pageOne[0])->toBe('SAME-12');
});

it('sorts within the tab and status, and keeps the sort and the page size in the page links', function () {
    foreach (range(1, 11) as $n) {
        sortableDocument(sprintf('INV-%02d', $n), ['total' => $n * 1000]);
    }
    sortableDocument('EST-BIG', ['type' => 'estimate', 'total' => 999999]);
    sortableDocument('PAID-BIG', ['status' => 'paid', 'total' => 999999]);

    expect(sortedNumbers(['type' => 'invoice', 'status' => 'sent', 'sort' => 'total'])[0])->toBe('INV-11');

    $this->get(route('invoices.index', ['type' => 'invoice', 'status' => 'sent', 'sort' => 'total', 'direction' => 'asc', 'per_page' => '10']))
        ->assertInertia(fn ($page) => $page
            ->where('filters.per_page', 10)
            ->has('invoices.data', 10)
            ->where('invoices.data.0.invoice_number', 'INV-01')
            ->where('invoices.next_page_url', fn (string $url) => str_contains($url, 'sort=total')
                && str_contains($url, 'direction=asc')
                && str_contains($url, 'status=sent')
                && str_contains($url, 'per_page=10')));
});

it('sorts what the filters leave, and echoes both', function () {
    $lakeside = createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $this->organization);

    sortableDocument('NW-SMALL', ['total' => 100]);
    sortableDocument('NW-BIG', ['total' => 900]);
    createInvoiceWithItems(['invoice_number' => 'LS-BIGGEST', 'status' => 'sent', 'total' => 999999], null, $this->organization, $lakeside);

    $query = ['customer' => (string) $this->customer->id, 'sort' => 'total', 'direction' => 'desc'];

    expect(sortedNumbers($query))->toBe(['NW-BIG', 'NW-SMALL']);

    $this->get(route('invoices.index', $query))
        ->assertInertia(fn ($page) => $page
            ->where('filters.customer', $this->customer->id)
            ->where('filters.sort', 'total')
            ->where('filters.direction', 'desc'));
});
