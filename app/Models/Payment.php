<?php

namespace App\Models;

use App\Casts\ExchangeRateCast;
use App\Currency;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A payment recorded against an invoice, in the invoice's currency.
 *
 * `amount` and `tds_amount` are in the INVOICE's currency. `received_amount`
 * is the one column in the ORGANIZATION's currency: what the bank actually
 * credited for `amount`, in minor units, on an invoice in another currency
 * (USD 8,000.00 paid, INR 6,64,400.00 credited). It is the source of truth
 * for what came in; the rate realised is derived from it, not stored. Null
 * means it was not recorded, and the payment is valued at the invoice's own
 * rate instead. It never covers `tds_amount`, which no bank credits.
 */
class Payment extends Model
{
    use HasFactory;

    /**
     * The most `received_amount` takes, in minor units: 90 billion of the
     * organization's currency. It keeps the figure inside what a browser
     * reads back from JSON without rounding (2^53), and keeps
     * received_amount * ExchangeRateCast::SCALE inside a 64-bit integer for
     * realisedRateMicro().
     */
    public const MAX_RECEIVED_AMOUNT = 9_000_000_000_000;

    protected $fillable = [
        'invoice_id',
        'amount',
        'tds_amount',
        'tds_section',
        'received_amount',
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
            'received_amount' => 'integer',
            'currency' => Currency::class,
        ];
    }

    /**
     * The fields the audit trail follows, in the order it reports them. The
     * invoice and the currency are left out: neither can be edited.
     */
    public const AUDITED = [
        'amount',
        'tds_amount',
        'tds_section',
        'received_amount',
        'payment_date',
        'payment_method',
        'reference',
        'notes',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * The audited fields as plain values: whole numbers and a `Y-m-d` date, so
     * two snapshots compare with `===` and read the same from JSON.
     *
     * @return array{amount: int, tds_amount: int, tds_section: ?string, received_amount: ?int, payment_date: string, payment_method: ?string, reference: ?string, notes: ?string}
     */
    public function auditSnapshot(): array
    {
        return [
            'amount' => (int) $this->amount,
            'tds_amount' => (int) $this->tds_amount,
            'tds_section' => $this->tds_section,
            'received_amount' => $this->received_amount === null ? null : (int) $this->received_amount,
            'payment_date' => $this->payment_date->toDateString(),
            'payment_method' => $this->payment_method,
            'reference' => $this->reference,
            'notes' => $this->notes,
        ];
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

    /** Whether the amount the bank credited was recorded for this payment. */
    public function hasReceivedAmount(): bool
    {
        return $this->received_amount !== null;
    }

    /*
     * What this payment is worth in the organization's currency. Every figure
     * is in minor units, rounded half up by Invoice::toOrganizationCurrency().
     *
     * Each takes the invoice as an argument so a caller that already holds it
     * -- Invoice::paymentValuation() walks every payment -- does not load it
     * again for each one. Without it, the payment's own invoice is used.
     */

    /**
     * The cash at the invoice's issue-date rate: what it would be worth if
     * the bank had converted it at the rate the invoice was raised at.
     */
    public function valueAtIssueRate(?Invoice $invoice = null): int
    {
        return ($invoice ?? $this->invoice)->toOrganizationCurrency((int) $this->amount);
    }

    /**
     * What the cash came to in the organization's currency: the amount the
     * bank credited when recorded, otherwise the cash at the invoice's rate.
     *
     * The rate is taken as it is stored, which is what the dashboard does with
     * a payment (`(amount + tds_amount) * exchange_rate`). On an invoice with no
     * real rate (see
     * Invoice::hasComparableExchangeRate()) that is the 1.0 placeholder, so
     * the fallback is no value to show a person; Invoice::paymentValuation()
     * leaves those payments out instead.
     */
    public function cashValueInOrganizationCurrency(?Invoice $invoice = null): int
    {
        return $this->received_amount ?? $this->valueAtIssueRate($invoice);
    }

    /**
     * The whole payment as `amount_paid` counts it, cash and TDS, in the
     * organization's currency: the cash as above, and the TDS at the invoice's
     * rate, since no bank credits it. This is the figure the dashboard's
     * per-payment `(amount + tds_amount) * exchange_rate` stands in for, so a
     * later change can swap the issue-date value for this one without redoing
     * the arithmetic. The dashboard takes cash and TDS as one product in SQL,
     * while this rounds each half up on its own, so the two can differ by a
     * minor unit.
     */
    public function valueInOrganizationCurrency(?Invoice $invoice = null): int
    {
        $invoice ??= $this->invoice;

        return $this->cashValueInOrganizationCurrency($invoice)
            + $invoice->toOrganizationCurrency((int) $this->tds_amount);
    }

    /**
     * What the exchange gained (positive) or lost (negative) against the
     * invoice's issue-date rate. Null when there is nothing to compare: the
     * amount credited was not recorded, or the invoice's rate is not a real
     * one (see Invoice::hasComparableExchangeRate()).
     */
    public function exchangeDifference(?Invoice $invoice = null): ?int
    {
        $invoice ??= $this->invoice;

        if (! $this->hasReceivedAmount() || ! $invoice->hasComparableExchangeRate()) {
            return null;
        }

        return $this->received_amount - $this->valueAtIssueRate($invoice);
    }

    /**
     * The rate the bank gave, in the stored rate's micro-units
     * (ExchangeRateCast::SCALE = 1.0): organization-currency units per one
     * unit of the invoice's. Rounded half up. Null without an amount credited
     * or without cash to compare it with.
     *
     * The division is done on a whole number of micro-units, in integers, so
     * the result is the same digit for digit wherever it is worked out.
     */
    public function realisedRateMicro(): ?int
    {
        $amount = (int) $this->amount;

        if ($this->received_amount === null || $amount <= 0 || $this->received_amount > self::MAX_RECEIVED_AMOUNT) {
            return null;
        }

        $scaled = $this->received_amount * ExchangeRateCast::SCALE;
        $quotient = intdiv($scaled, $amount);
        $remainder = $scaled % $amount;

        return $remainder >= $amount - $remainder ? $quotient + 1 : $quotient;
    }

    /** The rate the bank gave as a six-place decimal, like Invoice::$exchange_rate ("83.050000"). */
    public function realisedRate(): ?string
    {
        $micro = $this->realisedRateMicro();

        if ($micro === null) {
            return null;
        }

        return intdiv($micro, ExchangeRateCast::SCALE).'.'.str_pad((string) ($micro % ExchangeRateCast::SCALE), 6, '0', STR_PAD_LEFT);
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
