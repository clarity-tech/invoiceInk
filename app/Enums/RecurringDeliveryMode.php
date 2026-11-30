<?php

namespace App\Enums;

/**
 * What happens when a cycle comes due.
 */
enum RecurringDeliveryMode: string
{
    /**
     * Ask me first. The cycle waits for the owner to Issue or Skip it, and no
     * invoice or number exists until they do.
     */
    case Review = 'review';

    /**
     * The invoice is created and emailed to the stored recipients by itself.
     */
    case AutoSend = 'auto_send';

    public function label(): string
    {
        return __("messages.recurring.delivery_modes.{$this->value}");
    }
}
