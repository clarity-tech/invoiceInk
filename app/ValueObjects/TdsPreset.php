<?php

namespace App\ValueObjects;

use App\Enums\Country;
use App\Models\Invoice;
use Illuminate\Contracts\Support\Arrayable;

/**
 * A TDS rate a customer commonly deducts from what they pay us, offered as a
 * one-click fill when recording a payment. The customer picks the section;
 * these only suggest it.
 *
 * @implements Arrayable<string, string|int>
 */
readonly class TdsPreset implements Arrayable
{
    public function __construct(
        public string $section,
        public string $label,
        public int $rateBasisPoints,
    ) {}

    /**
     * Under 194C the rate depends on who is paid: 1% for an individual or HUF,
     * 2% for anyone else, read from the 4th letter of the payee's PAN. Without
     * a PAN both are offered. 194J does not depend on the payee.
     *
     * @return list<self>
     */
    public static function forPayeePan(?string $pan): array
    {
        $contract = match ($pan === null ? null : in_array($pan[3], ['P', 'H'], true)) {
            true => [new self('194C', 'Contract', 100)],
            false => [new self('194C', 'Contract', 200)],
            null => [
                new self('194C', 'Contract, individual/HUF', 100),
                new self('194C', 'Contract, company/firm', 200),
            ],
        };

        return [
            ...$contract,
            new self('194J', 'Technical', 200),
            new self('194J', 'Professional', 1000),
        ];
    }

    /**
     * The rates offered for a payment on this invoice: none unless the seller
     * is in India and the customer is not overseas.
     *
     * @return list<self>
     */
    public static function forInvoice(Invoice $invoice): array
    {
        $organization = $invoice->organization;

        if ($organization?->country_code !== Country::IN || $invoice->customer?->isOverseas()) {
            return [];
        }

        return self::forPayeePan($organization->pan());
    }

    /**
     * What this rate takes off the balance of the invoice: TDS is on the
     * subtotal, before GST, for the whole invoice, less what earlier payments
     * already withheld, and never more than is still owed.
     */
    public function deductionOn(Invoice $invoice): int
    {
        $balance = max(0, $invoice->total - $invoice->amount_paid);
        $onInvoice = (int) round($invoice->subtotal * $this->rateBasisPoints / 10000);
        $withheld = (int) $invoice->payments()->sum('tds_amount');

        return min($balance, max(0, $onInvoice - $withheld));
    }

    /**
     * @return array{section: string, label: string, rate: int}
     */
    public function toArray(): array
    {
        return [
            'section' => $this->section,
            'label' => $this->label,
            'rate' => $this->rateBasisPoints,
        ];
    }
}
