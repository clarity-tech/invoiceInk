<?php

namespace App\Services;

use App\Enums\FinancialYearType;
use App\ValueObjects\BillingPeriod;
use App\ValueObjects\FinancialYearPeriod;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Fills a recurring profile's placeholders for one cycle.
 *
 * Every token describes the billing period, never today: an invoice issued on
 * 1 January in arrears says "December" and last year. Competitors that read
 * the clock print the wrong month or year whenever a run is late or crosses a
 * year end. The text is rendered once, when the invoice is issued, and stored
 * on it, so it never changes afterwards.
 *
 * Tokens:
 * - `{month}`, `{year}`: the month name and year the period starts in
 * - `{period_start}`, `{period_end}`: "1 Dec 2026"
 * - `{period}`: "1 Dec 2026 – 31 Dec 2026"
 * - `{fy}`: the financial year the period starts in, "FY 2026-27"
 * - `{quarter}`: its quarter of that financial year, "Q3"
 */
class RecurringPlaceholderRenderer
{
    public const TOKENS = ['{month}', '{year}', '{period}', '{period_start}', '{period_end}', '{fy}', '{quarter}'];

    private const FINANCIAL_YEAR_TOKENS = ['{fy}', '{quarter}'];

    /**
     * @throws InvalidArgumentException when the text needs a financial year and none is given
     */
    public function render(?string $text, BillingPeriod $period, ?FinancialYearType $financialYear): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }

        $replacements = [
            '{month}' => $period->start->format('F'),
            '{year}' => $period->start->format('Y'),
            '{period_start}' => $this->date($period->start),
            '{period_end}' => $this->date($period->end),
            '{period}' => $this->date($period->start).' – '.$this->date($period->end),
        ];

        if ($this->usesFinancialYear($text)) {
            if ($financialYear === null) {
                throw new InvalidArgumentException('{fy} and {quarter} need the organization\'s financial year.');
            }

            $year = FinancialYearPeriod::containing($period->start, $financialYear);
            $replacements['{fy}'] = 'FY '.$year->label();
            $replacements['{quarter}'] = 'Q'.$year->quarterOf($period->start);
        }

        // strtr matches the longest token first, so {period} never eats {period_start}.
        return strtr($text, $replacements);
    }

    /**
     * Whether any of the texts needs the organization's financial year.
     */
    public function usesFinancialYear(?string ...$texts): bool
    {
        foreach ($texts as $text) {
            foreach (self::FINANCIAL_YEAR_TOKENS as $token) {
                if ($text !== null && str_contains($text, $token)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function date(CarbonImmutable $date): string
    {
        return $date->format('j M Y');
    }
}
