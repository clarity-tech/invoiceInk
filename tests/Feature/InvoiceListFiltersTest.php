<?php

use App\Enums\InvoiceStatus;
use App\Models\Invoice;

/*
 * The list's filter bar: customer, issue-date period, currency and the
 * overdue toggle. Each is checked against what the organization can show,
 * and anything else is dropped, the way the status filter treats a status
 * the tab does not offer.
 *
 * "Today" is Friday 4 December 2026, in the third quarter of an April-March
 * financial year, unless a test travels elsewhere.
 */

beforeEach(function () {
    $this->travelTo('2026-12-04 10:00:00');

    $this->organization = createOrganizationWithLocation(['financial_year_type' => 'april_march']);
    $this->actingAs($this->organization->owner);

    $this->northwind = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $this->organization);
    $this->lakeside = createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $this->organization);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function filterableDocument(string $number, array $attributes = [], ?object $customer = null): Invoice
{
    return createInvoiceWithItems(
        array_merge(['invoice_number' => $number, 'status' => 'sent', 'issued_at' => '2026-12-01'], $attributes),
        null,
        test()->organization,
        $customer ?? test()->northwind,
    );
}

/**
 * The numbers the list shows for a query, sorted.
 *
 * @param  array<string, mixed>  $query
 * @return list<string>
 */
function filteredNumbers(array $query): array
{
    return collect(test()->get(route('invoices.index', $query))->assertOk()->inertiaProps('invoices.data'))
        ->pluck('invoice_number')
        ->sort()
        ->values()
        ->all();
}

/** @return array<string, mixed> */
function appliedFilters(array $query): array
{
    return test()->get(route('invoices.index', $query))->assertOk()->inertiaProps('filters');
}

describe('customer', function () {
    it('lists only that customer\'s documents', function () {
        filterableDocument('INV-001', [], $this->northwind);
        filterableDocument('INV-002', [], $this->lakeside);

        expect(filteredNumbers(['customer' => $this->lakeside->id]))->toBe(['INV-002'])
            ->and(appliedFilters(['customer' => $this->lakeside->id])['customer'])->toBe($this->lakeside->id);
    });

    it('offers the customers that have documents, archived ones included', function () {
        filterableDocument('INV-001', [], $this->northwind);
        filterableDocument('INV-002', [], $this->lakeside);
        $this->lakeside->delete();
        createCustomerWithLocation(['name' => 'Acme Labs'], [], $this->organization);

        $this->get(route('invoices.index'))
            ->assertInertia(fn ($page) => $page->where('filterOptions.customers', [
                ['id' => $this->lakeside->id, 'name' => 'Lakeside Clinic', 'archived' => true],
                ['id' => $this->northwind->id, 'name' => 'Northwind Traders', 'archived' => false],
            ]));
    });

    it('ignores a customer of another organization', function () {
        filterableDocument('INV-001');
        filterableDocument('INV-002', [], $this->lakeside);

        $other = createOrganizationWithLocation([], [], createUserWithTeam());
        $stranger = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $other);
        createInvoiceWithItems(['invoice_number' => 'INV-001'], null, $other, $stranger);

        expect(filteredNumbers(['customer' => $stranger->id]))->toBe(['INV-001', 'INV-002'])
            ->and(appliedFilters(['customer' => $stranger->id])['customer'])->toBeNull();
    });

    it('ignores a customer the bar does not offer, or a malformed one', function (mixed $customer) {
        filterableDocument('INV-001');
        $withoutDocuments = createCustomerWithLocation(['name' => 'Acme Labs'], [], $this->organization);

        $value = $customer === 'without-documents' ? $withoutDocuments->id : $customer;

        expect(filteredNumbers(['customer' => $value]))->toBe(['INV-001'])
            ->and(appliedFilters(['customer' => $value])['customer'])->toBeNull();
    })->with(['without-documents', 'abc', '0', [['1']]]);
});

describe('period', function () {
    it('filters to this month and last month by issue date', function () {
        filterableDocument('INV-DEC', ['issued_at' => '2026-12-01']);
        filterableDocument('INV-NOV-30', ['issued_at' => '2026-11-30 23:00:00']);
        filterableDocument('INV-NOV-01', ['issued_at' => '2026-11-01']);
        filterableDocument('INV-OCT', ['issued_at' => '2026-10-31']);

        expect(filteredNumbers(['period' => 'this_month']))->toBe(['INV-DEC'])
            ->and(filteredNumbers(['period' => 'last_month']))->toBe(['INV-NOV-01', 'INV-NOV-30']);
    });

    it('takes the quarter and the year from the organization\'s financial year', function () {
        filterableDocument('INV-SEP', ['issued_at' => '2026-09-30']);
        filterableDocument('INV-OCT', ['issued_at' => '2026-10-01']);
        filterableDocument('INV-DEC', ['issued_at' => '2026-12-31']);
        filterableDocument('INV-MAR', ['issued_at' => '2026-03-31']);
        filterableDocument('INV-APR', ['issued_at' => '2026-04-01']);

        expect(filteredNumbers(['period' => 'this_fy_quarter']))->toBe(['INV-DEC', 'INV-OCT'])
            ->and(filteredNumbers(['period' => 'this_fy']))->toBe(['INV-APR', 'INV-DEC', 'INV-OCT', 'INV-SEP']);
    });

    it('places February in the last quarter of the year that began the April before', function () {
        // getFinancialYearStartDate() answers a year out for exactly this
        // kind of date, which is why the filter works it out itself.
        $this->travelTo('2027-02-10 10:00:00');

        filterableDocument('INV-DEC', ['issued_at' => '2026-12-31']);
        filterableDocument('INV-JAN', ['issued_at' => '2027-01-01']);
        filterableDocument('INV-MAR', ['issued_at' => '2027-03-31']);
        filterableDocument('INV-APR-26', ['issued_at' => '2026-04-01']);
        filterableDocument('INV-APR-27', ['issued_at' => '2027-04-01']);

        expect(filteredNumbers(['period' => 'this_fy_quarter']))->toBe(['INV-JAN', 'INV-MAR'])
            ->and(filteredNumbers(['period' => 'this_fy']))->toBe(['INV-APR-26', 'INV-DEC', 'INV-JAN', 'INV-MAR']);
    });

    it('follows a calendar financial year', function () {
        $this->organization->update(['financial_year_type' => 'january_december']);

        filterableDocument('INV-SEP', ['issued_at' => '2026-09-30']);
        filterableDocument('INV-OCT', ['issued_at' => '2026-10-01']);
        filterableDocument('INV-JAN', ['issued_at' => '2026-01-01']);
        filterableDocument('INV-LAST-YEAR', ['issued_at' => '2025-12-31']);

        expect(filteredNumbers(['period' => 'this_fy_quarter']))->toBe(['INV-OCT'])
            ->and(filteredNumbers(['period' => 'this_fy']))->toBe(['INV-JAN', 'INV-OCT', 'INV-SEP']);
    });

    it('assumes April to March when the organization has no financial year set', function () {
        $this->organization->update(['financial_year_type' => null]);

        filterableDocument('INV-MAR', ['issued_at' => '2026-03-31']);
        filterableDocument('INV-APR', ['issued_at' => '2026-04-01']);

        expect(filteredNumbers(['period' => 'this_fy']))->toBe(['INV-APR']);
    });

    it('names the months each period covers', function () {
        $this->get(route('invoices.index'))
            ->assertInertia(fn ($page) => $page->where('filterOptions.periods', [
                ['value' => 'this_month', 'label' => 'This month'],
                ['value' => 'last_month', 'label' => 'Last month'],
                ['value' => 'this_fy_quarter', 'label' => 'This quarter (Q3, Oct–Dec)'],
                ['value' => 'this_fy', 'label' => 'This financial year (2026-27)'],
                ['value' => 'custom', 'label' => 'Custom dates'],
            ]));
    });

    it('numbers the quarter within a calendar financial year', function () {
        $this->organization->update(['financial_year_type' => 'january_december']);

        $this->get(route('invoices.index'))
            ->assertInertia(fn ($page) => $page
                ->where('filterOptions.periods.2.label', 'This quarter (Q4, Oct–Dec)')
                ->where('filterOptions.periods.3.label', 'This financial year (2026)'));
    });

    it('filters a custom range, both days included', function () {
        filterableDocument('INV-A', ['issued_at' => '2026-11-09']);
        filterableDocument('INV-B', ['issued_at' => '2026-11-10']);
        filterableDocument('INV-C', ['issued_at' => '2026-11-20 18:30:00']);
        filterableDocument('INV-D', ['issued_at' => '2026-11-21']);

        expect(filteredNumbers(['period' => 'custom', 'from' => '2026-11-10', 'to' => '2026-11-20']))->toBe(['INV-B', 'INV-C'])
            ->and(filteredNumbers(['period' => 'custom', 'from' => '2026-11-20']))->toBe(['INV-C', 'INV-D'])
            ->and(filteredNumbers(['period' => 'custom', 'to' => '2026-11-09']))->toBe(['INV-A']);
    });

    it('reads a range typed the wrong way round', function () {
        filterableDocument('INV-B', ['issued_at' => '2026-11-10']);
        filterableDocument('INV-D', ['issued_at' => '2026-11-21']);

        $query = ['period' => 'custom', 'from' => '2026-11-20', 'to' => '2026-11-01'];

        expect(filteredNumbers($query))->toBe(['INV-B'])
            ->and(appliedFilters($query))->toMatchArray(['period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-20']);
    });

    it('drops a date that is not a real one, keeping the custom period', function () {
        filterableDocument('INV-B', ['issued_at' => '2026-11-10']);
        filterableDocument('INV-D', ['issued_at' => '2026-11-21']);

        expect(appliedFilters(['period' => 'custom', 'from' => '2026-02-30', 'to' => '2026-11-15']))
            ->toMatchArray(['period' => 'custom', 'from' => null, 'to' => '2026-11-15'])
            ->and(appliedFilters(['period' => 'custom', 'from' => '15/11/2026']))
            ->toMatchArray(['period' => 'custom', 'from' => null, 'to' => null])
            ->and(filteredNumbers(['period' => 'custom', 'from' => 'yesterday']))->toBe(['INV-B', 'INV-D']);
    });

    it('ignores dates without the custom period, and a period it does not know', function () {
        filterableDocument('INV-B', ['issued_at' => '2026-11-10']);
        filterableDocument('INV-D', ['issued_at' => '2026-11-21']);

        expect(filteredNumbers(['from' => '2026-11-20']))->toBe(['INV-B', 'INV-D'])
            ->and(appliedFilters(['period' => 'last_week'])['period'])->toBeNull();
    });

    it('leaves out drafts that have no issue date yet', function () {
        filterableDocument('INV-DRAFT', ['status' => 'draft', 'issued_at' => null]);
        filterableDocument('INV-DEC', ['issued_at' => '2026-12-02']);

        expect(filteredNumbers(['period' => 'this_month']))->toBe(['INV-DEC'])
            ->and(filteredNumbers([]))->toBe(['INV-DEC', 'INV-DRAFT']);
    });
});

describe('currency', function () {
    it('filters to one currency and offers only the ones in use', function () {
        filterableDocument('INV-INR', ['currency' => 'INR']);
        filterableDocument('INV-AED', ['currency' => 'AED']);

        expect(filteredNumbers(['currency' => 'AED']))->toBe(['INV-AED'])
            ->and(filteredNumbers(['currency' => 'aed']))->toBe(['INV-AED']);

        $this->get(route('invoices.index'))
            ->assertInertia(fn ($page) => $page->where('filterOptions.currencies', ['AED', 'INR']));
    });

    it('ignores a currency the organization has no documents in', function () {
        filterableDocument('INV-INR', ['currency' => 'INR']);
        filterableDocument('INV-AED', ['currency' => 'AED']);

        expect(filteredNumbers(['currency' => 'USD']))->toBe(['INV-AED', 'INV-INR'])
            ->and(appliedFilters(['currency' => 'USD'])['currency'])->toBeNull();
    });

    it('does not offer another organization\'s currencies', function () {
        filterableDocument('INV-INR', ['currency' => 'INR']);

        $other = createOrganizationWithLocation([], [], createUserWithTeam());
        createInvoiceWithItems(['currency' => 'USD'], null, $other);

        $this->get(route('invoices.index'))
            ->assertInertia(fn ($page) => $page->where('filterOptions.currencies', ['INR']));
    });
});

describe('overdue', function () {
    it('lists exactly what Invoice::scopeOverdue() calls overdue', function () {
        filterableDocument('SENT-LATE', ['due_at' => '2026-12-03']);
        filterableDocument('PART-LATE', ['status' => 'partially_paid', 'amount_paid' => 5000, 'due_at' => '2026-11-01']);
        filterableDocument('DRAFT-LATE', ['status' => 'draft', 'due_at' => '2026-11-15']);
        filterableDocument('EST-LATE', ['type' => 'estimate', 'due_at' => '2026-11-15']);
        filterableDocument('DUE-TODAY', ['due_at' => '2026-12-04']);
        filterableDocument('NOT-DUE', ['due_at' => '2026-12-20']);
        filterableDocument('NO-DUE-DATE', ['due_at' => null]);
        filterableDocument('PAID-LATE', ['status' => 'paid', 'amount_paid' => 11800, 'due_at' => '2026-11-01']);
        filterableDocument('VOID-LATE', ['status' => 'void', 'due_at' => '2026-11-01']);

        $expected = Invoice::overdue()->pluck('invoice_number')->sort()->values()->all();

        expect(filteredNumbers(['overdue' => '1']))
            ->toBe($expected)
            ->toBe(['DRAFT-LATE', 'EST-LATE', 'PART-LATE', 'SENT-LATE']);
    });

    it('works together with the tab, the status and the other filters', function () {
        filterableDocument('INV-LATE', ['due_at' => '2026-11-15', 'currency' => 'AED'], $this->lakeside);
        filterableDocument('INV-LATE-INR', ['due_at' => '2026-11-15', 'currency' => 'INR'], $this->lakeside);
        filterableDocument('INV-LATE-NW', ['due_at' => '2026-11-15', 'currency' => 'AED'], $this->northwind);
        filterableDocument('EST-LATE', ['type' => 'estimate', 'due_at' => '2026-11-15', 'currency' => 'AED'], $this->lakeside);
        filterableDocument('PART-LATE', ['status' => InvoiceStatus::PARTIALLY_PAID, 'amount_paid' => 100, 'due_at' => '2026-11-15', 'currency' => 'AED'], $this->lakeside);

        $query = ['type' => 'invoice', 'overdue' => '1', 'customer' => $this->lakeside->id, 'currency' => 'AED'];

        expect(filteredNumbers($query))->toBe(['INV-LATE', 'PART-LATE'])
            ->and(filteredNumbers([...$query, 'status' => 'sent']))->toBe(['INV-LATE'])
            ->and(appliedFilters($query)['overdue'])->toBeTrue();
    });
});

it('hands back every filter as applied, with nothing set by default', function () {
    expect(appliedFilters([]))->toMatchArray([
        'customer' => null,
        'period' => null,
        'from' => null,
        'to' => null,
        'currency' => null,
        'overdue' => false,
    ]);
});

it('keeps the filters and the page size in the page links', function () {
    foreach (range(1, 12) as $n) {
        filterableDocument(sprintf('INV-%03d', $n), ['due_at' => '2026-11-15', 'currency' => 'AED']);
    }
    filterableDocument('INV-INR', ['due_at' => '2026-11-15', 'currency' => 'INR']);

    $this->get(route('invoices.index', ['overdue' => '1', 'currency' => 'AED', 'period' => 'this_month', 'per_page' => '10']))
        ->assertInertia(fn ($page) => $page
            ->where('filters.per_page', 10)
            ->where('invoices.total', 12)
            ->has('invoices.data', 10)
            ->where('invoices.next_page_url', fn (string $url) => str_contains($url, 'overdue=1')
                && str_contains($url, 'currency=AED')
                && str_contains($url, 'period=this_month')
                && str_contains($url, 'per_page=10')));
});
