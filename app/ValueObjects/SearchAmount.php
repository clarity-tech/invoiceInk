<?php

namespace App\ValueObjects;

use App\Currency;

/**
 * A list search term read as an amount of money, so that typing "1,18,000"
 * finds the document whose total is ₹1,18,000.00.
 *
 * The rules are narrow on purpose, so that a document number is never taken
 * for an amount:
 *
 * - The term may start with one currency symbol or code: ₹, Rs, AED, $, USD
 *   and so on.
 * - Commas and spaces between digits are grouping and are dropped, whatever
 *   the grouping. Indian "1,18,000" and Western "118,000" both read as 118000.
 * - A full stop is the decimal mark, with at most two digits after it.
 * - Anything else (a letter, a second full stop, a third decimal) means the
 *   term is not an amount, and it is searched as text only.
 *
 * Totals are stored in the currency's minor unit, so 118000 is compared as
 * 11800000 paise. Yen has no minor unit and is stored whole (akaunting's JPY
 * has a subunit of 1), so yen documents are compared on the whole number
 * instead, and only when the term has no fraction.
 */
readonly class SearchAmount
{
    private function __construct(
        /** The amount in hundredths: what every currency but yen stores. */
        public int $minorUnits,
        /** The amount in whole units when it has no fraction, for yen. */
        public ?int $wholeUnits,
    ) {}

    public static function fromTerm(string $term): ?self
    {
        $number = preg_replace(self::currencyPrefixPattern(), '', trim($term), 1);
        $number = preg_replace('/(?<=\d)[,\s]+(?=\d)/u', '', (string) $number);

        // Thirteen whole digits keep the conversion to hundredths well inside
        // a 64-bit integer; no invoice total comes near it.
        if (! preg_match('/^(\d{1,13})(?:\.(\d{1,2}))?$/', (string) $number, $matches)) {
            return null;
        }

        $whole = (int) $matches[1];
        $fraction = (int) str_pad($matches[2] ?? '', 2, '0');

        return new self($whole * 100 + $fraction, $fraction === 0 ? $whole : null);
    }

    /**
     * One leading symbol or code from the supported currencies, plus "Rs",
     * which is how rupees are usually typed. Longest first, so "A$" is taken
     * whole rather than leaving an "A" in front of the number.
     */
    private static function currencyPrefixPattern(): string
    {
        $prefixes = collect(Currency::cases())
            ->flatMap(fn (Currency $currency): array => [$currency->symbol(), $currency->value])
            ->push('Rs.', 'Rs')
            ->unique()
            ->sortByDesc(fn (string $prefix): int => mb_strlen($prefix))
            ->map(fn (string $prefix): string => preg_quote($prefix, '/'))
            ->implode('|');

        return '/^(?:'.$prefixes.')\s*/iu';
    }
}
