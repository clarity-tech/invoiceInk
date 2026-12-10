<?php

namespace App\Ai\Tools;

use App\Services\DashboardFigures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class BusinessSnapshotTool extends InkyTool
{
    private const PERIODS = [
        'this_week' => 'This week',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'this_quarter' => 'This quarter',
        'this_year' => 'This year',
        'all_time' => 'All time',
    ];

    public function name(): string
    {
        return 'business_snapshot';
    }

    public function label(): string
    {
        return 'Checking the numbers';
    }

    public function description(): string
    {
        return 'The headline figures for a period, exactly as the dashboard shows them: invoiced (documents issued in the '
            .'period, not drafts or voided), collected (payments dated in the period, whenever the invoice was issued), and '
            .'what is owed and overdue right now. Everything is converted to the home currency at each invoice\'s own '
            .'exchange rate. Use it for totals; use monthly_trend to compare months.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'period' => $schema->string()
                ->enum(array_keys(self::PERIODS))
                ->description('The period to report on. Defaults to this_month.'),
        ];
    }

    protected function lookup(Request $request): array
    {
        $period = (string) $request->string('period');
        $period = array_key_exists($period, self::PERIODS) ? $period : 'this_month';

        $figures = app(DashboardFigures::class);
        $range = $figures->range($period);
        $stats = $figures->stats($range, $this->run->organization);
        $home = $this->homeCurrency();

        $this->run->figures->add([
            'kind' => 'stat',
            'title' => self::PERIODS[$period],
            'stats' => [
                ['label' => 'Invoiced', 'value' => $this->money($stats['total_revenue'], $home), 'tone' => 'default', 'hint' => $stats['invoice_count'].' '.str('invoice')->plural($stats['invoice_count'])],
                ['label' => 'Collected', 'value' => $this->money($stats['total_collected'], $home), 'tone' => 'good', 'hint' => $stats['payment_count'].' '.str('payment')->plural($stats['payment_count'])],
                ['label' => 'Owed now', 'value' => $this->money($stats['total_outstanding'], $home), 'tone' => 'warn', 'hint' => 'all periods'],
                ['label' => 'Overdue now', 'value' => $this->money($stats['overdue_amount'], $home), 'tone' => $stats['overdue_count'] > 0 ? 'bad' : 'default', 'hint' => $stats['overdue_count'].' overdue'],
            ],
            'note' => $stats['owed_in_other_currency'] ? "Converted to {$home->value} at each invoice's own rate." : null,
        ]);

        return [
            'period' => self::PERIODS[$period],
            'from' => $range['start']->toDateString(),
            'to' => $range['end']->toDateString(),
            'home_currency' => $home->value,
            'invoiced' => [...$this->amount($stats['total_revenue'], $home), 'invoice_count' => $stats['invoice_count'], 'paid_in_full_count' => $stats['paid_count']],
            'collected' => [...$this->amount($stats['total_collected'], $home), 'payment_count' => $stats['payment_count']],
            'owed_now' => [...$this->amount($stats['total_outstanding'], $home), 'includes_other_currencies' => $stats['owed_in_other_currency']],
            'overdue_now' => [...$this->amount($stats['overdue_amount'], $home), 'invoice_count' => $stats['overdue_count']],
            'note' => 'Invoiced and collected follow the period. Owed and overdue are as of today, whatever the period. '
                .'Amounts in other currencies are converted to the home currency at each invoice\'s own exchange rate.',
        ];
    }
}
