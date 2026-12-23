<?php

namespace App\Mcp\Tools;

use App\Currency;
use App\Enums\ReportPeriod;
use App\Mcp\Concerns\FormatsMoney;
use App\Mcp\Concerns\ResolvesActingOrganization;
use App\Mcp\Concerns\ResolvesReportRange;
use App\Models\Organization;
use App\Models\Payment;
use App\Services\TaxReport;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use stdClass;

#[Description(
    'Payments received by the current organization, newest first, dated in a period and optionally for '
    .'one customer or invoice number: the cash, the TDS the customer withheld, and what was credited in '
    .'the organization\'s own currency. Totals cover every matching payment, not only the rows returned. '
    .'Payments on voided or deleted invoices are left out.'
)]
#[Name('list-payments')]
class ListPaymentsTool extends Tool
{
    use FormatsMoney, ResolvesActingOrganization, ResolvesReportRange;

    public function handle(Request $request, TaxReport $report): Response|ResponseFactory
    {
        $organization = $this->actingOrganization($request);

        if ($organization instanceof Response) {
            return $organization;
        }

        $validated = $request->validate([
            ...$this->rangeRules(),
            'customer' => 'string|max:255',
            'invoice_number' => 'string|max:64',
            'limit' => 'integer|min:1|max:100',
        ], [
            ...$this->rangeMessages(),
            'limit.max' => 'limit cannot exceed 100. Narrow the filters instead of asking for more rows.',
        ]);

        $number = trim((string) ($validated['invoice_number'] ?? ''));
        $customer = $validated['customer'] ?? null;

        // Someone asking what was paid on one invoice means whenever that was.
        ['start' => $start, 'end' => $end] = $this->reportRange(
            $validated,
            $organization,
            $number === '' ? ReportPeriod::THIS_MONTH : ReportPeriod::ALL_TIME,
        );

        $query = $report->payments($organization, $start, $end)
            ->when($number !== '', fn (Builder $payments) => $payments->whereRelation('invoice', 'invoice_number', $number))
            ->when(filled($customer), fn (Builder $payments) => $payments->whereHas(
                'invoice.customer',
                fn (Builder $query) => $query->withoutGlobalScopes()
                    ->where('organization_id', $organization->id)
                    ->whereLike('name', '%'.$customer.'%')
            ));

        $home = $organization->currency ?? Currency::default();
        $totals = $this->totals($query, $home);
        $matching = (int) $totals->sum('payment_count');

        $payments = $query
            ->with('invoice.customer')
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->limit((int) ($validated['limit'] ?? 25))
            ->get();

        return Response::structured([
            'organization' => $organization->name,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'home_currency' => $home->value,
            'matching_count' => $matching,
            'returned_count' => $payments->count(),
            'truncated' => $matching > $payments->count(),
            'note' => '"amount" is cash in the invoice\'s currency and "tds_amount" what the customer withheld '
                .'on top of it. "credited" is what reached the bank in '.$home->value.'; it is null where that '
                .'was not recorded for a foreign-currency payment, and "credited_total" leaves those out. '
                .'"by_currency" totals must not be added across currencies.',
            'by_currency' => $totals->map(function (object $row): array {
                $currency = Currency::from($row->currency);

                return [
                    'currency' => $currency->value,
                    'payment_count' => (int) $row->payment_count,
                    ...$this->money('amount', (int) $row->amount, $currency),
                    ...$this->money('tds_amount', (int) $row->tds_amount, $currency),
                ];
            })->all(),
            'credited_total' => [
                'currency' => $home->value,
                ...$this->money('amount', (int) $totals->sum('credited'), $home),
                'unrecorded_payment_count' => (int) $totals->sum('unrecorded_count'),
            ],
            'payments' => $payments->map(fn (Payment $payment): array => $this->row($payment, $home))->all(),
        ]);
    }

    /**
     * Totals over every matching payment, one row per invoice currency.
     * "credited" is already in the organization's currency in each of them.
     *
     * @param  Builder<Payment>  $query
     * @return Collection<int, stdClass>
     */
    private function totals(Builder $query, Currency $home): Collection
    {
        return (clone $query)
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->toBase()
            ->selectRaw(
                'invoices.currency as currency,
                count(*) as payment_count,
                coalesce(sum(payments.amount), 0) as amount,
                coalesce(sum(payments.tds_amount), 0) as tds_amount,
                coalesce(sum(coalesce(payments.received_amount, case when invoices.currency = ? then payments.amount else 0 end)), 0) as credited,
                count(case when invoices.currency <> ? and payments.amount > 0 and payments.received_amount is null then 1 end) as unrecorded_count',
                [$home->value, $home->value],
            )
            ->groupBy('invoices.currency')
            ->orderBy('invoices.currency')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Payment $payment, Currency $home): array
    {
        $invoice = $payment->invoice;

        // Without a recorded figure the bank's conversion is unknown, so none
        // is made up from the invoice's rate. A payment of TDS alone credits
        // nothing in any currency.
        $credited = $payment->received_amount
            ?? ($invoice->currency === $home || (int) $payment->amount === 0 ? (int) $payment->amount : null);

        return [
            'payment_date' => $payment->payment_date->toDateString(),
            'invoice_number' => $invoice->invoice_number,
            'customer' => $invoice->customer?->name,
            'currency' => $invoice->currency->value,
            ...$this->money('amount', (int) $payment->amount, $invoice->currency),
            ...$this->money('tds_amount', (int) $payment->tds_amount, $invoice->currency),
            'tds_section' => $payment->tds_section,
            ...$this->money('credited', $credited, $home),
            'payment_method' => $payment->payment_method,
            'reference' => $payment->reference,
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->rangeSchema($schema, 'Defaults to this_month, or to all_time when "invoice_number" is given.'),

            'customer' => $schema->string()
                ->description('Partial customer name to match, case-insensitive.'),

            'invoice_number' => $schema->string()
                ->description('Only payments on this invoice, by its exact number (e.g. "INV-26001").'),

            'limit' => $schema->integer()
                ->min(1)
                ->max(100)
                ->description('Maximum rows to return, 1-100. Defaults to 25.')
                ->default(25),
        ];
    }
}
