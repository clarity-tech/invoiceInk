<?php

namespace App\Ai\Tools;

use App\Enums\FinancialYearType;
use App\Services\DashboardFigures;
use Illuminate\Support\Carbon;
use Laravel\Ai\Tools\Request;

/**
 * The periods the tax and item lookups offer: the dashboard's, and the ones a
 * return is filed by. "Financial year" is the organization's own.
 */
trait PicksPeriod
{
    private const PERIODS = [
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'this_quarter' => 'This quarter',
        'last_quarter' => 'Last quarter',
        'this_year' => 'This calendar year',
        'this_financial_year' => 'This financial year',
        'last_financial_year' => 'Last financial year',
        'all_time' => 'All time',
    ];

    /**
     * @return array{key: string, label: string, start: Carbon, end: Carbon}
     */
    protected function period(Request $request, string $default): array
    {
        $key = (string) $request->string('period');
        $key = array_key_exists($key, self::PERIODS) ? $key : $default;

        $range = match ($key) {
            'last_quarter' => [
                'start' => now()->startOfQuarter()->subQuarterNoOverflow(),
                'end' => now()->startOfQuarter()->subDay()->endOfDay(),
            ],
            'this_financial_year' => $this->financialYear(0),
            'last_financial_year' => $this->financialYear(1),
            default => app(DashboardFigures::class)->range($key),
        };

        return ['key' => $key, 'label' => self::PERIODS[$key], ...$range];
    }

    /**
     * @return array{start: Carbon, end: Carbon}
     */
    private function financialYear(int $yearsBack): array
    {
        $month = ($this->run->organization->financial_year_type ?? FinancialYearType::APRIL_MARCH)->getStartMonth();
        $year = (now()->month >= $month ? now()->year : now()->year - 1) - $yearsBack;
        $start = Carbon::create($year, $month, 1);

        return ['start' => $start, 'end' => $start->copy()->addYear()->subDay()->endOfDay()];
    }
}
