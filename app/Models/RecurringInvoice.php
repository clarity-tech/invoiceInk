<?php

namespace App\Models;

use App\Casts\RecurringTaxContextCast;
use App\Currency;
use App\Enums\BillingTiming;
use App\Enums\MonthDayRule;
use App\Enums\RecurrenceEnd;
use App\Enums\RecurrenceUnit;
use App\Enums\RecurringDeliveryMode;
use App\Enums\RecurringInvoiceStatus;
use App\Models\Scopes\OrganizationScope;
use App\ValueObjects\RecurrenceRule;
use Database\Factories\RecurringInvoiceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A recurring invoice profile: the template an invoice is issued from on
 * every cycle of its schedule.
 *
 * Scoped to the signed-in user's organization like an invoice, but that scope
 * filters nothing when nobody is signed in. Background code goes through
 * {@see lockedForOrganization()} or filters by organization itself.
 */
class RecurringInvoice extends Model
{
    /** @use HasFactory<RecurringInvoiceFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'organization_id',
        'customer_id',
        'organization_location_id',
        'customer_location_id',
        'customer_shipping_location_id',
        'invoice_numbering_series_id',
        'name',
        'currency',
        'place_of_supply',
        'subject',
        'order_number',
        'notes',
        'terms',
        'email_recipients',
        'tds_rate',
        'tds_section',
        'tcs_rate',
        'tcs_section',
        'payment_terms_days',
        'anchor_on',
        'interval_unit',
        'interval_count',
        'month_day_rule',
        'end_type',
        'end_after_count',
        'end_on',
        'billing_timing',
        'anchor_offset',
        'delivery_mode',
        'status',
        'next_occurrence_index',
        'next_occurrence_on',
        'context_snapshot',
        'paused_at',
        'ended_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'currency' => Currency::class,
            'email_recipients' => 'array',
            'tds_rate' => 'integer',
            'tcs_rate' => 'integer',
            'payment_terms_days' => 'integer',
            'anchor_on' => 'immutable_date',
            'interval_unit' => RecurrenceUnit::class,
            'interval_count' => 'integer',
            'month_day_rule' => MonthDayRule::class,
            'end_type' => RecurrenceEnd::class,
            'end_after_count' => 'integer',
            'end_on' => 'immutable_date',
            'billing_timing' => BillingTiming::class,
            'anchor_offset' => 'integer',
            'delivery_mode' => RecurringDeliveryMode::class,
            'status' => RecurringInvoiceStatus::class,
            'next_occurrence_index' => 'integer',
            'next_occurrence_on' => 'immutable_date',
            'context_snapshot' => RecurringTaxContextCast::class,
            'paused_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new OrganizationScope);
    }

    /**
     * The profile, locked for the rest of the transaction, or null when it is
     * not this organization's or is deleted. Every write that decides a cycle
     * or changes the schedule takes this lock first, so a run, a retry, a
     * double click and an edit queue behind each other instead of racing.
     */
    public static function lockedForOrganization(int $organizationId, int $id): ?self
    {
        return static::withoutGlobalScope(OrganizationScope::class)
            ->forOrganization($organizationId)
            ->whereKey($id)
            ->lockForUpdate()
            ->first();
    }

    public function rule(): RecurrenceRule
    {
        return new RecurrenceRule(
            anchorOn: $this->anchor_on,
            unit: $this->interval_unit,
            intervalCount: $this->interval_count,
            monthDayRule: $this->month_day_rule,
            endType: $this->end_type,
            endAfterCount: $this->end_after_count,
            endOn: $this->end_on,
            anchorOffset: $this->anchor_offset,
        );
    }

    /**
     * Move the schedule past cycle $index once it has been decided (issued,
     * skipped or sent to review), ending the profile when no cycle is left.
     * A cycle behind the schedule changes nothing, so deciding an old cycle
     * never moves the schedule backwards.
     */
    public function advancePast(int $index): void
    {
        if ($index < $this->next_occurrence_index) {
            return;
        }

        $this->moveTo($index + 1);
    }

    /**
     * Point the schedule at cycle $index, or end the profile when the
     * schedule does not include it.
     */
    public function moveTo(int $index): void
    {
        $rule = $this->rule();

        $this->next_occurrence_index = $index;

        if ($rule->includes($index)) {
            $this->next_occurrence_on = $rule->dateFor($index);
        } else {
            $this->next_occurrence_on = null;
            $this->status = RecurringInvoiceStatus::Ended;
            $this->ended_at ??= now();
        }

        $this->save();
    }

    /**
     * The recorded cycle at $index, locked with the profile, or null when the
     * cycle has not been decided yet.
     */
    public function occurrenceAt(int $index): ?RecurringInvoiceOccurrence
    {
        return RecurringInvoiceOccurrence::withoutGlobalScope(OrganizationScope::class)
            ->forOrganization($this->organization_id)
            ->where('recurring_invoice_id', $this->id)
            ->where('occurrence_index', $index)
            ->lockForUpdate()
            ->first();
    }

    /**
     * The most recently scheduled recorded cycle, whatever its status.
     */
    public function latestOccurrence(): ?RecurringInvoiceOccurrence
    {
        return RecurringInvoiceOccurrence::withoutGlobalScope(OrganizationScope::class)
            ->forOrganization($this->organization_id)
            ->where('recurring_invoice_id', $this->id)
            ->orderByDesc('occurrence_index')
            ->lockForUpdate()
            ->first();
    }

    /**
     * An unsaved row for cycle $index, with the date and period the current
     * schedule gives it.
     */
    public function newOccurrenceFor(int $index): RecurringInvoiceOccurrence
    {
        $rule = $this->rule();
        $period = $rule->periodFor($index, $this->billing_timing);

        return new RecurringInvoiceOccurrence([
            'organization_id' => $this->organization_id,
            'recurring_invoice_id' => $this->id,
            'occurrence_index' => $index,
            'scheduled_on' => $rule->dateFor($index),
            'period_start' => $period->start,
            'period_end' => $period->end,
            'attempts' => 0,
        ]);
    }

    public function isActive(): bool
    {
        return $this->status === RecurringInvoiceStatus::Active;
    }

    public function autoSends(): bool
    {
        return $this->delivery_mode === RecurringDeliveryMode::AutoSend;
    }

    /** @param Builder<RecurringInvoice> $query */
    public function scopeForOrganization(Builder $query, int $organizationId): Builder
    {
        return $query->where('organization_id', $organizationId);
    }

    /** @param Builder<RecurringInvoice> $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', RecurringInvoiceStatus::Active);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function organizationLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'organization_location_id')->withTrashed();
    }

    public function customerLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'customer_location_id')->withTrashed();
    }

    public function customerShippingLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'customer_shipping_location_id')->withTrashed();
    }

    public function numberingSeries(): BelongsTo
    {
        return $this->belongsTo(InvoiceNumberingSeries::class, 'invoice_numbering_series_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(RecurringInvoiceItem::class)->orderBy('position')->orderBy('id');
    }

    public function occurrences(): HasMany
    {
        return $this->hasMany(RecurringInvoiceOccurrence::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
