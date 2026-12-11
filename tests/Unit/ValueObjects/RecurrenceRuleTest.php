<?php

use App\Enums\BillingTiming;
use App\Enums\MonthDayRule;
use App\Enums\RecurrenceEnd;
use App\Enums\RecurrenceUnit;
use App\ValueObjects\RecurrenceRule;
use Carbon\CarbonImmutable;

it('lands every occurrence on the anchor plus whole intervals, never overflowing a short month', function (RecurrenceRule $rule, array $expected) {
    $actual = array_map(fn (int $index): string => $rule->dateFor($index)->toDateString(), array_keys($expected));

    expect(array_combine(array_keys($expected), $actual))->toBe($expected);
})->with([
    '31 Jan monthly, leap year' => [
        new RecurrenceRule(CarbonImmutable::parse('2028-01-31'), RecurrenceUnit::Month),
        ['2028-01-31', '2028-02-29', '2028-03-31', '2028-04-30', '2028-05-31'],
    ],
    '31 Jan monthly, normal year' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-01-31'), RecurrenceUnit::Month),
        ['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31'],
    ],
    '29 Feb monthly keeps the 29th after February' => [
        new RecurrenceRule(CarbonImmutable::parse('2028-02-29'), RecurrenceUnit::Month),
        [0 => '2028-02-29', 1 => '2028-03-29', 2 => '2028-04-29', 11 => '2029-01-29', 12 => '2029-02-28'],
    ],
    '30 Jan monthly clamps February only' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-01-30'), RecurrenceUnit::Month),
        ['2027-01-30', '2027-02-28', '2027-03-30'],
    ],
    'quarterly from 31 Aug' => [
        new RecurrenceRule(CarbonImmutable::parse('2026-08-31'), RecurrenceUnit::Month, 3),
        ['2026-08-31', '2026-11-30', '2027-02-28', '2027-05-31', '2027-08-31', '2027-11-30', '2028-02-29'],
    ],
    'half-yearly from 31 Aug' => [
        new RecurrenceRule(CarbonImmutable::parse('2026-08-31'), RecurrenceUnit::Month, 6),
        ['2026-08-31', '2027-02-28', '2027-08-31', '2028-02-29'],
    ],
    'last day of the month from mid-January' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-01-15'), RecurrenceUnit::Month, 1, MonthDayRule::LastDay),
        ['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'],
    ],
    'last day of the month across a leap February' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-12-31'), RecurrenceUnit::Month, 1, MonthDayRule::LastDay),
        ['2027-12-31', '2028-01-31', '2028-02-29', '2028-03-31'],
    ],
    'last day of February yearly' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-02-28'), RecurrenceUnit::Year, 1, MonthDayRule::LastDay),
        ['2027-02-28', '2028-02-29', '2029-02-28'],
    ],
    '29 Feb yearly returns to the 29th in the next leap year' => [
        new RecurrenceRule(CarbonImmutable::parse('2028-02-29'), RecurrenceUnit::Year),
        ['2028-02-29', '2029-02-28', '2030-02-28', '2031-02-28', '2032-02-29'],
    ],
    'weekly' => [
        new RecurrenceRule(CarbonImmutable::parse('2026-12-28'), RecurrenceUnit::Week),
        ['2026-12-28', '2027-01-04', '2027-01-11', '2027-01-18'],
    ],
    'every 2 weeks' => [
        new RecurrenceRule(CarbonImmutable::parse('2026-12-28'), RecurrenceUnit::Week, 2),
        ['2026-12-28', '2027-01-11', '2027-01-25', '2027-02-08'],
    ],
    'weekly ignores the last-day rule' => [
        new RecurrenceRule(CarbonImmutable::parse('2026-12-02'), RecurrenceUnit::Week, 1, MonthDayRule::LastDay),
        ['2026-12-02', '2026-12-09'],
    ],
    'custom: every 5 months' => [
        new RecurrenceRule(CarbonImmutable::parse('2026-10-31'), RecurrenceUnit::Month, 5),
        ['2026-10-31', '2027-03-31', '2027-08-31', '2028-01-31'],
    ],
    'custom: every 2 years' => [
        new RecurrenceRule(CarbonImmutable::parse('2026-04-01'), RecurrenceUnit::Year, 2),
        ['2026-04-01', '2028-04-01', '2030-04-01'],
    ],
]);

it('counts from the re-anchored date once the anchor offset moves', function () {
    $rule = new RecurrenceRule(CarbonImmutable::parse('2027-03-15'), RecurrenceUnit::Month, anchorOffset: 4);

    expect($rule->dateFor(4)->toDateString())->toBe('2027-03-15')
        ->and($rule->dateFor(5)->toDateString())->toBe('2027-04-15')
        ->and($rule->dateFor(3)->toDateString())->toBe('2027-02-15');
});

it('stops after N cycles, counting every index from the first', function (int $index, bool $included) {
    $rule = new RecurrenceRule(
        CarbonImmutable::parse('2027-01-01'),
        RecurrenceUnit::Month,
        endType: RecurrenceEnd::AfterCount,
        endAfterCount: 3,
    );

    expect($rule->includes($index))->toBe($included);
})->with([
    'first' => [0, true],
    'third' => [2, true],
    'fourth' => [3, false],
    'negative' => [-1, false],
]);

it('keeps counting an "after N" end across a re-anchor', function () {
    $rule = new RecurrenceRule(
        CarbonImmutable::parse('2027-06-20'),
        RecurrenceUnit::Month,
        endType: RecurrenceEnd::AfterCount,
        endAfterCount: 6,
        anchorOffset: 4,
    );

    expect(array_keys($rule->upcoming(4, 10)))->toBe([4, 5]);
});

it('stops on the end date, keeping a cycle that falls on it', function (string $endOn, array $expected) {
    $rule = new RecurrenceRule(
        CarbonImmutable::parse('2027-01-31'),
        RecurrenceUnit::Month,
        endType: RecurrenceEnd::OnDate,
        endOn: CarbonImmutable::parse($endOn),
    );

    expect(array_map(fn (CarbonImmutable $date) => $date->toDateString(), array_values($rule->upcoming(0, 12))))->toBe($expected);
})->with([
    'end on a cycle date' => ['2027-03-31', ['2027-01-31', '2027-02-28', '2027-03-31']],
    'end between cycles' => ['2027-03-30', ['2027-01-31', '2027-02-28']],
    'end before the first cycle' => ['2027-01-30', []],
]);

it('bills the period that starts on the date, in advance or the one before it in arrears', function (RecurrenceRule $rule, int $index, BillingTiming $timing, string $start, string $end) {
    $period = $rule->periodFor($index, $timing);

    expect($period->toArray())->toBe(['start' => $start, 'end' => $end]);
})->with([
    'monthly on the 1st, in advance' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-01-01'), RecurrenceUnit::Month), 0, BillingTiming::Advance, '2027-01-01', '2027-01-31',
    ],
    'monthly on the 1st, in arrears, first cycle bills the month before the anchor' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-01-01'), RecurrenceUnit::Month), 0, BillingTiming::Arrears, '2026-12-01', '2026-12-31',
    ],
    'monthly on the 1st, in arrears, April bills March' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-01-01'), RecurrenceUnit::Month), 3, BillingTiming::Arrears, '2027-03-01', '2027-03-31',
    ],
    'monthly on the 15th, in advance' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-01-15'), RecurrenceUnit::Month), 0, BillingTiming::Advance, '2027-01-15', '2027-02-14',
    ],
    'last day of the month, in arrears, bills that month' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-01-31'), RecurrenceUnit::Month, 1, MonthDayRule::LastDay), 2, BillingTiming::Arrears, '2027-03-01', '2027-03-31',
    ],
    'last day of the month, in advance, bills the next month' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-01-31'), RecurrenceUnit::Month, 1, MonthDayRule::LastDay), 0, BillingTiming::Advance, '2027-02-01', '2027-02-28',
    ],
    'the 31st under same-day reads as a month end' => [
        new RecurrenceRule(CarbonImmutable::parse('2028-01-31'), RecurrenceUnit::Month), 1, BillingTiming::Arrears, '2028-02-01', '2028-02-29',
    ],
    'quarterly on the 1st, in arrears' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-04-01'), RecurrenceUnit::Month, 3), 0, BillingTiming::Arrears, '2027-01-01', '2027-03-31',
    ],
    'weekly, in advance' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-01-04'), RecurrenceUnit::Week), 1, BillingTiming::Advance, '2027-01-11', '2027-01-17',
    ],
    'yearly on 31 Mar, in arrears, bills the financial year' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-03-31'), RecurrenceUnit::Year), 0, BillingTiming::Arrears, '2026-04-01', '2027-03-31',
    ],
]);

it('finds the first included date on or after a day, or none once the schedule has ended', function (RecurrenceRule $rule, string $date, int $fromIndex, ?int $expected) {
    expect($rule->firstIndexOnOrAfter(CarbonImmutable::parse($date), $fromIndex))->toBe($expected);
})->with([
    'the day itself is a cycle' => [new RecurrenceRule(CarbonImmutable::parse('2027-01-01'), RecurrenceUnit::Month), '2027-03-01', 0, 2],
    'between cycles' => [new RecurrenceRule(CarbonImmutable::parse('2027-01-01'), RecurrenceUnit::Month), '2027-03-02', 0, 3],
    'never before the starting index' => [new RecurrenceRule(CarbonImmutable::parse('2027-01-01'), RecurrenceUnit::Month), '2026-06-01', 2, 2],
    'weekly, years later' => [new RecurrenceRule(CarbonImmutable::parse('2027-01-04'), RecurrenceUnit::Week), '2031-01-06', 0, 209],
    'monthly on the 31st, years later' => [new RecurrenceRule(CarbonImmutable::parse('2027-01-31'), RecurrenceUnit::Month), '2031-03-01', 0, 50],
    'after the end' => [
        new RecurrenceRule(CarbonImmutable::parse('2027-01-01'), RecurrenceUnit::Month, endType: RecurrenceEnd::AfterCount, endAfterCount: 3),
        '2027-03-02', 0, null,
    ],
]);

it('refuses a schedule it cannot compute', function (Closure $build) {
    expect($build)->toThrow(InvalidArgumentException::class);
})->with([
    'zero interval' => [fn () => new RecurrenceRule(CarbonImmutable::parse('2027-01-01'), RecurrenceUnit::Month, 0)],
    'after N without N' => [fn () => new RecurrenceRule(CarbonImmutable::parse('2027-01-01'), RecurrenceUnit::Month, endType: RecurrenceEnd::AfterCount)],
    'on a date without the date' => [fn () => new RecurrenceRule(CarbonImmutable::parse('2027-01-01'), RecurrenceUnit::Month, endType: RecurrenceEnd::OnDate)],
]);
