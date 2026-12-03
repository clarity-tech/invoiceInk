<?php

namespace App\Models;

use App\Currency;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'invoice_id',
        'amount',
        'tds_amount',
        'tds_section',
        'currency',
        'payment_date',
        'payment_method',
        'reference',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'tds_amount' => 'integer',
            'currency' => Currency::class,
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * Payments dated between these two days, both included.
     *
     * The end is compared as "before the next day" rather than with BETWEEN:
     * the date cast writes `Y-m-d H:i:s`, and on SQLite a payment stored as
     * "2026-12-31 00:00:00" sorts after the bare "2026-12-31", so BETWEEN
     * would drop the last day of every range.
     *
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    public function scopeDatedBetween(Builder $query, CarbonInterface $start, CarbonInterface $end): Builder
    {
        $column = $query->qualifyColumn('payment_date');

        return $query->where($column, '>=', $start->toDateString())
            ->where($column, '<', $end->copy()->addDay()->toDateString());
    }

    public function formatMoney(int $amount): string
    {
        return $this->currency->formatAmount($amount);
    }

    public function getFormattedAmountAttribute(): string
    {
        return $this->formatMoney($this->amount);
    }
}
