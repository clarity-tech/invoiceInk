<?php

namespace App\Ai\Tools;

use App\Enums\ReportPeriod;
use App\Services\TaxReport;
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
            'period' => $schema->string()->enum(array_column(ReportPeriod::cases(), 'value'))->description('The period. Defaults to this_month.'),
            'customer' => $schema->string()->description('Only this customer, by the name used in this conversation, such as "Customer 2".'),
        ];
    }

    protected function lookup(Request $request): array
    {
        $customerId = $this->customerId($request);
        ['label' => $period, 'start' => $start, 'end' => $end] = $this->period($request, ReportPeriod::THIS_MONTH);

        $totals = app(TaxReport::class)->totals($this->run->organization, $start, $end, $customerId);

        $result = [];
        $rows = [];

        foreach ($totals as $code => $total) {
            $currency = $total->currency;

            $lines = [
                'Taxable value' => $total->taxable,
                'Tax charged' => $total->tax,
                ...$total->components,
                'TCS added' => $total->tcs,
                'TDS expected on these invoices' => $total->tdsOnInvoices,
                'TDS withheld on payments' => $total->tdsWithheld,
            ];

            foreach ($lines as $label => $amount) {
                if ($amount > 0) {
                    $rows[] = ['href' => null, 'cells' => ['item' => $label, 'amount' => $this->money($amount, $currency)]];
                }
            }

            $result[] = [
                'currency' => $code,
                'invoice_count' => $total->invoiceCount,
                'taxable_value' => $this->amount($total->taxable, $currency),
                'tax_charged' => $this->amount($total->tax, $currency),
                'gst_split' => array_map(fn (int $amount): array => $this->amount($amount, $currency), $total->components),
                'tcs_added' => $this->amount($total->tcs, $currency),
                'tds_expected_on_invoices' => $this->amount($total->tdsOnInvoices, $currency),
                'tds_withheld_on_payments' => $this->amount($total->tdsWithheld, $currency),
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
