<?php

namespace App\Ai\Tools;

use App\Currency;
use App\Models\Invoice;
use App\Services\DashboardFigures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

/**
 * GST charged, and TDS and TCS, for a period. Each currency is kept apart, as
 * a return is filed on what the documents say, not on a conversion.
 */
class TaxSummaryTool extends InkyTool
{
    use PicksPeriod;

    public function name(): string
    {
        return 'tax_summary';
    }

    public function label(): string
    {
        return 'Adding up the tax';
    }

    public function description(): string
    {
        return 'GST and other tax for a period, one set of totals per currency: the taxable value and tax charged on invoices '
            .'issued in it (not drafts or voided), split into CGST, SGST, UTGST and IGST where the invoice has that split; '
            .'TCS added and TDS expected on those invoices; and the TDS customers actually withheld on payments dated in it. '
            .'Use it for "how much GST did we charge" or "how much TDS was deducted".';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'period' => $schema->string()->enum(array_keys(self::PERIODS))->description('The period. Defaults to this_month.'),
            'customer' => $schema->string()->description('Only this customer, by the name used in this conversation, such as "Customer 2".'),
        ];
    }

    protected function lookup(Request $request): array
    {
        $customerId = $this->customerId($request);

        $figures = app(DashboardFigures::class);
        ['label' => $period, 'start' => $start, 'end' => $end] = $this->period($request, 'this_month');

        /** @var array<string, array{invoices: int, taxable: int, tax: int, tcs: int, tds_on_invoices: int, tds_withheld: int, components: array<string, int>}> $totals */
        $totals = [];
        $empty = ['invoices' => 0, 'taxable' => 0, 'tax' => 0, 'tcs' => 0, 'tds_on_invoices' => 0, 'tds_withheld' => 0, 'components' => []];

        $invoices = $figures->invoices($this->run->organization)
            ->billed()
            ->whereBetween('issued_at', [$start, $end])
            ->when($customerId, fn ($query) => $query->where('customer_id', $customerId))
            ->lazyById(200);

        /** @var Invoice $invoice */
        foreach ($invoices as $invoice) {
            $code = $invoice->currency->value;
            $totals[$code] ??= $empty;
            $totals[$code]['invoices']++;
            $totals[$code]['taxable'] += (int) $invoice->subtotal;
            $totals[$code]['tax'] += (int) $invoice->tax;
            $totals[$code]['tcs'] += (int) $invoice->tcs_amount;
            $totals[$code]['tds_on_invoices'] += (int) $invoice->tds_amount;

            // The split as saved on the invoice, which is what its document prints.
            foreach ($invoice->tax_breakdown ?? [] as $component => $amount) {
                $totals[$code]['components'][$component] = ($totals[$code]['components'][$component] ?? 0) + $amount;
            }
        }

        $withheld = $figures->payments($this->run->organization, $start, $end)
            ->when($customerId, fn ($query) => $query->where('invoices.customer_id', $customerId))
            ->selectRaw('invoices.currency as currency, coalesce(sum(payments.tds_amount), 0) as tds')
            ->groupBy('invoices.currency')
            ->get();

        foreach ($withheld as $row) {
            if ((int) $row->tds > 0) {
                $totals[$row->currency] ??= $empty;
                $totals[$row->currency]['tds_withheld'] = (int) $row->tds;
            }
        }

        ksort($totals);
        $result = [];
        $rows = [];

        foreach ($totals as $code => $total) {
            $currency = Currency::from($code);
            ksort($total['components']);

            $lines = [
                'Taxable value' => $total['taxable'],
                'Tax charged' => $total['tax'],
                ...$total['components'],
                'TCS added' => $total['tcs'],
                'TDS expected on these invoices' => $total['tds_on_invoices'],
                'TDS withheld on payments' => $total['tds_withheld'],
            ];

            foreach ($lines as $label => $amount) {
                if ($amount > 0) {
                    $rows[] = ['href' => null, 'cells' => ['item' => $label, 'amount' => $this->money($amount, $currency)]];
                }
            }

            $result[] = [
                'currency' => $code,
                'invoice_count' => $total['invoices'],
                'taxable_value' => $this->amount($total['taxable'], $currency),
                'tax_charged' => $this->amount($total['tax'], $currency),
                'gst_split' => array_map(fn (int $amount): array => $this->amount($amount, $currency), $total['components']),
                'tcs_added' => $this->amount($total['tcs'], $currency),
                'tds_expected_on_invoices' => $this->amount($total['tds_on_invoices'], $currency),
                'tds_withheld_on_payments' => $this->amount($total['tds_withheld'], $currency),
            ];
        }

        if ($rows !== []) {
            $this->run->figures->add([
                'kind' => 'table',
                'title' => 'Tax, '.strtolower($period),
                'columns' => [
                    ['key' => 'item', 'label' => 'Item', 'align' => 'left', 'kind' => 'text'],
                    ['key' => 'amount', 'label' => 'Amount', 'align' => 'right', 'kind' => 'money'],
                ],
                'rows' => $rows,
                'note' => null,
            ]);
        }

        return [
            'period' => $period,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'by_currency' => $result,
            'note' => 'Tax charged follows the invoice date; TDS withheld follows the payment date, so the two TDS figures can differ. '
                .'This is a summary of what is recorded here, not a filed return.',
        ];
    }
}
