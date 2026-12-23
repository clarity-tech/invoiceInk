<?php

namespace App\ValueObjects;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The span of days one recurring invoice bills for, both ends inclusive, as
 * dates at midnight UTC.
 */
readonly class BillingPeriod
{
    public CarbonImmutable $start;

    public CarbonImmutable $end;

    public function __construct(CarbonImmutable $start, CarbonImmutable $end)
    {
        $this->start = $start->utc()->startOfDay();
        $this->end = $end->utc()->startOfDay();

        if ($this->end->lt($this->start)) {
            throw new InvalidArgumentException("A billing period cannot end ({$this->end->toDateString()}) before it starts ({$this->start->toDateString()}).");
        }
    }

    /**
     * Whether the two periods share at least one day.
     */
    public function overlaps(self $other): bool
    {
        return $this->start->lte($other->end) && $other->start->lte($this->end);
    }

    /**
     * @return array{start: string, end: string}
     */
    public function toArray(): array
    {
        return [
            'start' => $this->start->toDateString(),
            'end' => $this->end->toDateString(),
        ];
    }
}
