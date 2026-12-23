<?php

namespace App\Ai\Tools;

use App\Currency;
use App\Enums\ReportPeriod;
use App\Models\Payment;
use App\Services\TaxReport;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Lang;
use Laravel\Ai\Tools\Request;

/**
 * The payments themselves: who paid, when and how much. The reference and notes
 * of a payment are free text that can name a person, so neither is read.
 */
class PaymentsReceivedTool extends InkyTool
{
    use PicksPeriod;

    private const MAX_ROWS = 15;

    public function name(): string
    {
        return 'payments_received';
    }

    public function label(): string
    {
        return 'Looking through payments';
    }

    public function description(): string
    {
        return 'Payments received, newest first, up to '.self::MAX_ROWS.' of them, with how many there are in all and their '
            .'total per currency: the date, the invoice, the cash received, the TDS the customer withheld from it, and how it '
            .'was paid. Payments on voided or deleted invoices are left out. Use it for "what came in last week", "who paid '
            .'this month" or "when was INV-26001 paid".';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'period' => $schema->string()->enum(array_column(ReportPeriod::cases(), 'value'))->description('Dated in this period. Defaults to this_month, or to all_time with a number.'),
            'customer' => $schema->string()->description('Only this customer, by the name used in this conversation, such as "Customer 2".'),
            'number' => $schema->string()->description('Only payments on invoices whose number contains this, such as "26001".'),
            'limit' => $schema->integer()->min(1)->max(self::MAX_ROWS)->description('How many to list. Defaults to 10.'),
        ];
    }

    protected function lookup(Request $request): array
    {
        $customerId = $this->customerId($request);
        $number = trim((string) $request->string('number'));
        // What was paid on one invoice is asked whenever that was.
        ['label' => $period, 'start' => $start, 'end' => $end] = $this->period($request, $number === '' ? ReportPeriod::THIS_MONTH : ReportPeriod::ALL_TIME);

        $query = app(TaxReport::class)->payments($this->run->organization, $start, $end, $customerId)
            ->when($number !== '', fn (Builder $payments) => $payments->whereHas(
                'invoice',
                fn (Builder $invoice) => $invoice->where('invoice_number', 'like', '%'.addcslashes($number, '%_\\').'%'),
            ));

        // Over every matching payment, not only the rows listed.
        $totals = (clone $query)
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->toBase()
            ->selectRaw('invoices.currency as currency, count(*) as payments, coalesce(sum(payments.amount), 0) as received, coalesce(sum(payments.tds_amount), 0) as tds')
            ->groupBy('invoices.currency')
            ->orderBy('invoices.currency')
            ->get();

        $limit = min(self::MAX_ROWS, max(1, $request->integer('limit', 10)));
        $payments = $query->with('invoice.customer')->orderByDesc('payment_date')->orderByDesc('id')->limit($limit)->get();
        $matching = (int) $totals->sum('payments');

        $withheld = $payments->contains(fn (Payment $payment): bool => $payment->tds_amount > 0);

        if ($payments->isNotEmpty()) {
            $this->run->figures->add([
                'kind' => 'table',
                'title' => 'Payments, '.strtolower($period),
                'columns' => [
                    ['key' => 'invoice', 'label' => 'Invoice', 'align' => 'left', 'kind' => 'text'],
                    ['key' => 'customer', 'label' => 'Customer', 'align' => 'left', 'kind' => 'text'],
                    ['key' => 'date', 'label' => 'Paid on', 'align' => 'left', 'kind' => 'date'],
                    ['key' => 'method', 'label' => 'Method', 'align' => 'left', 'kind' => 'text'],
                    ['key' => 'amount', 'label' => 'Received', 'align' => 'right', 'kind' => 'money'],
                    ...($withheld ? [['key' => 'tds', 'label' => 'TDS', 'align' => 'right', 'kind' => 'money']] : []),
                ],
                'rows' => $payments->map(fn (Payment $payment): array => [
                    'href' => route('invoices.show', $payment->invoice_id, false),
                    'cells' => [
                        'invoice' => $payment->invoice->invoice_number,
                        'customer' => $payment->invoice->customer?->name,
                        'date' => $payment->payment_date->toDateString(),
                        'method' => $this->method($payment),
                        'amount' => $this->money((int) $payment->amount, $payment->invoice->currency),
                        ...($withheld ? ['tds' => $payment->tds_amount > 0 ? $this->money($payment->tds_amount, $payment->invoice->currency) : null] : []),
                    ],
                ])->all(),
                'note' => $matching > $payments->count() ? 'Showing '.$payments->count().' of '.$matching : null,
            ]);
        }

        return [
            'period' => $period,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'matching' => $matching,
            'showing' => $payments->count(),
            'total_by_currency' => $totals->map(function (object $row): array {
                $currency = Currency::from($row->currency);

                return [
                    'currency' => $currency->value,
                    'payments' => (int) $row->payments,
                    'received' => $this->amount((int) $row->received, $currency),
                    'tds_withheld' => $this->amount((int) $row->tds, $currency),
                ];
            })->all(),
            'payments' => $payments->map(fn (Payment $payment): array => [
                'invoice' => $payment->invoice->invoice_number,
                'customer' => $payment->invoice->customer ? $this->run->masker->aliasFor($payment->invoice->customer) : null,
                'date' => $payment->payment_date->toDateString(),
                'received' => $this->amount((int) $payment->amount, $payment->invoice->currency)['display'],
                'tds_withheld' => $this->amount((int) $payment->tds_amount, $payment->invoice->currency)['display'],
                'method' => $this->method($payment),
            ])->all(),
            'note' => '"received" is the cash, in the invoice\'s currency; TDS is on top of it and also settles the invoice.',
        ];
    }

    /**
     * One of the app's own method names. Anything else typed there reads as
     * "Other", so no free text leaves through it.
     */
    private function method(Payment $payment): ?string
    {
        if (blank($payment->payment_method)) {
            return null;
        }

        $key = 'documents.payment_methods.'.$payment->payment_method;

        return Lang::has($key) ? __($key) : __('documents.payment_methods.other');
    }
}
