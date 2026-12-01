<?php

namespace App\ValueObjects;

/**
 * One line of a customer's past invoice, offered to the AI as reference under
 * an opaque id such as "R3". The id is all the AI ever returns: the price, tax
 * rate and code are read back from here, never from what the AI typed.
 */
readonly class DraftReferenceLine
{
    public function __construct(
        public string $id,
        public int $invoiceId,
        public string $invoiceNumber,
        public string $description,
        public ?string $sacCode,
        public int $quantity,
        public int $unitPrice,
        public ?int $taxRate,
    ) {}
}
