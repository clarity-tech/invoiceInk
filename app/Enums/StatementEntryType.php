<?php

namespace App\Enums;

/**
 * What a line of a customer statement records. The order of the cases is the
 * order lines dated the same day are listed in: an invoice and its payment on
 * one day read as billed, then paid.
 */
enum StatementEntryType: string
{
    case INVOICE = 'invoice';
    case PAYMENT = 'payment';
    case TDS = 'tds';

    public function label(): string
    {
        return __('documents.statement.entries.'.$this->value);
    }

    /** Where lines of the same date fall relative to each other. */
    public function sameDayOrder(): int
    {
        return match ($this) {
            self::INVOICE => 0,
            self::PAYMENT => 1,
            self::TDS => 2,
        };
    }
}
