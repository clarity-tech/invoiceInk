<?php

namespace Database\Factories;

use App\Enums\BillingTiming;
use App\Enums\MonthDayRule;
use App\Enums\RecurrenceEnd;
use App\Enums\RecurrenceUnit;
use App\Enums\RecurringDeliveryMode;
use App\Enums\RecurringInvoiceStatus;
use App\Models\Customer;
use App\Models\InvoiceNumberingSeries;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A monthly, ask-me-first profile starting 1 Jan 2027, billing in advance.
 *
 * Pass `organization_id` and `customer_id` together to issue from existing
 * records; the locations and currency then follow the customer. The tax
 * context snapshot is left empty: take it with the guard once the profile's
 * references are final.
 *
 * @extends Factory<RecurringInvoice>
 */
class RecurringInvoiceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory()->completedSetup()->withLocation(),
            'customer_id' => fn (array $attributes) => Customer::factory()
                ->withLocation()
                ->create(['organization_id' => $attributes['organization_id']])
                ->id,
            'organization_location_id' => fn (array $attributes) => Organization::findOrFail($attributes['organization_id'])->primary_location_id,
            'customer_location_id' => fn (array $attributes) => $this->customer($attributes)->primary_location_id,
            'customer_shipping_location_id' => fn (array $attributes) => $attributes['customer_location_id'],
            'invoice_numbering_series_id' => null,
            'name' => 'Monthly retainer',
            'currency' => fn (array $attributes) => $this->customer($attributes)->currency,
            'place_of_supply' => fn (array $attributes) => $this->customer($attributes)->place_of_supply,
            'subject' => 'Retainer for {month} {year}',
            'order_number' => null,
            'notes' => null,
            'terms' => null,
            'email_recipients' => fn (array $attributes) => collect($this->customer($attributes)->emails->getEmails())
                ->map(fn (string $email) => ['email' => $email, 'checked' => true])
                ->all(),
            'tds_rate' => null,
            'tds_section' => null,
            'tcs_rate' => null,
            'tcs_section' => null,
            'payment_terms_days' => 15,
            'anchor_on' => '2027-01-01',
            'interval_unit' => RecurrenceUnit::Month,
            'interval_count' => 1,
            'month_day_rule' => MonthDayRule::SameDay,
            'end_type' => RecurrenceEnd::Never,
            'end_after_count' => null,
            'end_on' => null,
            'billing_timing' => BillingTiming::Advance,
            'anchor_offset' => 0,
            'delivery_mode' => RecurringDeliveryMode::Review,
            'status' => RecurringInvoiceStatus::Active,
            'next_occurrence_index' => 0,
            'next_occurrence_on' => fn (array $attributes) => $attributes['anchor_on'],
            'context_snapshot' => null,
        ];
    }

    public function autoSend(): static
    {
        return $this->state(['delivery_mode' => RecurringDeliveryMode::AutoSend]);
    }

    public function inArrears(): static
    {
        return $this->state(['billing_timing' => BillingTiming::Arrears]);
    }

    public function paused(): static
    {
        return $this->state(['status' => RecurringInvoiceStatus::Paused, 'paused_at' => now()]);
    }

    public function pinnedTo(InvoiceNumberingSeries $series): static
    {
        return $this->state(['invoice_numbering_series_id' => $series->id]);
    }

    /**
     * Start the schedule on $anchorOn, with its first cycle next.
     */
    public function startingOn(string $anchorOn): static
    {
        return $this->state(['anchor_on' => $anchorOn, 'next_occurrence_on' => $anchorOn]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function customer(array $attributes): Customer
    {
        return Customer::withoutGlobalScope(OrganizationScope::class)->findOrFail($attributes['customer_id']);
    }
}
