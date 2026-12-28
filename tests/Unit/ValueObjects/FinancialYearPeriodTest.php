<?php

use App\Enums\FinancialYearType;
use App\ValueObjects\FinancialYearPeriod;
use Carbon\CarbonImmutable;

it('names the financial year a date falls in', function (string $date, FinancialYearType $type, string $label, string $start, string $end) {
    $year = FinancialYearPeriod::containing(CarbonImmutable::parse($date), $type);

    expect($year->label())->toBe($label)
        ->and($year->start->toDateString())->toBe($start)
        ->and($year->end->toDateString())->toBe($end);
})->with([
    'April–March, first day' => ['2027-04-01', FinancialYearType::APRIL_MARCH, '2027-28', '2027-04-01', '2028-03-31'],
    'April–March, last day' => ['2027-03-31', FinancialYearType::APRIL_MARCH, '2026-27', '2026-04-01', '2027-03-31'],
    'April–March, January' => ['2027-01-15', FinancialYearType::APRIL_MARCH, '2026-27', '2026-04-01', '2027-03-31'],
    'April–March ending in a leap February' => ['2028-02-29', FinancialYearType::APRIL_MARCH, '2027-28', '2027-04-01', '2028-03-31'],
    'July–June' => ['2027-06-30', FinancialYearType::JULY_JUNE, '2026-27', '2026-07-01', '2027-06-30'],
    'October–September' => ['2027-10-01', FinancialYearType::OCTOBER_SEPTEMBER, '2027-28', '2027-10-01', '2028-09-30'],
    'January–December is one calendar year' => ['2027-06-15', FinancialYearType::JANUARY_DECEMBER, '2027', '2027-01-01', '2027-12-31'],
]);

it('answers from the date alone, so February 2027 still puts 15 Apr 2027 in FY 2027-28', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00:00'));

    $year = FinancialYearPeriod::containing(CarbonImmutable::parse('2027-04-15'), FinancialYearType::APRIL_MARCH);

    expect($year->label())->toBe('2027-28');
});

it('numbers the quarters from the start of the financial year', function (string $date, FinancialYearType $type, int $quarter) {
    $day = CarbonImmutable::parse($date);

    expect(FinancialYearPeriod::containing($day, $type)->quarterOf($day))->toBe($quarter);
})->with([
    'April is Q1' => ['2027-04-01', FinancialYearType::APRIL_MARCH, 1],
    'June is Q1' => ['2027-06-30', FinancialYearType::APRIL_MARCH, 1],
    'July is Q2' => ['2027-07-01', FinancialYearType::APRIL_MARCH, 2],
    'December is Q3' => ['2027-12-31', FinancialYearType::APRIL_MARCH, 3],
    'January is Q4' => ['2028-01-01', FinancialYearType::APRIL_MARCH, 4],
    'March is Q4' => ['2028-03-31', FinancialYearType::APRIL_MARCH, 4],
    'calendar year, February is Q1' => ['2027-02-14', FinancialYearType::JANUARY_DECEMBER, 1],
    'July–June, January is Q3' => ['2027-01-20', FinancialYearType::JULY_JUNE, 3],
]);
