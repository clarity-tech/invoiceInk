<?php

namespace App\Support;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The invoice list's sort order, read from `sort` and `direction` in the
 * query string. Only the columns below are accepted. Anything else, or no
 * sort at all, leaves the list newest first, as it has always been.
 */
final class InvoiceListSort
{
    /**
     * Each sortable column and the direction a first click sorts it in: the
     * order most often wanted, so biggest totals and latest documents come
     * first, while numbers and due dates run in sequence.
     */
    public const COLUMNS = [
        'number' => 'asc',
        'total' => 'desc',
        'issued' => 'desc',
        'due' => 'asc',
    ];

    private function __construct(
        public readonly ?string $column,
        public readonly ?string $direction,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $column = $request->query('sort');

        if (! is_string($column) || ! array_key_exists($column, self::COLUMNS)) {
            return new self(null, null);
        }

        $direction = $request->query('direction');

        return new self(
            $column,
            in_array($direction, ['asc', 'desc'], true) ? $direction : self::COLUMNS[$column],
        );
    }

    /** @param  Builder<Invoice>  $query */
    public function apply(Builder $query): void
    {
        $direction = $this->direction ?? 'desc';

        match ($this->column) {
            // Length first, so INV-26999 sorts before INV-261000: a sequence
            // that outgrows its padding gets longer, it does not wrap.
            'number' => $query->orderByRaw("length(invoice_number) {$direction}")
                ->orderBy('invoice_number', $direction),
            // By what each document is worth in the organization's currency,
            // so an AED invoice sits among INR ones by value rather than by
            // its raw number of fils. Multiplying by 1.0 first keeps MySQL in
            // DECIMAL: total times a micro-unit rate can outgrow BIGINT.
            'total' => $query->orderByRaw("total * 1.0 * exchange_rate {$direction}"),
            // Undated documents (drafts, mostly) go last either way, rather
            // than leading an ascending sort as NULLs otherwise would.
            'issued' => $query->orderByRaw('issued_at is null')->orderBy('issued_at', $direction),
            'due' => $query->orderByRaw('due_at is null')->orderBy('due_at', $direction),
            default => $query->latest(),
        };

        // Ties need a fixed order, or a row can show on two pages and on none.
        if ($this->column !== null) {
            $query->orderBy('id', $direction);
        }
    }

    /** @return array{sort: ?string, direction: ?string} */
    public function toArray(): array
    {
        return ['sort' => $this->column, 'direction' => $this->direction];
    }
}
