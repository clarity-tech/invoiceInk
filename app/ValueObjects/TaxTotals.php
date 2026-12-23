<?php

namespace App\ValueObjects;

use App\Currency;
use App\Models\Invoice;

/**
 * What one currency's invoices of a period add up to for tax. Amounts are in
 * that currency's minor units; nothing is converted, as a return is filed on
 * what the documents say.
 */
final class TaxTotals
{
    public int $invoiceCount = 0;

    public int $taxable = 0;

    public int $tax = 0;

    public int $tcs = 0;

    public int $tdsOnInvoices = 0;

    /** What customers withheld on payments dated in the period. */
    public int $tdsWithheld = 0;

    /** @var array<string, int> The split as saved on the invoices, such as "CGST @ (9%)". */
    public array $components = [];

    public function __construct(public readonly Currency $currency) {}

    public function add(Invoice $invoice): void
    {
        $this->invoiceCount++;
        $this->taxable += (int) $invoice->subtotal;
        $this->tax += (int) $invoice->tax;
        $this->tcs += (int) $invoice->tcs_amount;
        $this->tdsOnInvoices += (int) $invoice->tds_amount;

        foreach ($invoice->tax_breakdown ?? [] as $component => $amount) {
            $this->components[$component] = ($this->components[$component] ?? 0) + $amount;
        }
    }
}
