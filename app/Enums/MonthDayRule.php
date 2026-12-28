<?php

namespace App\Enums;

/**
 * Which day of the month a monthly or yearly schedule lands on. Ignored for
 * weekly schedules.
 */
enum MonthDayRule: string
{
    /**
     * The anchor's day, clamped to the month's length without overflowing:
     * 31 Jan, 28/29 Feb, 31 Mar.
     */
    case SameDay = 'same_day';

    /**
     * The last day of every month, whatever its length.
     */
    case LastDay = 'last_day';

    public function label(): string
    {
        return __("messages.recurring.month_day_rules.{$this->value}");
    }
}
