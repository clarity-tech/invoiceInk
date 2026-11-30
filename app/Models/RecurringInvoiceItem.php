<?php

namespace App\Models;

use Database\Factories\RecurringInvoiceItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line a recurring profile issues on every cycle. The description is
 * template text: its placeholders are rendered when the invoice is issued.
 *
 * Like {@see InvoiceItem} it has no organization of its own; reach it through
 * its profile.
 */
class RecurringInvoiceItem extends Model
{
    /** @use HasFactory<RecurringInvoiceItemFactory> */
    use HasFactory;

    protected $fillable = [
        'recurring_invoice_id',
        'position',
        'description',
        'sac_code',
        'quantity',
        'unit_price',
        'tax_rate',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'quantity' => 'integer',
            'unit_price' => 'integer',
            'tax_rate' => 'integer',
        ];
    }

    public function recurringInvoice(): BelongsTo
    {
        return $this->belongsTo(RecurringInvoice::class);
    }
}
