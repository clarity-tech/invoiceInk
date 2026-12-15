<?php

namespace Database\Factories;

use App\Currency;
use App\Enums\PaymentActivityEvent;
use App\Models\Invoice;
use App\Models\PaymentActivity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentActivity>
 */
class PaymentActivityFactory extends Factory
{
    protected $model = PaymentActivity::class;

    public function definition(): array
    {
        return [
            // The organization follows the invoice, as it does in the app.
            'invoice_id' => Invoice::factory(),
            'organization_id' => fn (array $attributes) => Invoice::withoutGlobalScopes()->find($attributes['invoice_id'])->organization_id,
            'payment_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'user_id' => null,
            'user_name' => fake()->firstName(),
            'event' => PaymentActivityEvent::RECORDED,
            'currency' => Currency::INR,
            'old_values' => null,
            'new_values' => $this->snapshot(),
        ];
    }

    public function recorded(): static
    {
        return $this->state(fn () => [
            'event' => PaymentActivityEvent::RECORDED,
            'old_values' => null,
            'new_values' => $this->snapshot(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $before  Only the fields that changed.
     * @param  array<string, mixed>  $after
     */
    public function edited(array $before = ['amount' => 50000], array $after = ['amount' => 70000]): static
    {
        return $this->state(fn () => [
            'event' => PaymentActivityEvent::EDITED,
            'old_values' => $before,
            'new_values' => $after,
        ]);
    }

    public function deleted(): static
    {
        return $this->state(fn () => [
            'event' => PaymentActivityEvent::DELETED,
            'old_values' => $this->snapshot(),
            'new_values' => null,
        ]);
    }

    /** A system entry: nobody was signed in. */
    public function bySystem(): static
    {
        return $this->state(fn () => ['user_id' => null, 'user_name' => null]);
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return [
            'amount' => 50000,
            'tds_amount' => 0,
            'tds_section' => null,
            'payment_date' => '2026-12-01',
            'payment_method' => 'bank_transfer',
            'reference' => 'TXN-1001',
            'notes' => null,
        ];
    }
}
