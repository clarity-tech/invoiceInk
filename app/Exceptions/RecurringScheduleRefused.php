<?php

namespace App\Exceptions;

use App\Services\RecurringScheduleActions;
use RuntimeException;

/**
 * A schedule action ({@see RecurringScheduleActions}) that would leave the
 * profile in a state that bills wrongly or makes no sense, refused with
 * nothing written. The message is user-facing; `reason` names the rule
 * (keys of `messages.recurring.refusals`) and `detail` carries what the form
 * needs to explain it, such as the periods an overlap would bill twice.
 */
class RecurringScheduleRefused extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $detail
     */
    public function __construct(
        public readonly string $reason,
        public readonly array $detail = [],
    ) {
        parent::__construct(__("messages.recurring.refusals.{$reason}"));
    }
}
