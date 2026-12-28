<?php

namespace App\ValueObjects;

/**
 * A payment read from a document that could be for one invoice, and how
 * sure its matching is.
 */
readonly class PaymentMatch
{
    public const REFERENCE = 'reference';

    public const PAYER_AND_AMOUNT = 'payer_and_amount';

    public const PAYER_AND_TDS = 'payer_and_tds';

    public const PAYER = 'payer';

    public const AMOUNT_ONLY = 'amount_only';

    /**
     * @param  int  $amount  to record on the invoice, in minor units
     * @param  int  $tdsAmount  to record with it
     * @param  list<string>  $warnings  found while matching, to show with the rest
     */
    public function __construct(
        public ReceivedPayment $payment,
        public string $basis,
        public int $amount,
        public int $tdsAmount,
        public ?string $tdsSection,
        public string $reason,
        public array $warnings = [],
    ) {}

    /** Higher is surer; the payment with the highest is the one suggested. */
    public function rank(): int
    {
        return match ($this->basis) {
            self::REFERENCE => 4,
            self::PAYER_AND_AMOUNT, self::PAYER_AND_TDS => 3,
            self::PAYER => 2,
            default => 1,
        };
    }
}
