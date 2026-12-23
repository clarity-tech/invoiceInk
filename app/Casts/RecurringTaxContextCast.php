<?php

namespace App\Casts;

use App\ValueObjects\RecurringTaxContext;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Stores a {@see RecurringTaxContext} as JSON and reads it back.
 *
 * @implements CastsAttributes<RecurringTaxContext|null, RecurringTaxContext|array<string, mixed>|null>
 */
class RecurringTaxContextCast implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?RecurringTaxContext
    {
        if ($value === null) {
            return null;
        }

        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) ? RecurringTaxContext::fromArray($decoded) : null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            $value = RecurringTaxContext::fromArray($value);
        }

        if (! $value instanceof RecurringTaxContext) {
            throw new InvalidArgumentException('A tax context snapshot must be a RecurringTaxContext or its array form.');
        }

        return json_encode($value->toArray());
    }
}
