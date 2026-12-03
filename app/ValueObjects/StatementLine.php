<?php

namespace App\ValueObjects;

use App\Enums\StatementEntryType;
use Carbon\CarbonImmutable;

/**
 * One line of a customer statement: an invoice the customer was billed (a
 * debit) or something that settled one (a credit), and the balance after it.
 * Amounts are integer minor units of the statement's currency.
 */
readonly class StatementLine
{
    public function __construct(
        public CarbonImmutable $date,
        public StatementEntryType $type,
        /** The invoice the line belongs to. */
        public string $invoiceNumber,
        public string $details,
        public int $debit,
        public int $credit,
        public int $balance,
    ) {}
}
