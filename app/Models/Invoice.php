<?php

namespace App\Models;

use Akaunting\Money\Money;
use App\Casts\ExchangeRateCast;
use App\Currency;
use App\Enums\IndianState;
use App\Enums\InvoiceStatus;
use App\Models\Scopes\OrganizationScope;
use App\Support\EmailRecipients;
use App\ValueObjects\SearchAmount;
use App\ValueObjects\ShareLink;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Invoice extends Model implements HasMedia
{
    use HasFactory, HasUlids, InteractsWithMedia, SoftDeletes;

    protected $fillable = [
        'type',
        'subject',
        'ulid',
        'organization_id',
        'organization_location_id',
        'customer_id',
        'customer_location_id',
        'customer_shipping_location_id',
        'invoice_number',
        'order_number',
        'invoice_numbering_series_id',
        'status',
        'issued_at',
        'due_at',
        'currency',
        'place_of_supply',
        'exchange_rate',
        'subtotal',
        'tax',
        'total',
        'amount_paid',
        'tax_type',
        'tax_breakdown',
        'tds_rate',
        'tds_amount',
        'tds_section',
        'tcs_rate',
        'tcs_amount',
        'tcs_section',
        'email_recipients',
        'notes',
        'terms',
    ];

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'due_at' => 'datetime',
            'exchange_rate' => ExchangeRateCast::class,
            'currency' => Currency::class,
            'status' => InvoiceStatus::class,
            'tax_breakdown' => 'json',
            'tds_rate' => 'integer',
            'tds_amount' => 'integer',
            'tcs_rate' => 'integer',
            'tcs_amount' => 'integer',
            'email_recipients' => 'json',
        ];
    }

    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function organizationLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'organization_location_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function customerLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'customer_location_id')->withTrashed();
    }

    public function customerShippingLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'customer_shipping_location_id')->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function emailDeliveries(): HasMany
    {
        return $this->hasMany(EmailDelivery::class);
    }

    /**
     * Whether an email about this document may still be on its way. See
     * EmailDelivery::IN_PROGRESS_MINUTES for how long one is waited on.
     */
    public function hasEmailInProgress(): bool
    {
        return $this->emailDeliveries()->inProgress()->exists();
    }

    /**
     * The most recent send attempt, which is what the listing and the invoice
     * page report. Eager load as `latestEmailDelivery` to avoid an N+1.
     */
    public function latestEmailDelivery(): HasOne
    {
        return $this->hasOne(EmailDelivery::class)->latestOfMany();
    }

    /**
     * What a new document copied from this one keeps besides its customer,
     * lines, dates and terms, whether it is duplicated or drafted with AI
     * from it. Whether the location and series are still live is checked
     * where the form is built.
     *
     * @return array{notes: string, tds_rate: int|null, tds_section: string, tcs_rate: int|null, tcs_section: string, organization_location_id: int|null, invoice_numbering_series_id: int|null, email_recipients: list<array{email: string, checked: bool}>}
     */
    public function carriedDefaults(): array
    {
        return [
            'notes' => $this->notes ?? '',
            'tds_rate' => $this->tds_rate,
            'tds_section' => $this->tds_section ?? '',
            'tcs_rate' => $this->tcs_rate,
            'tcs_section' => $this->tcs_section ?? '',
            'organization_location_id' => $this->organization_location_id,
            'invoice_numbering_series_id' => $this->invoice_numbering_series_id,
            'email_recipients' => EmailRecipients::normalize($this->email_recipients ?? []),
        ];
    }

    public function isInvoice(): bool
    {
        return $this->type === 'invoice';
    }

    public function isEstimate(): bool
    {
        return $this->type === 'estimate';
    }

    /**
     * A link to this document that opens without signing in, until it expires.
     *
     * The signature covers the path and the expiry but not the host, because a
     * link is minted on one origin and opened on another: emails render on the
     * queue worker, and every visit arrives through the Cloudflare Worker.
     */
    public function shareLink(?DateTimeInterface $expiresAt = null): ShareLink
    {
        $expiresAt = Carbon::instance($expiresAt ?? now()->addDays(config('app.share_link_days')));

        return new ShareLink(
            $this->signedUrl($this->isInvoice() ? 'invoices.public' : 'estimates.public', $expiresAt),
            $expiresAt,
        );
    }

    /**
     * Just the address of shareLink(), for where the expiry is not shown.
     */
    public function shareUrl(?DateTimeInterface $expiresAt = null): string
    {
        return $this->shareLink($expiresAt)->url;
    }

    /**
     * The PDF of this document by the same kind of link. The public page passes
     * the expiry of the link it was opened with, so the download cannot be used
     * to outlive it.
     */
    public function sharePdfUrl(DateTimeInterface $expiresAt): string
    {
        return $this->signedUrl($this->isInvoice() ? 'invoices.pdf' : 'estimates.pdf', $expiresAt);
    }

    private function signedUrl(string $route, DateTimeInterface $expiresAt): string
    {
        return url(URL::temporarySignedRoute($route, $expiresAt, ['ulid' => $this->ulid], absolute: false));
    }

    public function typeLabel(): string
    {
        return ucfirst($this->type);
    }

    /** @param Builder<Invoice> $query */
    public function scopeInvoices(Builder $query): Builder
    {
        return $query->where('type', 'invoice');
    }

    /** @param Builder<Invoice> $query */
    public function scopeEstimates(Builder $query): Builder
    {
        return $query->where('type', 'estimate');
    }

    /** @param Builder<Invoice> $query */
    public function scopeDraft(Builder $query): Builder
    {
        return $query->where('status', InvoiceStatus::DRAFT);
    }

    /** @param Builder<Invoice> $query */
    public function scopePaid(Builder $query): Builder
    {
        return $query->where('status', InvoiceStatus::PAID);
    }

    /**
     * The query form of isOverdue(): still owed, and due before today.
     *
     * @param  Builder<Invoice>  $query
     */
    public function scopeOverdue(Builder $query): Builder
    {
        return $query->where('status', '!=', InvoiceStatus::PAID)
            ->where('status', '!=', InvoiceStatus::VOID)
            ->where('due_at', '<', today());
    }

    /**
     * Invoices still owed: neither paid nor void, with a balance left.
     *
     * Not unpaid(), which means nothing paid at all and would drop the part
     * paid ones. Drafts count, as they do in scopeOverdue(), so an overdue
     * invoice is always also an outstanding one. Estimates are never owed.
     *
     * @param  Builder<Invoice>  $query
     */
    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->where('type', 'invoice')
            ->whereNotIn('status', [InvoiceStatus::PAID, InvoiceStatus::VOID])
            ->whereColumn('amount_paid', '<', 'total');
    }

    /**
     * Invoices that took a payment dated between these two days, both
     * included. A void invoice is left out even if it was paid before it was
     * voided: what it collected is no longer income.
     *
     * @param  Builder<Invoice>  $query
     */
    public function scopePaidBetween(Builder $query, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return $query->where('type', 'invoice')
            ->where('status', '!=', InvoiceStatus::VOID)
            ->whereHas('payments', fn (Builder $payments) => $payments->datedBetween($start, $end));
    }

    /** @param Builder<Invoice> $query */
    public function scopePartiallyPaid(Builder $query): Builder
    {
        return $query->whereColumn('amount_paid', '>', 0)
            ->whereColumn('amount_paid', '<', 'total');
    }

    /**
     * The query form of canBeReminded().
     *
     * @param  Builder<Invoice>  $query
     */
    public function scopeRemindable(Builder $query): Builder
    {
        return $query->where('type', 'invoice')
            ->whereIn('status', [InvoiceStatus::SENT, InvoiceStatus::PARTIALLY_PAID])
            ->whereColumn('amount_paid', '<', 'total');
    }

    /** @param Builder<Invoice> $query */
    public function scopeUnpaid(Builder $query): Builder
    {
        return $query->where('amount_paid', 0);
    }

    /** @param Builder<Invoice> $query */
    public function scopeForOrganization(Builder $query, int $organizationId): Builder
    {
        return $query->where('organization_id', $organizationId);
    }

    /**
     * Documents a list search finds: the term anywhere in the number, the
     * customer's name, the subject or the notes, or, when the term reads as an
     * amount, a total equal to it (see SearchAmount for how it is read).
     *
     * Every alternative sits inside one where() group, so the search narrows
     * whatever else the query already filters on (type, status, the
     * organization) instead of OR-ing around it.
     *
     * `%` and `_` in the term are matched literally. The escape character is
     * `!` rather than a backslash because MySQL and SQLite disagree on how a
     * backslash is written inside the ESCAPE clause.
     *
     * @param  Builder<Invoice>  $query
     */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
        $like = fn (string $column): string => "{$column} like ? escape '!'";
        $amount = SearchAmount::fromTerm($term);

        return $query->where(function (Builder $query) use ($pattern, $like, $amount) {
            $query->whereRaw($like('invoice_number'), [$pattern])
                ->orWhereRaw($like('subject'), [$pattern])
                ->orWhereRaw($like('notes'), [$pattern])
                // The relation is withTrashed, so an archived customer's
                // documents are still found by the customer's name.
                ->orWhereHas('customer', fn (Builder $customer) => $customer->whereRaw($like('name'), [$pattern]));

            if ($amount === null) {
                return;
            }

            $query->orWhere(fn (Builder $query) => $query
                ->where('currency', '!=', Currency::JPY)
                ->where('total', $amount->minorUnits));

            if ($amount->wholeUnits !== null) {
                $query->orWhere(fn (Builder $query) => $query
                    ->where('currency', Currency::JPY)
                    ->where('total', $amount->wholeUnits));
            }
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function numberingSeries(): BelongsTo
    {
        return $this->belongsTo(InvoiceNumberingSeries::class, 'invoice_numbering_series_id');
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new OrganizationScope);
    }

    public function formatMoney(int $amount): string
    {
        return $this->currency->formatAmount($amount);
    }

    public function getFormattedSubtotalAttribute(): string
    {
        return $this->formatMoney($this->subtotal);
    }

    public function getFormattedTaxAttribute(): string
    {
        return $this->formatMoney($this->tax);
    }

    public function hasTds(): bool
    {
        return (int) $this->tds_amount > 0;
    }

    public function hasTcs(): bool
    {
        return (int) $this->tcs_amount > 0;
    }

    public function getFormattedTdsAmountAttribute(): string
    {
        return $this->formatMoney((int) $this->tds_amount);
    }

    public function getFormattedTcsAmountAttribute(): string
    {
        return $this->formatMoney((int) $this->tcs_amount);
    }

    /**
     * Document label such as "TDS @ 10% (194J)", or null when no TDS applies.
     */
    public function tdsLabel(): ?string
    {
        return $this->hasTds()
            ? $this->sourceTaxLabel('TDS', $this->tds_rate, $this->tds_section)
            : null;
    }

    /**
     * Document label such as "TCS @ 0.1% (206C(1H))", or null when no TCS applies.
     */
    public function tcsLabel(): ?string
    {
        return $this->hasTcs()
            ? $this->sourceTaxLabel('TCS', $this->tcs_rate, $this->tcs_section)
            : null;
    }

    private function sourceTaxLabel(string $type, ?int $rateBasisPoints, ?string $section): string
    {
        $rate = sprintf('%g', (int) $rateBasisPoints / 100);
        $label = "{$type} @ {$rate}%";

        return $section ? "{$label} ({$section})" : $label;
    }

    public function getFormattedTotalAttribute(): string
    {
        return $this->formatMoney($this->total);
    }

    public function getRemainingBalanceAttribute(): int
    {
        return max(0, $this->total - $this->amount_paid);
    }

    public function getFormattedAmountPaidAttribute(): string
    {
        return $this->formatMoney($this->amount_paid);
    }

    public function getFormattedRemainingBalanceAttribute(): string
    {
        return $this->formatMoney($this->remaining_balance);
    }

    /**
     * Whether the due date has passed and the document is still owed.
     *
     * Overdue starts the day after the due date, not on it. `due_at` holds
     * midnight UTC of the due date, so comparing it with the current instant
     * (`isPast()`) made a document overdue from 00:00 UTC -- 05:30 in India --
     * on the very day it fell due. Comparing with the start of today counts
     * whole days instead, and gives the same answer for any time of day stored.
     *
     * Mirrors scopeOverdue() deliberately: the list needs this per row, and
     * the dashboard needs it as a query, so the rule is written twice. Both use
     * the same `due_at < today()` comparison -- if one changes the other must
     * follow.
     */
    public function isOverdue(): bool
    {
        return $this->due_at !== null
            && ! in_array($this->status, [InvoiceStatus::PAID, InvoiceStatus::VOID], true)
            && $this->due_at->lt(today());
    }

    /**
     * Whether today is the due date of a document still owed: the last day
     * before it becomes overdue. The pages say "Due today" then, in place of
     * the overdue notice they used to show from 05:30 in India.
     */
    public function isDueToday(): bool
    {
        return $this->due_at !== null
            && ! in_array($this->status, [InvoiceStatus::PAID, InvoiceStatus::VOID], true)
            && $this->due_at->isToday();
    }

    /**
     * Whole days since the due date passed, or null when not overdue. Never
     * zero: a document due today is not overdue, and one due yesterday is one
     * day late whatever the hour.
     */
    public function daysOverdue(): ?int
    {
        if (! $this->isOverdue()) {
            return null;
        }

        return (int) $this->due_at->copy()->startOfDay()->diffInDays(today());
    }

    /**
     * A reminder only makes sense for an invoice that went out and is still owed.
     * scopeRemindable() is the query form; keep the two in step.
     */
    public function canBeReminded(): bool
    {
        return $this->isInvoice()
            && in_array($this->status, [InvoiceStatus::SENT, InvoiceStatus::PARTIALLY_PAID], true)
            && $this->remaining_balance > 0;
    }

    public function isFullyPaid(): bool
    {
        return $this->amount_paid >= $this->total;
    }

    public function isPartiallyPaid(): bool
    {
        return $this->amount_paid > 0 && $this->amount_paid < $this->total;
    }

    /**
     * What the payments settle: the cash received plus the TDS the customer
     * withheld from it, which they pay to the government on our behalf.
     */
    public function settledByPayments(): int
    {
        return (int) $this->payments()->sum(DB::raw('amount + tds_amount'));
    }

    /**
     * Whether a payment can be recorded against this document.
     *
     * An estimate never takes one, and a void invoice is closed. A draft does:
     * a payment means it reached the customer, however it got there, and the
     * payment moves it on to Partially Paid or Paid. PaymentService enforces
     * this; the document pages read it to decide whether to offer the button.
     */
    public function acceptsPayments(): bool
    {
        return $this->isInvoice() && $this->status !== InvoiceStatus::VOID;
    }

    /**
     * Recalculate amount_paid from payments and update status accordingly.
     *
     * A void invoice stays void. A payment recorded before it was voided can
     * still be deleted as a correction, but that must not reopen it.
     */
    public function recalculatePaymentStatus(): void
    {
        if ($this->status === InvoiceStatus::VOID) {
            $this->update(['amount_paid' => $this->settledByPayments()]);

            return;
        }

        $totalPaid = $this->settledByPayments();

        $this->update([
            'amount_paid' => $totalPaid,
            'status' => InvoiceStatus::fromPayments($totalPaid, $this->total),
        ]);
    }

    /**
     * The status to offer in place of a saved one that does not belong to this
     * document's type, or null when the saved one does.
     *
     * Only documents saved before statuses were per type need one: an invoice
     * left "Accepted", or an estimate marked paid. The edit form opens with
     * this selected and says why, so the change is seen before it is saved
     * rather than made behind the user's back. An invoice takes what its
     * payments say; an estimate marked paid had been agreed to.
     */
    public function correctedStatus(): ?InvoiceStatus
    {
        if ($this->status === null || $this->status->appliesTo($this->type)) {
            return null;
        }

        return $this->isEstimate()
            ? InvoiceStatus::ACCEPTED
            : InvoiceStatus::fromPayments((int) $this->amount_paid, (int) $this->total);
    }

    public function getPaymentPercentageAttribute(): float
    {
        if ($this->total === 0) {
            return 100.0;
        }

        return round(($this->amount_paid / $this->total) * 100, 1);
    }

    public function getCurrencySymbolAttribute(): string
    {
        return Money::{$this->currency->value}(0)->getCurrency()->getSymbol();
    }

    public function isGstInvoice(): bool
    {
        $orgLocation = $this->organizationLocation;

        return $this->isInvoice() && ! empty($orgLocation?->tax_id) && (bool) $orgLocation?->isIndian();
    }

    public function hasShippingAddress(): bool
    {
        $shipping = $this->customerShippingLocation;

        return $shipping !== null && $shipping->id !== $this->customerLocation?->id;
    }

    /**
     * The GST place of supply as "State (code)", or null when not applicable
     * (no state set, or the customer is an overseas/export supply).
     */
    public function placeOfSupplyLabel(): ?string
    {
        if ($this->customer?->isOverseas() || ! $this->place_of_supply) {
            return null;
        }

        return IndianState::tryFrom($this->place_of_supply)?->displayName()
            ?? $this->place_of_supply;
    }

    public function paymentTermsLabel(): ?string
    {
        if (! $this->issued_at || ! $this->due_at) {
            return null;
        }

        $daysDiff = (int) $this->issued_at->diffInDays($this->due_at);

        return match ($daysDiff) {
            0 => 'Due on Receipt',
            7 => 'Net 7',
            15 => 'Net 15',
            30 => 'Net 30',
            45 => 'Net 45',
            60 => 'Net 60',
            90 => 'Net 90',
            default => "Due in {$daysDiff} ".Str::plural('day', $daysDiff),
        };
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments');
    }

    /**
     * Lightweight list of the invoice's attachments for the frontend. The URL
     * points at an authorized view route rather than the raw storage URL.
     *
     * @return array<int, array{id: int, name: string, size: int, mime: string, extension: string, url: string}>
     */
    public function attachmentsForDisplay(): array
    {
        return $this->getMedia('attachments')
            ->map(fn (Media $media): array => [
                'id' => $media->id,
                'name' => $media->file_name,
                'size' => $media->size,
                'mime' => $media->mime_type ?? 'application/octet-stream',
                'extension' => strtolower(pathinfo($media->file_name, PATHINFO_EXTENSION)),
                'url' => route('invoices.attachments.show', [
                    'invoice' => $this->id,
                    'media' => $media->id,
                ]),
            ])
            ->all();
    }
}
