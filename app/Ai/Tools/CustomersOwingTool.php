<?php

namespace App\Ai\Tools;

use App\Casts\ExchangeRateCast;
use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class CustomersOwingTool extends InkyTool
{
    public function name(): string
    {
        return 'customers_owing';
    }

    public function label(): string
    {
        return 'Checking who owes you';
    }

    public function description(): string
    {
        return 'The customers who owe the most right now, largest first: how many open invoices each has, how many are overdue, '
            .'the oldest due date and the amount owed, converted to the home currency at each invoice\'s own exchange rate. '
            .'Use it for "who owes me the most" or "who should I chase".';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'overdue_only' => $schema->boolean()->description('Count only invoices already past their due date.'),
            'limit' => $schema->integer()->min(1)->max(15)->description('How many customers. Defaults to 8.'),
        ];
    }

    protected function lookup(Request $request): array
    {
        $scale = ExchangeRateCast::SCALE;
        $today = $this->run->today->copy()->startOfDay();
        $limit = min(15, max(1, $request->integer('limit', 8)));
        $home = $this->homeCurrency();

        $rows = Invoice::query()
            ->forOrganization($this->run->organization->id)
            ->outstanding()
            ->when($request->boolean('overdue_only'), fn ($query) => $query->where('due_at', '<', $today))
            ->toBase()
            ->selectRaw(
                "customer_id, count(*) as documents, count(case when due_at < ? then 1 end) as overdue_documents, min(due_at) as oldest_due, coalesce(sum(case when amount_paid < total then (total - amount_paid) * exchange_rate / {$scale} else 0 end), 0) as owed",
                [$today->toDateString()]
            )
            ->groupBy('customer_id')
            ->orderByDesc('owed')
            ->limit($limit)
            ->get();

        $names = Customer::withTrashed()->withoutGlobalScopes()
            ->where('organization_id', $this->run->organization->id)
            ->whereIn('id', $rows->pluck('customer_id'))
            ->pluck('name', 'id');

        if ($rows->isNotEmpty()) {
            $this->run->figures->add([
                'kind' => 'table',
                'title' => $request->boolean('overdue_only') ? 'Who is overdue' : 'Who owes you',
                'columns' => [
                    ['key' => 'customer', 'label' => 'Customer', 'align' => 'left', 'kind' => 'text'],
                    ['key' => 'open', 'label' => 'Open', 'align' => 'right', 'kind' => 'text'],
                    ['key' => 'overdue', 'label' => 'Overdue', 'align' => 'right', 'kind' => 'text'],
                    ['key' => 'oldest', 'label' => 'Oldest due', 'align' => 'left', 'kind' => 'date'],
                    ['key' => 'owed', 'label' => 'Owed', 'align' => 'right', 'kind' => 'money'],
                ],
                'rows' => $rows->map(fn ($row): array => [
                    'href' => route('customers.show', $row->customer_id, false),
                    'cells' => [
                        'customer' => $names[$row->customer_id] ?? 'Unknown',
                        'open' => (string) $row->documents,
                        'overdue' => (string) $row->overdue_documents,
                        'oldest' => $row->oldest_due ? substr((string) $row->oldest_due, 0, 10) : null,
                        'owed' => $this->money((int) $row->owed, $home),
                    ],
                ])->all(),
                'note' => "Converted to {$home->value} at each invoice's own rate.",
            ]);
        }

        return [
            'home_currency' => $home->value,
            'customers' => $rows->map(fn ($row): array => [
                'customer' => $this->run->masker->aliasForId((int) $row->customer_id),
                'open_invoices' => (int) $row->documents,
                'overdue_invoices' => (int) $row->overdue_documents,
                'oldest_due_date' => $row->oldest_due ? substr((string) $row->oldest_due, 0, 10) : null,
                'owed' => $this->amount((int) $row->owed, $home),
            ])->all(),
            'note' => "Amounts are converted to {$home->value} at each invoice's own exchange rate, so they add up. Drafts with a balance are counted as open.",
        ];
    }
}
