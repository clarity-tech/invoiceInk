<?php

namespace App\Ai\Tools;

use App\Enums\ReportPeriod;
use Illuminate\Support\Carbon;
use Laravel\Ai\Tools\Request;

/** The period argument of the tax and item lookups. */
trait PicksPeriod
{
    /**
     * @return array{key: string, label: string, start: Carbon, end: Carbon}
     */
    protected function period(Request $request, ReportPeriod $default): array
    {
        $period = ReportPeriod::tryFrom((string) $request->string('period')) ?? $default;

        return [
            'key' => $period->value,
            'label' => $period->label(),
            ...$period->range($this->run->organization),
        ];
    }
}
