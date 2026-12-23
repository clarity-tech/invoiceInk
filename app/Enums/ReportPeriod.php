<?php

namespace App\Enums;

use App\Models\Organization;
use App\Services\DashboardFigures;
use Illuminate\Support\Carbon;

/**
 * The periods a figure can be asked for: the dashboard's, and the ones a tax
 * return is filed by. "Financial year" is the organization's own.
 */
enum ReportPeriod: string
{
    case THIS_MONTH = 'this_month';
    case LAST_MONTH = 'last_month';
    case THIS_QUARTER = 'this_quarter';
    case LAST_QUARTER = 'last_quarter';
    case THIS_YEAR = 'this_year';
    case THIS_FINANCIAL_YEAR = 'this_financial_year';
    case LAST_FINANCIAL_YEAR = 'last_financial_year';
    case ALL_TIME = 'all_time';

    public function label(): string
    {
        return match ($this) {
            self::THIS_MONTH => 'This month',
            self::LAST_MONTH => 'Last month',
            self::THIS_QUARTER => 'This quarter',
            self::LAST_QUARTER => 'Last quarter',
            self::THIS_YEAR => 'This calendar year',
            self::THIS_FINANCIAL_YEAR => 'This financial year',
            self::LAST_FINANCIAL_YEAR => 'Last financial year',
            self::ALL_TIME => 'All time',
        };
    }

    /**
     * The first and last moment of the period, as of today.
     *
     * @return array{start: Carbon, end: Carbon}
     */
    public function range(Organization $organization): array
    {
        return match ($this) {
            self::LAST_QUARTER => [
                'start' => now()->startOfQuarter()->subQuarterNoOverflow(),
                'end' => now()->startOfQuarter()->subDay()->endOfDay(),
            ],
            self::THIS_FINANCIAL_YEAR => self::financialYear($organization, 0),
            self::LAST_FINANCIAL_YEAR => self::financialYear($organization, 1),
            default => app(DashboardFigures::class)->range($this->value),
        };
    }

    /**
     * @return array{start: Carbon, end: Carbon}
     */
    private static function financialYear(Organization $organization, int $yearsBack): array
    {
        $month = ($organization->financial_year_type ?? FinancialYearType::APRIL_MARCH)->getStartMonth();
        $year = (now()->month >= $month ? now()->year : now()->year - 1) - $yearsBack;
        $start = Carbon::create($year, $month, 1);

        return ['start' => $start, 'end' => $start->copy()->addYear()->subDay()->endOfDay()];
    }
}
