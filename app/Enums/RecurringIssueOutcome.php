<?php

namespace App\Enums;

use App\Services\RecurringInvoiceIssuer;

/**
 * What one call to {@see RecurringInvoiceIssuer} did.
 */
enum RecurringIssueOutcome
{
    /** An invoice was created and linked to the cycle. */
    case Issued;

    /** A guard refused; the cycle waits for review with its reason. No invoice, no number. */
    case NeedsReview;

    /** The cycle was already issued or skipped; nothing was written. */
    case AlreadyRecorded;

    /** Nothing to issue: the profile is gone, not active, not due, or not auto-send. */
    case Unavailable;
}
