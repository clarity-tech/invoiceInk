<?php

namespace App\ValueObjects;

use App\Currency;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Support\Arrayable;

/**
 * Where a customer stands in one currency. Amounts are integer minor units
 * and are never added across currencies, so a customer billed in two has two
 * of these.
 *
 * @implements Arrayable<string, mixed>
 */
readonly class CustomerBalance implements Arrayable
{
    public function __construct(
        public Currency $currency,
        /** Still owed on invoices that went out: sent and partly paid. */
        public int $outstanding,
        /** Still owed on invoices past their due date, by Invoice::scopeOverdue(). */
        public int $overdue,
        /** Payments dated in the last twelve months, TDS withheld included. */
        public int $paidLastTwelveMonths,
        /** Issue date of the latest invoice that went out; drafts are not counted. */
        public ?CarbonInterface $lastInvoiceAt,
    ) {}

    /**
     * @return array{currency: string, outstanding: int, overdue: int, paid_last_12_months: int, last_invoice_at: string|null}
     */
    public function toArray(): array
    {
        return [
            'currency' => $this->currency->value,
            'outstanding' => $this->outstanding,
            'overdue' => $this->overdue,
            'paid_last_12_months' => $this->paidLastTwelveMonths,
            'last_invoice_at' => $this->lastInvoiceAt?->toDateString(),
        ];
    }
}
