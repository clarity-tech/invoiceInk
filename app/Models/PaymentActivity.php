<?php

namespace App\Models;

use App\Currency;
use App\Enums\PaymentActivityEvent;
use App\Models\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * One line of the payment audit trail: a payment was recorded, edited or
 * deleted, by whom, when, and what changed.
 *
 * PaymentService writes these inside the transaction that makes the change, so
 * a change and its trail are saved together or not at all. Rows are never
 * updated.
 *
 * The invoice's `payments` hold what is true now; this holds how it got there.
 * `payment_id` is a plain number so an entry outlives the payment it describes.
 */
class PaymentActivity extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    /** How many entries the invoice page carries; older ones stay in the table. */
    public const SHOWN = 20;

    /** A field's text is cut to this many characters in a one-line description. */
    private const VALUE_LIMIT = 40;

    protected $fillable = [
        'organization_id',
        'invoice_id',
        'payment_id',
        'user_id',
        'user_name',
        'event',
        'currency',
        'old_values',
        'new_values',
    ];

    protected function casts(): array
    {
        return [
            'event' => PaymentActivityEvent::class,
            'currency' => Currency::class,
            'old_values' => 'array',
            'new_values' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new OrganizationScope);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param Builder<self> $query */
    public function scopeForOrganization(Builder $query, int $organizationId): Builder
    {
        return $query->where('organization_id', $organizationId);
    }

    /**
     * Newest first. Entries made in the same second share a timestamp, so the
     * id settles their order.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * Who did it, as the entry should read: the name saved at the time, or
     * "System" when nobody was signed in.
     */
    public function actorName(): string
    {
        return $this->user_name ?? __('messages.payment_activity.system');
    }

    /**
     * The entry as one line of plain text, such as "Priya edited a payment:
     * Amount ₹500.00 → ₹700.00, Reference TXN-1 → TXN-2".
     *
     * Plain text on purpose: a reference or a note is typed by a person, so
     * the page prints this as text and never as markup.
     */
    public function description(): string
    {
        return __('messages.payment_activity.'.$this->event->value, [
            'actor' => $this->actorName(),
            'details' => match ($this->event) {
                PaymentActivityEvent::EDITED => $this->changeList(),
                PaymentActivityEvent::RECORDED => $this->valueList($this->new_values ?? []),
                PaymentActivityEvent::DELETED => $this->valueList($this->old_values ?? []),
            },
        ]);
    }

    /**
     * What the invoice page needs of an entry.
     *
     * @return array{id: int, event: string, actor_name: string, description: string, created_at: string|null}
     */
    public function forPage(): array
    {
        return [
            'id' => $this->id,
            'event' => $this->event->value,
            'actor_name' => $this->actorName(),
            'description' => $this->description(),
            'created_at' => $this->created_at?->toJSON(),
        ];
    }

    /** "Amount ₹500.00 → ₹700.00, Reference none → TXN-2": only what changed. */
    private function changeList(): string
    {
        $old = $this->old_values ?? [];

        return collect($this->new_values ?? [])
            ->map(fn (mixed $to, string $field): string => __('messages.payment_activity.change', [
                'field' => __("messages.payment_activity.fields.{$field}"),
                'from' => $this->display($field, $old[$field] ?? null),
                'to' => $this->display($field, $to),
            ]))
            ->implode(', ');
    }

    /**
     * "Amount ₹500.00, Payment date 27 Mar 2026": what was there, leaving out
     * what was empty, and the TDS fields when no TDS was withheld.
     *
     * @param  array<string, mixed>  $values
     */
    private function valueList(array $values): string
    {
        return collect($values)
            ->reject(fn (mixed $value): bool => $value === null || $value === '' || $value === 0)
            ->map(fn (mixed $value, string $field): string => __("messages.payment_activity.fields.{$field}").' '.$this->display($field, $value))
            ->implode(', ');
    }

    private function display(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return __('messages.payment_activity.none');
        }

        return match ($field) {
            'amount', 'tds_amount' => $this->currency->formatAmount((int) $value),
            // In the organization's currency, whatever the invoice is in.
            'received_amount' => $this->organization?->currency?->formatAmount((int) $value) ?? (string) $value,
            'payment_date' => Carbon::parse($value)->format('j M Y'),
            'payment_method' => $this->methodLabel((string) $value),
            default => Str::limit((string) $value, self::VALUE_LIMIT),
        };
    }

    private function methodLabel(string $method): string
    {
        $key = "documents.payment_methods.{$method}";

        return Lang::has($key) ? __($key) : Str::headline($method);
    }
}
