<?php

namespace Database\Factories;

use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'invoice_id' => Invoice::factory(),
            'amount' => $this->faker->numberBetween(1000, 100000),
            'tds_amount' => 0,
            // Payments are always denominated in their invoice's currency.
            'currency' => fn (array $attributes) => Invoice::find($attributes['invoice_id'])?->currency ?? 'INR',
            'payment_date' => $this->faker->date(),
            'payment_method' => $this->faker->randomElement(['bank_transfer', 'cash', 'cheque', 'card']),
            'reference' => $this->faker->optional()->bothify('TXN-####-????'),
            'notes' => $this->faker->optional()->sentence(),
        ];
    }

    public function forInvoice(Invoice $invoice): static
    {
        return $this->state(fn () => [
            'invoice_id' => $invoice->id,
            'currency' => $invoice->currency,
        ]);
    }

    /**
     * What the bank credited for it, in the organization's currency and in
     * minor units. Only a payment on an invoice in another currency has one.
     */
    public function received(int $amountInOrganizationCurrency): static
    {
        return $this->state(fn () => ['received_amount' => $amountInOrganizationCurrency]);
    }

    public function fullPayment(Invoice $invoice): static
    {
        return $this->state(fn () => [
            'invoice_id' => $invoice->id,
            'amount' => $invoice->total,
            'currency' => $invoice->currency,
        ]);
    }

    /**
     * A part payment against the invoice — roughly a third of its total.
     */
    public function partialPayment(Invoice $invoice): static
    {
        return $this->state(fn () => [
            'invoice_id' => $invoice->id,
            'amount' => max(1, intdiv($invoice->total, 3)),
            'currency' => $invoice->currency,
        ]);
    }
}
