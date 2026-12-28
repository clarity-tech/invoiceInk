<?php

namespace App\ValueObjects;

use App\Currency;
use Illuminate\Contracts\Support\Arrayable;

/**
 * What a customer owes in one currency, as the customer list shows it: the
 * outstanding and overdue figures of CustomerBalance, without the rest.
 *
 * @implements Arrayable<string, mixed>
 */
readonly class CustomerOwed implements Arrayable
{
    public function __construct(
        public Currency $currency,
        public int $outstanding,
        public int $overdue,
    ) {}

    /**
     * @return array{currency: string, outstanding: int, overdue: int}
     */
    public function toArray(): array
    {
        return [
            'currency' => $this->currency->value,
            'outstanding' => $this->outstanding,
            'overdue' => $this->overdue,
        ];
    }
}
