<?php

namespace App\Enums;

/**
 * Why a cycle is waiting for review or was skipped. The specifics (what
 * changed, which address dropped off) live in the occurrence's `reason_detail`.
 */
enum OccurrenceReason: string
{
    /** Ask-me-first profile: the cycle is due and waits for the owner. */
    case AwaitingApproval = 'awaiting_approval';

    /** Older than the auto-send grace window. Missed cycles are never backfilled. */
    case Missed = 'missed';

    /** No exchange rate could be found within the grace window. */
    case ExchangeRateUnavailable = 'exchange_rate_unavailable';

    /** The organization is archived or has not finished setup. */
    case OrganizationIncomplete = 'organization_incomplete';

    /** The organization location is archived, which would silently drop the GST split. */
    case OrganizationLocationArchived = 'organization_location_archived';

    case CustomerArchived = 'customer_archived';

    /** The billing or shipping location is archived or no longer the customer's. */
    case CustomerLocationArchived = 'customer_location_archived';

    /** The text uses {fy} or {quarter} and the organization has no financial year set. */
    case FinancialYearMissing = 'financial_year_missing';

    /** The numbering series is gone, inactive, or cannot number this invoice. */
    case NumberingUnavailable = 'numbering_unavailable';

    /** Something that decides tax, currency or numbering changed since the profile was saved. */
    case TaxContextChanged = 'tax_context_changed';

    /** Auto-send: a stored recipient is no longer one of the customer's addresses. */
    case RecipientsChanged = 'recipients_changed';

    /** Auto-send: nobody to email. */
    case NoRecipients = 'no_recipients';

    /** Auto-send: a catalog GST rate the items use has since left the catalog. */
    case RateChanged = 'rate_changed';

    /** A rendered placeholder pushed a field past what an invoice can hold. */
    case TextTooLong = 'text_too_long';

    /** Skipped because the profile was paused over that date. */
    case Paused = 'paused';

    /** Skipped by a person. */
    case SkippedByUser = 'skipped_by_user';

    public function label(): string
    {
        return __("messages.recurring.occurrence_reasons.{$this->value}");
    }
}
