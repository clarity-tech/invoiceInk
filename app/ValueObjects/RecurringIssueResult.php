<?php

namespace App\ValueObjects;

use App\Enums\RecurringIssueOutcome;
use App\Models\Invoice;
use App\Models\RecurringInvoiceOccurrence;

/**
 * The outcome of asking the issuer for a cycle, with the cycle and invoice it
 * concerns.
 */
readonly class RecurringIssueResult
{
    public function __construct(
        public RecurringIssueOutcome $outcome,
        public ?RecurringInvoiceOccurrence $occurrence = null,
        public ?Invoice $invoice = null,
        public ?RecurringGuardFailure $failure = null,
    ) {}

    public static function issued(RecurringInvoiceOccurrence $occurrence, Invoice $invoice): self
    {
        return new self(RecurringIssueOutcome::Issued, $occurrence, $invoice);
    }

    public static function needsReview(RecurringInvoiceOccurrence $occurrence, RecurringGuardFailure $failure): self
    {
        return new self(RecurringIssueOutcome::NeedsReview, $occurrence, failure: $failure);
    }

    public static function alreadyRecorded(RecurringInvoiceOccurrence $occurrence): self
    {
        return new self(RecurringIssueOutcome::AlreadyRecorded, $occurrence);
    }

    public static function unavailable(): self
    {
        return new self(RecurringIssueOutcome::Unavailable);
    }
}
