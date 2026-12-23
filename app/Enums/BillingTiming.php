<?php

namespace App\Enums;

/**
 * Which period an invoice bills for, and so which period its placeholders
 * describe: the one starting on the cycle (in advance) or the one just ended
 * (in arrears).
 */
enum BillingTiming: string
{
    case Advance = 'advance';
    case Arrears = 'arrears';

    public function label(): string
    {
        return __("messages.recurring.billing_timings.{$this->value}");
    }
}
