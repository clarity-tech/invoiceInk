<?php

namespace App\ValueObjects;

use App\Models\Invoice;

/**
 * What the cash payments on a foreign-currency invoice came to in the
 * organization's currency, from {@see Invoice::paymentValuation()}.
 *
 * Every figure is in the organization's currency, in minor units, and counts
 * the cash only. TDS is not here: the bank never credited it, so there is
 * nothing to record about it and nothing to gain or lose on it.
 *
 * A payment with no amount recorded is valued at the invoice's rate in both
 * figures, so it adds exactly the same to each and never to the difference.
 * Unless the invoice has no rate worth valuing it at, when it adds nothing to
 * either: `received` is then only what was recorded, `atIssueRate` is zero
 * and there is no difference.
 */
readonly class PaymentValuation
{
    public function __construct(
        /** What the payments are worth: the amount credited where recorded, else the cash at the invoice's rate (nothing, when the invoice has no comparable rate). */
        public int $received,
        /** The same payments, every one valued at the invoice's rate; zero when the invoice has no comparable rate. */
        public int $atIssueRate,
        /** Payments that have the amount credited recorded. */
        public int $recordedCount,
        /** Payments with cash that do not, and so stand in at the invoice's rate. */
        public int $unrecordedCount,
        /** Whether the invoice's rate is a real one to compare against; see Invoice::hasComparableExchangeRate(). */
        public bool $hasComparableRate,
    ) {}

    /**
     * Exchange gain (positive) or loss (negative) against the issue-date
     * value, or null when the invoice's rate cannot be compared with.
     */
    public function difference(): ?int
    {
        return $this->hasComparableRate ? $this->received - $this->atIssueRate : null;
    }

    /** Whether any payment's amount credited is recorded, so there is something to say. */
    public function hasRecorded(): bool
    {
        return $this->recordedCount > 0;
    }
}
