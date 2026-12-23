<?php

namespace App\Mcp\Concerns;

use App\Currency;

/**
 * An amount the way every tool sends one: "{key}_cents", the integer to do
 * arithmetic on, and "{key}", the same amount formatted for display.
 */
trait FormatsMoney
{
    /**
     * @return array<string, int|string|null> both null when the amount is unknown
     */
    protected function money(string $key, ?int $minorUnits, Currency $currency): array
    {
        return [
            "{$key}_cents" => $minorUnits,
            $key => $minorUnits === null ? null : $currency->formatAmount($minorUnits),
        ];
    }
}
