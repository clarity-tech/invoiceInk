<?php

namespace App\Exceptions;

use App\Services\RecurringInvoiceIssuer;
use App\ValueObjects\RecurringGuardFailure;
use RuntimeException;

/**
 * Thrown inside {@see RecurringInvoiceIssuer} once an invoice exists but turns
 * out not to be the one the profile asked for (another series, another
 * currency). Throwing rolls the invoice and its number back; the issuer then
 * sends the cycle to review with this failure. Never leaves the issuer.
 */
class RecurringIssueRefused extends RuntimeException
{
    public function __construct(public readonly RecurringGuardFailure $failure)
    {
        parent::__construct("Recurring cycle refused: {$failure->reason->value}.");
    }
}
