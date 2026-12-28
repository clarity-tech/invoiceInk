<?php

namespace App\ValueObjects;

use App\Enums\FinancialYearType;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The financial year a date falls in, worked out from that date alone.
 *
 * {@see FinancialYearType::getFinancialYearStartDate()} also looks at today's
 * month, so it answers wrongly for any date in another part of the year: asked
 * in February about April, it returns the year before. Recurring invoices name
 * the financial year of a billing period that can be months away from today,
 * so this never reads the clock.
 *
 * The start month comes from the financial year type, which is what invoice
 * numbering uses, so `{fy}` in the text and `{FY}` in the number agree.
 */
readonly class FinancialYearPeriod
{
    public function __construct(
        public CarbonImmutable $start,
        public CarbonImmutable $end,
    ) {}

    public static function containing(CarbonInterface $date, FinancialYearType $type): self
    {
        $startMonth = $type->getStartMonth();
        $startYear = $date->month >= $startMonth ? $date->year : $date->year - 1;

        $start = CarbonImmutable::create($startYear, $startMonth, 1, 0, 0, 0, 'UTC');

        return new self($start, $start->addYear()->subDay());
    }

    /**
     * "2026-27" for a year that crosses into the next calendar year, "2026"
     * for a January–December one.
     */
    public function label(): string
    {
        if ($this->start->year === $this->end->year) {
            return (string) $this->start->year;
        }

        return $this->start->year.'-'.$this->end->format('y');
    }

    /**
     * The quarter of this financial year a date falls in, 1 to 4. Under
     * April–March, Q1 is April to June.
     */
    public function quarterOf(CarbonInterface $date): int
    {
        $monthsIn = ($date->year - $this->start->year) * 12 + ($date->month - $this->start->month);

        return intdiv($monthsIn, 3) + 1;
    }
}
