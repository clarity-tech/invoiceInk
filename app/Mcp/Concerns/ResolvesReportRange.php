<?php

namespace App\Mcp\Concerns;

use App\Enums\ReportPeriod;
use App\Models\Organization;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;

/**
 * The "period", "from" and "to" arguments of the tools that report on a stretch
 * of time, so they all read a date range the same way.
 */
trait ResolvesReportRange
{
    /**
     * @return array<string, string>
     */
    protected function rangeRules(): array
    {
        return [
            'period' => 'in:'.implode(',', array_column(ReportPeriod::cases(), 'value')),
            'from' => 'date',
            'to' => 'date|after_or_equal:from',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function rangeMessages(): array
    {
        return [
            'period.in' => 'period must be one of: '.implode(', ', array_column(ReportPeriod::cases(), 'value')).'.',
            'to.after_or_equal' => 'to must fall on or after from.',
        ];
    }

    /**
     * An explicit date wins over the named period, and the side not given stays
     * open: "to" alone means everything up to it, "from" alone up to today.
     *
     * @param  array<string, mixed>  $validated
     * @return array{start: Carbon, end: Carbon}
     */
    protected function reportRange(array $validated, Organization $organization, ReportPeriod $default): array
    {
        if (filled($validated['from'] ?? null) || filled($validated['to'] ?? null)) {
            $start = filled($validated['from'] ?? null)
                ? Carbon::parse($validated['from'])
                : ReportPeriod::ALL_TIME->range($organization)['start'];

            $end = filled($validated['to'] ?? null) ? Carbon::parse($validated['to']) : Carbon::now();

            return ['start' => $start->startOfDay(), 'end' => $end->endOfDay()];
        }

        return (ReportPeriod::tryFrom((string) ($validated['period'] ?? '')) ?? $default)->range($organization);
    }

    /**
     * @return array<string, Type>
     */
    protected function rangeSchema(JsonSchema $schema, string $defaultsTo): array
    {
        return [
            'period' => $schema->string()
                ->enum(array_column(ReportPeriod::cases(), 'value'))
                ->description('Named period. The "financial_year" ones follow the organization\'s own financial year. '
                    .'Ignored when "from" or "to" is given. '.$defaultsTo),

            'from' => $schema->string()
                ->description('Explicit start date, inclusive (YYYY-MM-DD). Overrides "period". Without "to", runs up to today.'),

            'to' => $schema->string()
                ->description('Explicit end date, inclusive (YYYY-MM-DD). Overrides "period". Without "from", covers everything up to it.'),
        ];
    }
}
