<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Caps the addresses one email can go to. Goes on the recipients field and
 * counts the Cc addresses with them.
 */
class WithinRecipientLimit implements ValidationRule
{
    public function __construct(private mixed $cc) {}

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $limit = config('app.email_limits.recipients');

        if (count(Arr::wrap($value)) + count(array_filter(Arr::wrap($this->cc))) > $limit) {
            $fail('messages.email_limit.too_many_recipients')->translate(['limit' => $limit]);
        }
    }
}
