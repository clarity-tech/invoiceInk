<?php

namespace Database\Factories;

use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecurringInvoiceItem>
 */
class RecurringInvoiceItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'recurring_invoice_id' => RecurringInvoice::factory(),
            'position' => 0,
            'description' => 'Retainer for {period}',
            'sac_code' => '998311',
            'quantity' => 1,
            'unit_price' => 100000,
            'tax_rate' => 1800,
        ];
    }
}
