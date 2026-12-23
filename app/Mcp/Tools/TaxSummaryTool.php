<?php

namespace App\Mcp\Tools;

use App\Enums\ReportPeriod;
use App\Mcp\Concerns\FormatsMoney;
use App\Mcp\Concerns\ResolvesActingOrganization;
use App\Mcp\Concerns\ResolvesReportRange;
use App\Services\TaxReport;
use App\ValueObjects\TaxTotals;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Description(
    'GST and other tax for the current organization over a period, per currency: the taxable value and '
    .'tax charged on invoices issued in it (drafts, voided invoices and estimates excluded), split into '
    .'CGST, SGST, UTGST and IGST where the invoices carry that split; TCS added and TDS expected on '
    .'those invoices; and the TDS customers actually withheld on payments dated in it. These are the '
    .'figures of the web app\'s Reports page: a summary of what is recorded, not a filed return.'
)]
#[Name('tax-summary')]
class TaxSummaryTool extends Tool
{
    use FormatsMoney, ResolvesActingOrganization, ResolvesReportRange;

    public function handle(Request $request, TaxReport $report): Response|ResponseFactory
    {
        $organization = $this->actingOrganization($request);

        if ($organization instanceof Response) {
            return $organization;
        }

        $validated = $request->validate($this->rangeRules(), $this->rangeMessages());

        ['start' => $start, 'end' => $end] = $this->reportRange($validated, $organization, ReportPeriod::THIS_MONTH);

        return Response::structured([
            'organization' => $organization->name,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'note' => 'Tax charged follows the invoice date and TDS withheld the payment date, so the two TDS '
                .'figures can differ. Nothing is converted: totals are per currency and must not be added '
                .'across currencies.',
            'by_currency' => array_values(array_map(
                $this->currencyTotals(...),
                $report->totals($organization, $start, $end),
            )),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function currencyTotals(TaxTotals $totals): array
    {
        $currency = $totals->currency;
        $components = [];

        foreach ($totals->components as $label => $amount) {
            $components[] = ['label' => $label, ...$this->money('amount', $amount, $currency)];
        }

        return [
            'currency' => $currency->value,
            'invoice_count' => $totals->invoiceCount,
            ...$this->money('taxable_value', $totals->taxable, $currency),
            ...$this->money('tax', $totals->tax, $currency),
            'tax_components' => $components,
            ...$this->money('tcs', $totals->tcs, $currency),
            ...$this->money('tds_expected_on_invoices', $totals->tdsOnInvoices, $currency),
            ...$this->money('tds_withheld', $totals->tdsWithheld, $currency),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->rangeSchema($schema, 'Defaults to this_month.');
    }
}
