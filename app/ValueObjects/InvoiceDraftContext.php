<?php

namespace App\ValueObjects;

use App\Currency;
use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Support\Str;

/**
 * What the person drafting told the AI the document is for: an existing
 * customer, and optionally one of their past invoices to start from.
 *
 * The customer's recent invoices go into the prompt as reference, each line
 * under an opaque id. The map from those ids to the stored prices stays here,
 * on the server, so a price reused from history is always the one in the
 * database and never one the AI typed.
 */
readonly class InvoiceDraftContext
{
    /**
     * @param  list<Invoice>  $history  the customer's recent documents, newest first, without the template
     * @param  array<string, DraftReferenceLine>  $references  keyed by id, template lines first
     */
    public function __construct(
        public Customer $customer,
        public Currency $currency,
        public ?Invoice $template,
        public array $history,
        public array $references,
    ) {}

    /**
     * The line an id names, or null for an id that was never handed out.
     */
    public function reference(mixed $id): ?DraftReferenceLine
    {
        return $this->references[Str::upper(trim((string) $id))] ?? null;
    }

    /**
     * The reference data for the prompt, as tagged blocks the drafter's
     * instructions describe and tell it to treat as data.
     */
    public function toPrompt(): string
    {
        $sections = [
            'The customer is '.$this->text($this->customer->name).". Amounts below are in {$this->currency->value}, before tax.",
        ];

        if ($this->template) {
            $sections[] = "<template_invoice>\n{$this->describe($this->template)}\n</template_invoice>";
        }

        if ($this->history !== []) {
            $sections[] = "<reference_invoices>\n"
                .implode("\n\n", array_map($this->describe(...), $this->history))
                ."\n</reference_invoices>";
        }

        return implode("\n\n", $sections);
    }

    private function describe(Invoice $invoice): string
    {
        $heading = Str::ucfirst($invoice->type).' '.$this->text($invoice->invoice_number)
            .($invoice->issued_at ? ', issued '.$invoice->issued_at->toDateString() : '')
            .(filled($invoice->subject) ? ': '.$this->text($invoice->subject) : '');

        $lines = array_map(
            fn (DraftReferenceLine $line): string => implode(' | ', array_filter([
                $line->id,
                $this->text($line->description),
                $line->sacCode === null ? null : 'SAC '.$this->text($line->sacCode),
                "quantity {$line->quantity}",
                'unit price '.number_format($line->unitPrice / 100, 2, '.', ''),
                $line->taxRate === null ? null : 'tax '.rtrim(rtrim(number_format($line->taxRate / 100, 2, '.', ''), '0'), '.').'%',
            ], fn (?string $part): bool => $part !== null)),
            array_values(array_filter($this->references, fn (DraftReferenceLine $line): bool => $line->invoiceId === $invoice->id)),
        );

        return implode("\n", [$heading, ...$lines]);
    }

    /**
     * Stored text on one line, unable to open or close a tag. Only angle
     * brackets are escaped: an ampersand cannot end the block, and "&amp;"
     * would come back in the drafted descriptions.
     */
    private function text(?string $value): string
    {
        $flat = trim((string) preg_replace('/\s+/', ' ', (string) $value));

        return str_replace(['<', '>'], ['&lt;', '&gt;'], $flat);
    }
}
