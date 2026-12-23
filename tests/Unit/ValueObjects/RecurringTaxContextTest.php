<?php

use App\Enums\Country;
use App\ValueObjects\RecurringTaxContext;

$saved = fn (array $overrides = []): RecurringTaxContext => RecurringTaxContext::fromArray(array_merge([
    'supplier_gstin_state' => '27',
    'customer_gst_treatment' => 'domestic',
    'currency' => 'INR',
    'billing_country' => 'IN',
    'billing_state' => 'Maharashtra',
    'billing_gstin_state' => '27',
    'place_of_supply' => '27',
    'series_id' => 4,
    'catalog_rates' => [1800],
], $overrides));

it('reports each field that decides tax, currency or numbering, before and after', function (string $field, string|int|null $after) use ($saved) {
    $before = $saved()->toArray()[$field];

    expect($saved()->diff($saved([$field => $after])))->toBe([
        $field => ['before' => $before, 'after' => $after],
    ]);
})->with([
    'supplier GSTIN state' => ['supplier_gstin_state', '29'],
    'GSTIN removed' => ['supplier_gstin_state', null],
    'customer GST treatment' => ['customer_gst_treatment', 'overseas'],
    'currency' => ['currency', 'USD'],
    'billing country' => ['billing_country', 'AE'],
    'billing state' => ['billing_state', 'Karnataka'],
    'customer GSTIN state' => ['billing_gstin_state', '29'],
    'place of supply' => ['place_of_supply', '29'],
    'numbering series' => ['series_id', 9],
]);

it('reports nothing when only the catalog rates differ', function () use ($saved) {
    expect($saved()->diff($saved(['catalog_rates' => [500]])))->toBe([]);
});

it('survives a round trip through the stored array', function () use ($saved) {
    expect(RecurringTaxContext::fromArray($saved()->toArray()))->toEqual($saved());
});

it('names the saved catalog rates the catalog no longer offers', function () use ($saved) {
    // GST 12% was in the catalog before the 2025 rate rationalisation.
    $context = $saved(['catalog_rates' => [1200, 1800]]);

    expect($context->ratesNoLongerInCatalog(Country::IN))->toBe([1200]);
});
