<?php

namespace App\Mcp\Tools;

use App\Currency;
use App\Enums\ReportPeriod;
use App\Mcp\Concerns\FormatsMoney;
use App\Mcp\Concerns\ResolvesActingOrganization;
use App\Mcp\Concerns\ResolvesReportRange;
use App\Models\InvoiceItem;
use App\Services\TaxReport;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Query\Builder;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Description(
    'The services and products that earned the most for the current organization in a period, by line '
    .'item on invoices issued in it (drafts, voided invoices and estimates excluded), before tax. Lines '
    .'with the same description count as one. Ranked separately for each currency, never converted.'
)]
#[Name('top-items')]
class TopItemsTool extends Tool
{
    use FormatsMoney, ResolvesActingOrganization, ResolvesReportRange;

    private const MAX_ITEMS = 50;

    private const ITEM_KEY = 'lower(trim(invoice_items.description))';

    private const LINE_AMOUNT = 'coalesce(sum(invoice_items.quantity * invoice_items.unit_price), 0)';

    public function handle(Request $request, TaxReport $report): Response|ResponseFactory
    {
        $organization = $this->actingOrganization($request);

        if ($organization instanceof Response) {
            return $organization;
        }

        $validated = $request->validate([
            ...$this->rangeRules(),
            'matching' => 'string|max:255',
            'limit' => 'integer|min:1|max:'.self::MAX_ITEMS,
        ], [
            ...$this->rangeMessages(),
            'limit.max' => 'limit cannot exceed '.self::MAX_ITEMS.'. Use "matching" to narrow instead.',
        ]);

        ['start' => $start, 'end' => $end] = $this->reportRange($validated, $organization, ReportPeriod::THIS_YEAR);
        $limit = (int) ($validated['limit'] ?? 10);
        $matching = trim((string) ($validated['matching'] ?? ''));

        // Items carry no organization of their own: they are reached only
        // through the invoices the organization billed in the period.
        $lines = InvoiceItem::query()
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->whereIn('invoice_items.invoice_id', $report->invoices($organization, $start, $end)->select('invoices.id'))
            ->when($matching !== '', fn ($query) => $query->whereLike('invoice_items.description', '%'.$matching.'%'))
            ->toBase();

        $currencies = (clone $lines)
            ->selectRaw('invoices.currency as currency, '.self::LINE_AMOUNT.' as amount, count(distinct '.self::ITEM_KEY.') as item_count')
            ->groupBy('invoices.currency')
            ->orderBy('invoices.currency')
            ->get();

        return Response::structured([
            'organization' => $organization->name,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'note' => 'Amounts are before tax. "total" is every matching line, not only the items listed. '
                .'Totals are per currency and must not be added across currencies.',
            'by_currency' => $currencies->map(function (object $row) use ($lines, $limit): array {
                $currency = Currency::from($row->currency);
                $items = $this->rank($lines, $currency, $limit);

                return [
                    'currency' => $currency->value,
                    ...$this->money('total', (int) $row->amount, $currency),
                    'item_count' => (int) $row->item_count,
                    'returned_count' => count($items),
                    'truncated' => (int) $row->item_count > count($items),
                    'items' => $items,
                ];
            })->all(),
        ]);
    }

    /**
     * The biggest items among the lines billed in one currency.
     *
     * @return list<array<string, mixed>>
     */
    private function rank(Builder $lines, Currency $currency, int $limit): array
    {
        return (clone $lines)
            ->where('invoices.currency', $currency->value)
            ->selectRaw('min(invoice_items.description) as description, max(invoice_items.sac_code) as sac_code, '
                .'sum(invoice_items.quantity) as quantity, count(distinct invoice_items.invoice_id) as invoice_count, '
                .self::LINE_AMOUNT.' as amount')
            ->groupByRaw(self::ITEM_KEY)
            ->orderByDesc('amount')
            ->orderByRaw(self::ITEM_KEY)
            ->limit($limit)
            ->get()
            ->values()
            ->map(fn (object $item, int $index): array => [
                'rank' => $index + 1,
                'description' => trim($item->description),
                'sac_code' => $item->sac_code,
                'quantity' => (int) $item->quantity,
                'invoice_count' => (int) $item->invoice_count,
                ...$this->money('amount', (int) $item->amount, $currency),
            ])
            ->all();
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->rangeSchema($schema, 'Defaults to this_year.'),

            'matching' => $schema->string()
                ->description('Only lines whose description contains this, case-insensitive.'),

            'limit' => $schema->integer()
                ->min(1)
                ->max(self::MAX_ITEMS)
                ->description('How many items to list per currency, 1-'.self::MAX_ITEMS.'. Defaults to 10.')
                ->default(10),
        ];
    }
}
