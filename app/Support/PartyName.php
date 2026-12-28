<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Comparing the name of a customer or a payer, as people and banks write it.
 */
final class PartyName
{
    /** Words that say what kind of company it is, not which one. */
    private const LEGAL_FORMS = ['the', 'pvt', 'private', 'ltd', 'limited', 'llp', 'llc', 'inc', 'co', 'company', 'corp', 'corporation', 'fze', 'fzco', 'gmbh'];

    /** A bank cuts a long name short, so a word this long may be a start of another. */
    private const TRUNCATED_WORD = 4;

    /**
     * "Acme Pvt. Ltd." and "ACME Private Limited" are the same customer.
     */
    public static function normalize(?string $name): string
    {
        return implode(' ', self::words($name));
    }

    /**
     * Whether two names are the same party. Either may be the shorter one: a
     * bank writes "ACME INDUSTR" for "Acme Industries Pvt Ltd", and a payer
     * may be only "Acme". Every word of the shorter name has to be a word of
     * the longer one, or the start of one.
     */
    public static function same(?string $a, ?string $b): bool
    {
        $first = self::words($a);
        $second = self::words($b);

        if ($first === [] || $second === []) {
            return false;
        }

        [$short, $long] = count($first) <= count($second) ? [$first, $second] : [$second, $first];

        foreach ($short as $word) {
            $found = false;

            foreach ($long as $candidate) {
                if ($word === $candidate
                    || (strlen($word) >= self::TRUNCATED_WORD && str_starts_with($candidate, $word))) {
                    $found = true;

                    break;
                }
            }

            if (! $found) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private static function words(?string $name): array
    {
        $words = preg_split('/[^a-z0-9]+/', Str::lower((string) $name), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_diff($words, self::LEGAL_FORMS));
    }
}
