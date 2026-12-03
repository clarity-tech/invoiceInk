<?php

namespace App\ValueObjects;

use App\Models\Invoice;
use Illuminate\Contracts\Support\Arrayable;

/**
 * The terms a new document is prefilled with, and the number of the document
 * they were taken from. Without one they are the organization's saved
 * default, which may be empty. The array form is the shape both the create
 * form's defaults and the customer terms lookup use.
 *
 * @implements Arrayable<string, string|null>
 */
readonly class SuggestedTerms implements Arrayable
{
    public function __construct(
        public string $terms,
        public ?string $from = null,
    ) {}

    /**
     * A document's own terms, named as their source only when it has some.
     */
    public static function fromInvoice(Invoice $invoice): self
    {
        return new self($invoice->terms ?? '', filled($invoice->terms) ? $invoice->invoice_number : null);
    }

    /**
     * @return array{terms: string, terms_from: string|null}
     */
    public function toArray(): array
    {
        return [
            'terms' => $this->terms,
            'terms_from' => $this->from,
        ];
    }
}
