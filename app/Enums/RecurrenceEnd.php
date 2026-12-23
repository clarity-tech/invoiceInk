<?php

namespace App\Enums;

/**
 * When a recurring schedule stops.
 */
enum RecurrenceEnd: string
{
    case Never = 'never';

    /**
     * After a number of cycles. Every cycle counts, skipped ones included, so
     * the last date is known from the schedule alone.
     */
    case AfterCount = 'after_count';

    /**
     * No cycle falls after the end date.
     */
    case OnDate = 'on_date';

    public function label(): string
    {
        return __("messages.recurring.ends.{$this->value}");
    }
}
