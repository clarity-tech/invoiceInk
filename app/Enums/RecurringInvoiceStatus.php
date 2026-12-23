<?php

namespace App\Enums;

enum RecurringInvoiceStatus: string
{
    case Active = 'active';
    case Paused = 'paused';

    /**
     * Ended by the owner, or because the schedule ran out. Nothing further is
     * issued; cycles already waiting for review can still be issued or skipped.
     */
    case Ended = 'ended';

    public function label(): string
    {
        return __("messages.recurring.statuses.{$this->value}");
    }
}
