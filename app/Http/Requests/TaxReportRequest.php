<?php

namespace App\Http\Requests;

use App\Enums\ReportPeriod;
use App\Models\Invoice;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** The period a tax report or download is asked for. */
class TaxReportRequest extends FormRequest
{
    public const CUSTOM = 'custom';

    public function authorize(): bool
    {
        return $this->user()->can('viewAny', Invoice::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'period' => ['nullable', Rule::in([...array_column(ReportPeriod::cases(), 'value'), self::CUSTOM])],
            'from' => ['required_if:period,'.self::CUSTOM, 'date_format:Y-m-d'],
            'to' => ['required_if:period,'.self::CUSTOM, 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /** Last month unless asked otherwise, as that is what is usually being filed. */
    public function periodKey(): string
    {
        return $this->validated('period') ?? ReportPeriod::LAST_MONTH->value;
    }

    /**
     * @return array{start: Carbon, end: Carbon}
     */
    public function range(Organization $organization): array
    {
        if ($this->periodKey() === self::CUSTOM) {
            return [
                'start' => Carbon::parse($this->validated('from'))->startOfDay(),
                'end' => Carbon::parse($this->validated('to'))->endOfDay(),
            ];
        }

        return ReportPeriod::from($this->periodKey())->range($organization);
    }
}
