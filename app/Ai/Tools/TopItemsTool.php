<?php

namespace App\Ai\Tools;

use App\Casts\ExchangeRateCast;
use App\Enums\ReportPeriod;
use App\Models\InvoiceItem;
use App\Services\DashboardFigures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

/**
 * What earns the most, by line item. A description is free text that can name
 * a customer or a person, so it goes to the person's table only; the model is
 * told the rank, the SAC code and the figures.
 */
class TopItemsTool extends InkyTool
{
    use PicksPeriod;

    public function name(): string
    {
        return 'top_items';
    }

    public function label(): string
    {
        return 'Ranking what you sell';
    }

    public function description(): string
    {
        return 'The services and products that brought in the most in a period, by line item on issued invoices (not drafts '
            .'or voided), before tax, converted to the home currency. Lines with the same description count as one. You are '
            .'not given the descriptions: the person sees them in the table, so refer to a row by its rank ("the first row"). '
            .'"matching" narrows to descriptions containing a word the person used, such as "hosting".';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'period' => $schema->string()->enum(array_column(ReportPeriod::cases(), 'value'))->description('The period. Defaults to this_year.'),
            'matching' => $schema->string()->description('Only lines whose description contains this.'),
            'limit' => $schema->integer()->min(1)->max(15)->description('How many. Defaults to 8.'),
        ];
    }

    protected function lookup(Request $request): array
    {
        $limit = min(15, max(1, $request->integer('limit', 8)));
        $matching = mb_strtolower(trim((string) $request->string('matching')));
        $home = $this->homeCurrency();
        $scale = ExchangeRateCast::SCALE;

        $figures = app(DashboardFigures::class);
        ['label' => $period, 'start' => $start, 'end' => $end] = $this->period($request, ReportPeriod::THIS_YEAR);

        $lines = InvoiceItem::query()
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->whereIn('invoice_items.invoice_id', $figures->invoices($this->run->organization)
                ->billed()
                ->whereBetween('issued_at', [$start, $end])
                ->select('invoices.id'))
            ->when($matching !== '', fn ($query) => $query->whereRaw('lower(invoice_items.description) like ?', ['%'.addcslashes($matching, '%_\\').'%']))
            ->toBase();

        $amount = "coalesce(sum(invoice_items.quantity * invoice_items.unit_price * invoices.exchange_rate / {$scale}), 0)";
        $all = (int) round((float) (clone $lines)->selectRaw("{$amount} as amount")->value('amount'));

        $top = $lines
            ->selectRaw("min(invoice_items.description) as description, max(invoice_items.sac_code) as sac_code,
                sum(invoice_items.quantity) as quantity, count(distinct invoice_items.invoice_id) as invoices, {$amount} as amount")
            ->groupByRaw('lower(trim(invoice_items.description))')
            ->orderByDesc('amount')
            ->orderByRaw('lower(trim(invoice_items.description))')
            ->limit($limit)
            ->get();

        if ($top->isNotEmpty()) {
            $this->run->figures->add([
                'kind' => 'table',
                'title' => 'Top items, '.strtolower($period),
                'columns' => [
                    ['key' => 'item', 'label' => 'Item', 'align' => 'left', 'kind' => 'text'],
                    ['key' => 'invoices', 'label' => 'Invoices', 'align' => 'right', 'kind' => 'text'],
                    ['key' => 'amount', 'label' => 'Before tax', 'align' => 'right', 'kind' => 'money'],
                ],
                'rows' => $top->map(fn (object $row): array => [
                    'href' => null,
                    'cells' => [
                        'item' => $row->description,
                        'invoices' => (string) $row->invoices,
                        'amount' => $this->money((int) round((float) $row->amount), $home),
                    ],
                ])->all(),
                'note' => null,
            ]);
        }

        return [
            'period' => $period,
            'home_currency' => $home->value,
            'all_matching_lines' => $this->amount($all, $home),
            'items' => $top->values()->map(fn (object $row, int $index): array => [
                'rank' => $index + 1,
                'sac_code' => $row->sac_code,
                'quantity' => (int) $row->quantity,
                'invoice_count' => (int) $row->invoices,
                'amount' => $this->amount((int) round((float) $row->amount), $home),
            ])->all(),
            'note' => 'Before tax. Other currencies are converted at each invoice\'s own exchange rate.',
        ];
    }
}
