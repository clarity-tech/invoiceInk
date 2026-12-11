<?php

namespace App\Enums;

/**
 * Where one cycle of a recurring profile stands.
 */
enum OccurrenceStatus: string
{
    /**
     * Attempted and failed in a way worth retrying (an exchange rate not yet
     * published, a lock timeout). The schedule has not moved past it.
     */
    case Pending = 'pending';

    /**
     * Waiting for a person to Issue or Skip it. The reason says why.
     */
    case NeedsReview = 'needs_review';

    case Issued = 'issued';

    case Skipped = 'skipped';

    public function label(): string
    {
        return __("messages.recurring.occurrence_statuses.{$this->value}");
    }

    /**
     * Whether the cycle can still be issued (or skipped).
     */
    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::NeedsReview;
    }
}
