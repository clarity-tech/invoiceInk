<?php

use App\ValueObjects\SearchAmount;

it('reads an amount however it is grouped or prefixed', function (string $term, int $minorUnits, ?int $wholeUnits) {
    $amount = SearchAmount::fromTerm($term);

    expect($amount)->not->toBeNull()
        ->and($amount->minorUnits)->toBe($minorUnits)
        ->and($amount->wholeUnits)->toBe($wholeUnits);
})->with([
    'digits' => ['118000', 11800000, 118000],
    'Indian grouping' => ['1,18,000', 11800000, 118000],
    'Western grouping' => ['118,000', 11800000, 118000],
    'grouped with spaces' => ['1 18 000', 11800000, 118000],
    'two decimals' => ['1,18,000.00', 11800000, 118000],
    'one decimal' => ['99.5', 9950, null],
    'paise' => ['0.75', 75, null],
    'rupee sign' => ['₹1,18,000', 11800000, 118000],
    'Rs with a full stop' => ['Rs. 1,18,000', 11800000, 118000],
    'lower-case code' => ['inr 500', 50000, 500],
    'dirham code' => ['AED 26,250.50', 2625050, null],
    'Australian dollar sign' => ['A$1,200', 120000, 1200],
    'surrounding spaces' => ['  4500  ', 450000, 4500],
]);

it('does not read a term as an amount when it is not one', function (string $term) {
    expect(SearchAmount::fromTerm($term))->toBeNull();
})->with([
    'a document number' => ['INV-26001'],
    'a number with letters after it' => ['26001A'],
    'three decimals' => ['118.000'],
    'two decimal marks' => ['1.180.00'],
    'a trailing comma' => ['118000,'],
    'a currency code alone' => ['AED'],
    'empty' => [''],
    'a code that is not a currency' => ['GST 1800'],
    'too many digits for an invoice' => ['12345678901234'],
]);
