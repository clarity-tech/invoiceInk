<?php

use App\Enums\BillingTiming;
use App\Enums\FinancialYearType;
use App\Enums\RecurrenceUnit;
use App\Services\RecurringPlaceholderRenderer;
use App\ValueObjects\BillingPeriod;
use App\ValueObjects\RecurrenceRule;
use Carbon\CarbonImmutable;

$period = fn (string $start, string $end): BillingPeriod => new BillingPeriod(CarbonImmutable::parse($start), CarbonImmutable::parse($end));

it('says December of the previous year on a January invoice in arrears', function () {
    $rule = new RecurrenceRule(CarbonImmutable::parse('2027-01-01'), RecurrenceUnit::Month);

    $text = (new RecurringPlaceholderRenderer)->render(
        'Retainer for {month} {year}',
        $rule->periodFor(0, BillingTiming::Arrears),
        FinancialYearType::APRIL_MARCH,
    );

    expect($text)->toBe('Retainer for December 2026');
});

it('describes the billing period, not the day it is rendered', function () use ($period) {
    $this->travelTo(CarbonImmutable::parse('2027-06-18 08:30:00'));

    $text = (new RecurringPlaceholderRenderer)->render('{month} {year}', $period('2027-01-01', '2027-01-31'), null);

    expect($text)->toBe('January 2027');
});

it('fills every token', function (string $template, string $expected) use ($period) {
    $text = (new RecurringPlaceholderRenderer)->render($template, $period('2026-12-01', '2026-12-31'), FinancialYearType::APRIL_MARCH);

    expect($text)->toBe($expected);
})->with([
    'month' => ['{month}', 'December'],
    'year' => ['{year}', '2026'],
    'period start' => ['{period_start}', '1 Dec 2026'],
    'period end' => ['{period_end}', '31 Dec 2026'],
    'period' => ['{period}', '1 Dec 2026 – 31 Dec 2026'],
    'financial year' => ['{fy}', 'FY 2026-27'],
    'quarter' => ['{quarter}', 'Q3'],
    'several, repeated' => ['{quarter} {fy}: {month}, {month}', 'Q3 FY 2026-27: December, December'],
    'unknown tokens are left alone' => ['{day} {MONTH}', '{day} {MONTH}'],
]);

it('takes the financial year and quarter from where the period starts', function () use ($period) {
    // In arrears on 1 April, the period is March: still FY 2026-27, Q4.
    $text = (new RecurringPlaceholderRenderer)->render('{fy} {quarter}', $period('2027-03-01', '2027-03-31'), FinancialYearType::APRIL_MARCH);

    expect($text)->toBe('FY 2026-27 Q4');
});

it('refuses {fy} and {quarter} without a financial year', function (string $template) use ($period) {
    expect(fn () => (new RecurringPlaceholderRenderer)->render($template, $period('2026-12-01', '2026-12-31'), null))
        ->toThrow(InvalidArgumentException::class);
})->with(['{fy}', '{quarter}']);

it('leaves empty text empty', function (?string $text) use ($period) {
    expect((new RecurringPlaceholderRenderer)->render($text, $period('2026-12-01', '2026-12-31'), null))->toBe($text);
})->with([null, '']);
