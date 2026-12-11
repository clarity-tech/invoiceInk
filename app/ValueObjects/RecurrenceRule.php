<?php

namespace App\ValueObjects;

use App\Enums\BillingTiming;
use App\Enums\MonthDayRule;
use App\Enums\RecurrenceEnd;
use App\Enums\RecurrenceUnit;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * When each cycle of a recurring invoice falls, and which period it bills.
 *
 * Every date is computed from the anchor, never from the previous date:
 * occurrence i falls on anchor + (i - anchorOffset) intervals. Chaining would
 * let a short month shift every later date (31 Jan, 28 Feb, 28 Mar...); from
 * the anchor, 31 Jan monthly gives 31 Jan, 28/29 Feb, 31 Mar.
 *
 * The anchor offset is the index the anchor stands for. A new schedule starts
 * at 0; re-anchoring sets it to the next index, so indexes keep counting up
 * across the change and an "after N" end still counts every cycle.
 *
 * All dates are midnight UTC.
 */
readonly class RecurrenceRule
{
    public CarbonImmutable $anchorOn;

    public RecurrenceUnit $unit;

    public int $intervalCount;

    public MonthDayRule $monthDayRule;

    public RecurrenceEnd $endType;

    public ?int $endAfterCount;

    public ?CarbonImmutable $endOn;

    public int $anchorOffset;

    public function __construct(
        CarbonImmutable $anchorOn,
        RecurrenceUnit $unit,
        int $intervalCount = 1,
        MonthDayRule $monthDayRule = MonthDayRule::SameDay,
        RecurrenceEnd $endType = RecurrenceEnd::Never,
        ?int $endAfterCount = null,
        ?CarbonImmutable $endOn = null,
        int $anchorOffset = 0,
    ) {
        if ($intervalCount < 1) {
            throw new InvalidArgumentException('A recurrence interval must be at least 1.');
        }

        if ($anchorOffset < 0) {
            throw new InvalidArgumentException('An anchor offset cannot be negative.');
        }

        if ($endType === RecurrenceEnd::AfterCount && ($endAfterCount === null || $endAfterCount < 1)) {
            throw new InvalidArgumentException('An "after N" schedule needs N of at least 1.');
        }

        if ($endType === RecurrenceEnd::OnDate && $endOn === null) {
            throw new InvalidArgumentException('An "on date" schedule needs an end date.');
        }

        $this->anchorOn = $anchorOn->utc()->startOfDay();
        $this->unit = $unit;
        $this->intervalCount = $intervalCount;
        // A week has no day of the month to choose.
        $this->monthDayRule = $unit === RecurrenceUnit::Week ? MonthDayRule::SameDay : $monthDayRule;
        $this->endType = $endType;
        $this->endAfterCount = $endType === RecurrenceEnd::AfterCount ? $endAfterCount : null;
        $this->endOn = $endType === RecurrenceEnd::OnDate ? $endOn->utc()->startOfDay() : null;
        $this->anchorOffset = $anchorOffset;
    }

    /**
     * The date of occurrence $index, whether or not the schedule still
     * includes it. Indexes before the anchor offset give the dates the current
     * anchor implies, which is what a period in arrears needs.
     *
     * With the last-day rule the occurrence is the last day of the month the
     * anchor's month plus the intervals lands on, so occurrence 0 is the end
     * of the anchor's month.
     */
    public function dateFor(int $index): CarbonImmutable
    {
        $steps = ($index - $this->anchorOffset) * $this->intervalCount;

        return match ($this->unit) {
            RecurrenceUnit::Week => $this->anchorOn->addWeeks($steps),
            RecurrenceUnit::Month => $this->monthDayRule === MonthDayRule::LastDay
                ? $this->anchorOn->startOfMonth()->addMonths($steps)->endOfMonth()->startOfDay()
                : $this->anchorOn->addMonthsNoOverflow($steps),
            RecurrenceUnit::Year => $this->monthDayRule === MonthDayRule::LastDay
                ? $this->anchorOn->startOfMonth()->addYears($steps)->endOfMonth()->startOfDay()
                : $this->anchorOn->addYearsNoOverflow($steps),
        };
    }

    /**
     * Whether occurrence $index is part of the schedule: not negative and not
     * past the end.
     */
    public function includes(int $index): bool
    {
        if ($index < 0) {
            return false;
        }

        return match ($this->endType) {
            RecurrenceEnd::Never => true,
            RecurrenceEnd::AfterCount => $index < $this->endAfterCount,
            RecurrenceEnd::OnDate => $this->dateFor($index)->lte($this->endOn),
        };
    }

    /**
     * The period occurrence $index bills: the one starting with it (in
     * advance) or the one ending with it (in arrears).
     *
     * A schedule on the 1st reads as "the period starts on the date": in
     * arrears, 1 Apr bills 1–31 March. A month-end schedule (the last-day
     * rule, or the 31st, which lands on every month's last day) reads as "the
     * period ends on the date": in arrears, 31 Mar bills 1–31 March, and in
     * advance it bills April.
     */
    public function periodFor(int $index, BillingTiming $timing): BillingPeriod
    {
        return match ($timing) {
            BillingTiming::Advance => new BillingPeriod(
                $this->periodStartFor($index),
                $this->periodStartFor($index + 1)->subDay(),
            ),
            BillingTiming::Arrears => new BillingPeriod(
                $this->periodStartFor($index - 1),
                $this->periodStartFor($index)->subDay(),
            ),
        };
    }

    /**
     * The first index from $fromIndex on whose date is on or after $date, or
     * null when the schedule ends first.
     */
    public function firstIndexOnOrAfter(CarbonImmutable $date, int $fromIndex): ?int
    {
        $date = $date->utc()->startOfDay();
        $index = max(0, $fromIndex);

        // Jump close to the date, staying behind it, then walk forward. A
        // weekly schedule paused for years would otherwise walk every week.
        $behind = $this->dateFor($index);

        if ($behind->lt($date)) {
            $approxDays = match ($this->unit) {
                RecurrenceUnit::Week => 7,
                RecurrenceUnit::Month => 28,
                RecurrenceUnit::Year => 365,
            } * $this->intervalCount;
            $index += max(0, intdiv((int) $behind->diffInDays($date), $approxDays) - 1);

            while ($index > $fromIndex && $this->dateFor($index)->gte($date)) {
                $index--;
            }
        }

        while ($this->includes($index)) {
            if ($this->dateFor($index)->gte($date)) {
                return $index;
            }

            $index++;
        }

        return null;
    }

    /**
     * Up to $limit dates the schedule still includes, keyed by index.
     *
     * @return array<int, CarbonImmutable>
     */
    public function upcoming(int $fromIndex, int $limit): array
    {
        $dates = [];

        for ($index = max(0, $fromIndex); count($dates) < $limit && $this->includes($index); $index++) {
            $dates[$index] = $this->dateFor($index);
        }

        return $dates;
    }

    /**
     * The same schedule with occurrence $anchorOffset moved to $anchorOn.
     */
    public function reanchored(CarbonImmutable $anchorOn, int $anchorOffset): self
    {
        return new self(
            $anchorOn,
            $this->unit,
            $this->intervalCount,
            $this->monthDayRule,
            $this->endType,
            $this->endAfterCount,
            $this->endOn,
            $anchorOffset,
        );
    }

    private function periodStartFor(int $index): CarbonImmutable
    {
        $date = $this->dateFor($index);

        return $this->endsPeriods() ? $date->addDay() : $date;
    }

    /**
     * Whether every date is a month end. True for the last-day rule, and for
     * the 31st under the same-day rule, which no-overflow clamps to every
     * month's last day.
     */
    private function endsPeriods(): bool
    {
        if ($this->unit === RecurrenceUnit::Week) {
            return false;
        }

        return $this->monthDayRule === MonthDayRule::LastDay || $this->anchorOn->day === 31;
    }
}
