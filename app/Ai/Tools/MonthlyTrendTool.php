<?php

namespace App\Ai\Tools;

use App\Services\DashboardFigures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class MonthlyTrendTool extends InkyTool
{
    public function name(): string
    {
        return 'monthly_trend';
    }

    public function label(): string
    {
        return 'Looking at the months';
    }

    public function description(): string
    {
        return 'Month by month, oldest first: how much was invoiced (by the month an invoice was issued; drafts and voids '
            .'left out) and how much was collected (by the month the payment was dated). In the home currency. Use it to '
            .'compare months, spot a slow one, or see whether collections keep up with invoicing.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'months' => $schema->integer()->min(2)->max(12)->description('How many months, ending with this one. Defaults to 6.'),
        ];
    }

    protected function lookup(Request $request): array
    {
        $count = min(12, max(2, $request->integer('months', 6)));
        $home = $this->homeCurrency();
        $months = app(DashboardFigures::class)->monthlyTrend($this->run->organization, $count);

        $this->run->figures->add([
            'kind' => 'bars',
            'title' => "Invoiced and collected, last {$count} months",
            'currency' => $home->value,
            'series' => [['key' => 'invoiced', 'label' => 'Invoiced'], ['key' => 'collected', 'label' => 'Collected']],
            'points' => array_map(fn (array $month): array => [
                'label' => $month['label'],
                'short' => $month['short'],
                'values' => ['invoiced' => $month['invoiced'], 'collected' => $month['collected']],
            ], $months),
        ]);

        return [
            'home_currency' => $home->value,
            'months' => array_map(fn (array $month): array => [
                'month' => $month['label'],
                'invoiced' => $this->amount($month['invoiced'], $home),
                'collected' => $this->amount($month['collected'], $home),
            ], $months),
            'note' => 'Converted to the home currency at each invoice\'s own exchange rate. A payment counts in the month it was dated, '
                .'so collected can exceed invoiced in a month.',
        ];
    }
}
