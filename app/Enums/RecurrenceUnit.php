<?php

namespace App\Enums;

/**
 * The unit a recurring schedule counts in. Weekly and fortnightly are a week
 * with an interval of 1 or 2; quarterly and half-yearly are 3 or 6 months.
 */
enum RecurrenceUnit: string
{
    case Week = 'week';
    case Month = 'month';
    case Year = 'year';

    public function label(): string
    {
        return __("messages.recurring.units.{$this->value}");
    }
}
