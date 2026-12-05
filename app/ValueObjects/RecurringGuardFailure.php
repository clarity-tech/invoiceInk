<?php

namespace App\ValueObjects;

use App\Enums\OccurrenceReason;

/**
 * Why a cycle cannot be issued as it stands, with what a reviewer needs to
 * fix it: the before and after of a tax change, the address that dropped off,
 * the rate that left the catalog. Stored on the occurrence as reason and
 * reason_detail.
 */
readonly class RecurringGuardFailure
{
    /**
     * @param  array<string, mixed>  $detail
     */
    public function __construct(
        public OccurrenceReason $reason,
        public array $detail = [],
    ) {}
}
