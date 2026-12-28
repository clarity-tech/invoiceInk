<?php

namespace App\ValueObjects;

use Illuminate\Contracts\Support\Arrayable;

/**
 * What a document says about one invoice's payment: the values to put in the
 * Record Payment form, why they were chosen, what to check, and the other
 * open invoices the document seems to pay. Nothing here is saved.
 *
 * @implements Arrayable<string, mixed>
 */
readonly class PaymentSuggestion implements Arrayable
{
    /**
     * @param  array{amount: int, tds_amount: int, tds_section: ?string, payment_date: ?string, payment_method: ?string, reference: ?string, notes: ?string}|null  $payment  null when nothing in the document is for this invoice
     * @param  list<string>  $warnings
     * @param  list<array{invoice_id: int, invoice_number: string, amount: ?int, currency: string, url: string, reason: string}>  $also
     * @param  int  $read  how many payments were found in the document
     */
    public function __construct(
        public ?array $payment,
        public ?string $reason,
        public array $warnings,
        public array $also,
        public int $read,
        public string $source,
    ) {}

    /**
     * @return array{payment: ?array<string, mixed>, reason: ?string, warnings: list<string>, also: list<array<string, mixed>>, read: int, source: string}
     */
    public function toArray(): array
    {
        return [
            'payment' => $this->payment,
            'reason' => $this->reason,
            'warnings' => $this->warnings,
            'also' => $this->also,
            'read' => $this->read,
            'source' => $this->source,
        ];
    }
}
