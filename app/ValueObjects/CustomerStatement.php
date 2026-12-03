<?php

namespace App\ValueObjects;

use App\Currency;
use App\Models\Customer;
use App\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * A statement of account: what a customer owed at the start of a period, every
 * invoice and payment in it in date order with the balance after each, and
 * what they owe at the end. One currency per statement, since amounts in two
 * cannot be added up.
 */
readonly class CustomerStatement
{
    /**
     * @param  list<StatementLine>  $lines
     */
    public function __construct(
        public Organization $organization,
        public Customer $customer,
        public Currency $currency,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public int $openingBalance,
        public array $lines,
    ) {}

    /** The invoices in the period: the debits. */
    public function invoiced(): int
    {
        return array_sum(array_map(fn (StatementLine $line): int => $line->debit, $this->lines));
    }

    /** What settled them in the period, TDS withheld included: the credits. */
    public function received(): int
    {
        return array_sum(array_map(fn (StatementLine $line): int => $line->credit, $this->lines));
    }

    /** Owed at the end of the period. Negative when the customer is in credit. */
    public function closingBalance(): int
    {
        return $this->openingBalance + $this->invoiced() - $this->received();
    }

    public function formatMoney(int $amount): string
    {
        return $this->currency->formatAmount($amount);
    }

    /** e.g. statement-northwind-traders-2026-04-01-to-2026-12-04.pdf */
    public function filename(): string
    {
        return sprintf(
            'statement-%s-%s-to-%s.pdf',
            Str::slug($this->customer->name) ?: 'customer',
            $this->from->toDateString(),
            $this->to->toDateString(),
        );
    }
}
