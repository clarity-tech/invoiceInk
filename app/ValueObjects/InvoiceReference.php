<?php

namespace App\ValueObjects;

use App\Currency;
use Illuminate\Support\Str;

/**
 * An invoice a payment says it is for, as the document wrote it.
 */
readonly class InvoiceReference
{
    /**
     * @param  string  $number  as written
     * @param  string  $key  what it compares by: "INV-26001", "inv 26001" and "INV26001" are one
     * @param  int|null  $amount  in minor units, when the document allots one
     */
    public function __construct(
        public string $number,
        public string $key,
        public ?int $amount,
    ) {}

    public static function keyFor(string $number): string
    {
        return Str::upper((string) preg_replace('/[^A-Za-z0-9]/', '', $number));
    }

    public static function fromArray(mixed $reference): ?self
    {
        if (! is_array($reference)) {
            return null;
        }

        $number = trim((string) ($reference['number'] ?? ''));
        $key = self::keyFor($number);

        if ($key === '') {
            return null;
        }

        return new self(mb_substr($number, 0, 60), $key, Currency::minorUnitsFrom($reference['amount'] ?? null));
    }
}
