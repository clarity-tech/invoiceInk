<?php

namespace App\Models;

use App\Enums\EmailDeliveryStatus;
use App\Enums\EmailTemplateType;
use App\Models\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The record of one attempt to email a document.
 *
 * Created as `queued` by the controller, advanced by SendDocumentEmail on the
 * worker. `failed` is only written once the queue has exhausted its retries, so
 * a transient blip does not surface to the customer as a failure.
 */
class EmailDelivery extends Model
{
    use HasFactory;

    /**
     * How long an unsettled delivery counts as still on its way. A send
     * normally settles in seconds, or within a minute when the worker starts
     * cold. Past it the row is left as it is, but pages stop waiting on it, so
     * a job that never ran cannot keep Send disabled for long.
     */
    public const IN_PROGRESS_MINUTES = 2;

    protected $appends = ['template_label'];

    protected $fillable = [
        'organization_id',
        'invoice_id',
        'batch_id',
        'mailable_type',
        'mode',
        'template_type',
        'status',
        'recipients',
        'error',
        'attempts',
        'queued_at',
        'sent_at',
        'failed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => EmailDeliveryStatus::class,
            'template_type' => EmailTemplateType::class,
            'recipients' => 'array',
            'attempts' => 'integer',
            'queued_at' => 'datetime',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return Attribute<string, never>
     */
    protected function templateLabel(): Attribute
    {
        return Attribute::get(fn (): string => $this->template_type?->label() ?? 'Email');
    }

    /**
     * Deliveries the worker may still be sending: not yet sent or failed, and
     * queued recently enough to be waited on.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInProgress(Builder $query): Builder
    {
        return $query->whereIn('status', EmailDeliveryStatus::unsettled())
            ->where('queued_at', '>', now()->subMinutes(self::IN_PROGRESS_MINUTES));
    }

    /**
     * Emails that carried the document or chased it, not the thank-you that
     * follows a payment or an acceptance. A send from before the template was
     * recorded has none, and counts.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAboutTheDocument(Builder $query): Builder
    {
        return $query->where(fn (Builder $deliveries) => $deliveries
            ->whereNull('template_type')
            ->orWhereNotIn('template_type', [EmailTemplateType::InvoiceThankYou, EmailTemplateType::EstimateThankYou]));
    }

    public function markSending(int $attempt): void
    {
        $this->update([
            'status' => EmailDeliveryStatus::SENDING,
            'attempts' => $attempt,
        ]);
    }

    public function markSent(): void
    {
        $this->update([
            'status' => EmailDeliveryStatus::SENT,
            'sent_at' => now(),
            'error' => null,
        ]);
    }

    public function markFailed(string $error): void
    {
        $this->update([
            'status' => EmailDeliveryStatus::FAILED,
            'failed_at' => now(),
            // Bounded: driver exceptions can carry very long payloads, and this
            // string is rendered straight into the UI.
            'error' => mb_substr($error, 0, 1000),
        ]);
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new OrganizationScope);
    }
}
