<?php

namespace App\ValueObjects;

use App\Currency;
use Carbon\CarbonImmutable;

/**
 * One payment read from a document, cleaned of anything the payment form
 * would refuse. What the document said is only ever a suggestion, so what
 * cannot be understood is dropped rather than repaired.
 */
readonly class ReceivedPayment
{
    /** The values of the Record Payment dialog's method list. */
    public const METHODS = ['bank_transfer', 'cash', 'cheque', 'upi', 'credit_card', 'paypal', 'other'];

    /**
     * @param  int  $amount  what arrived, in minor units
     * @param  int  $tdsAmount  withheld on top of it, in minor units
     * @param  list<InvoiceReference>  $invoices
     */
    public function __construct(
        public ?string $payer,
        public int $amount,
        public int $tdsAmount,
        public ?string $tdsSection,
        public ?Currency $currency,
        public ?string $date,
        public ?string $method,
        public ?string $reference,
        public ?string $narration,
        public array $invoices,
    ) {}

    /**
     * A line with no money in it is not a payment: a debit, a fee or a note
     * with no amount.
     *
     * @param  array<string, mixed>  $line  as PaymentReader::schema() describes it
     */
    public static function fromArray(array $line): ?self
    {
        $amount = Currency::minorUnitsFrom($line['amount'] ?? null) ?? 0;
        $tdsAmount = Currency::minorUnitsFrom($line['tds_amount'] ?? null) ?? 0;

        if ($amount + $tdsAmount <= 0) {
            return null;
        }

        $section = strtoupper(trim((string) ($line['tds_section'] ?? '')));
        $invoices = array_values(array_filter(array_map(
            InvoiceReference::fromArray(...),
            is_array($line['invoices'] ?? null) ? $line['invoices'] : [],
        )));

        return new self(
            self::text($line['payer'] ?? null, 255),
            $amount,
            $tdsAmount,
            $tdsAmount > 0 && preg_match('/^\d{3}[A-Z]{0,2}$/', $section) ? $section : null,
            Currency::tryFrom(strtoupper(trim((string) ($line['currency'] ?? '')))),
            self::date($line['date'] ?? null),
            in_array($line['method'] ?? null, self::METHODS, true) ? $line['method'] : null,
            self::text($line['reference'] ?? null, 255),
            self::text($line['narration'] ?? null, 200),
            $invoices,
        );
    }

    private static function text(mixed $value, int $limit): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : mb_substr($text, 0, $limit);
    }

    private static function date(mixed $value): ?string
    {
        $stated = trim((string) $value);
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $stated)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $stated)
            : null;

        return $date && $date->toDateString() === $stated ? $stated : null;
    }
}
