<?php

namespace App\Models;

use App\Enums\OccurrenceReason;
use App\Enums\OccurrenceStatus;
use App\Models\Scopes\OrganizationScope;
use App\ValueObjects\BillingPeriod;
use Database\Factories\RecurringInvoiceOccurrenceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One decided cycle of a recurring profile. Its scheduled date and period are
 * stored rather than recomputed, so a later re-anchor never rewrites what a
 * past cycle billed for.
 */
class RecurringInvoiceOccurrence extends Model
{
    /** @use HasFactory<RecurringInvoiceOccurrenceFactory> */
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'recurring_invoice_id',
        'occurrence_index',
        'scheduled_on',
        'period_start',
        'period_end',
        'status',
        'reason',
        'reason_detail',
        'invoice_id',
        'email_delivery_id',
        'email_dispatched_at',
        'attempts',
        'last_attempted_at',
        'resolved_by',
        'notified_key',
    ];

    protected function casts(): array
    {
        return [
            'occurrence_index' => 'integer',
            'scheduled_on' => 'immutable_date',
            'period_start' => 'immutable_date',
            'period_end' => 'immutable_date',
            'status' => OccurrenceStatus::class,
            'reason' => OccurrenceReason::class,
            'reason_detail' => 'array',
            'email_dispatched_at' => 'datetime',
            'attempts' => 'integer',
            'last_attempted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new OrganizationScope);
    }

    public function period(): BillingPeriod
    {
        return new BillingPeriod($this->period_start, $this->period_end);
    }

    /** @param Builder<RecurringInvoiceOccurrence> $query */
    public function scopeForOrganization(Builder $query, int $organizationId): Builder
    {
        return $query->where('organization_id', $organizationId);
    }

    public function recurringInvoice(): BelongsTo
    {
        return $this->belongsTo(RecurringInvoice::class)->withTrashed();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withTrashed();
    }

    public function emailDelivery(): BelongsTo
    {
        return $this->belongsTo(EmailDelivery::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
