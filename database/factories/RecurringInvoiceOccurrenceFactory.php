<?php

namespace Database\Factories;

use App\Enums\OccurrenceReason;
use App\Enums\OccurrenceStatus;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceOccurrence;
use App\Models\Scopes\OrganizationScope;
use App\ValueObjects\BillingPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The profile's first cycle, waiting for approval. Its date and period are
 * the profile's own for that index.
 *
 * @extends Factory<RecurringInvoiceOccurrence>
 */
class RecurringInvoiceOccurrenceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'recurring_invoice_id' => RecurringInvoice::factory(),
            'organization_id' => fn (array $attributes) => $this->profile($attributes)->organization_id,
            'occurrence_index' => 0,
            'scheduled_on' => fn (array $attributes) => $this->profile($attributes)->rule()->dateFor($attributes['occurrence_index']),
            'period_start' => fn (array $attributes) => $this->period($attributes)->start,
            'period_end' => fn (array $attributes) => $this->period($attributes)->end,
            'status' => OccurrenceStatus::NeedsReview,
            'reason' => OccurrenceReason::AwaitingApproval,
            'reason_detail' => null,
            'attempts' => 0,
        ];
    }

    public function skipped(OccurrenceReason $reason = OccurrenceReason::SkippedByUser): static
    {
        return $this->state(['status' => OccurrenceStatus::Skipped, 'reason' => $reason]);
    }

    public function pending(): static
    {
        return $this->state(['status' => OccurrenceStatus::Pending, 'reason' => OccurrenceReason::ExchangeRateUnavailable, 'attempts' => 1]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function profile(array $attributes): RecurringInvoice
    {
        return RecurringInvoice::withoutGlobalScope(OrganizationScope::class)->findOrFail($attributes['recurring_invoice_id']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function period(array $attributes): BillingPeriod
    {
        $profile = $this->profile($attributes);

        return $profile->rule()->periodFor($attributes['occurrence_index'], $profile->billing_timing);
    }
}
