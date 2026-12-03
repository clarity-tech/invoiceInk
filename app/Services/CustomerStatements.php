<?php

namespace App\Services;

use App\Currency;
use App\Enums\InvoiceStatus;
use App\Enums\StatementEntryType;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use App\ValueObjects\CustomerStatement;
use App\ValueObjects\StatementLine;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * Statements of account for a customer.
 *
 * A statement counts the invoices the customer was actually billed: not
 * estimates, not drafts (never sent), not void ones, and not ones in the
 * trash. Each is a debit of its total, which is already net of any TDS the
 * invoice itself deducts. The credits are the payments against those same
 * invoices, each worth its cash plus any TDS the customer withheld, as
 * Invoice::settledByPayments() counts them for amount_paid. A payment on an
 * invoice since voided is left out with it, or the statement would show a
 * credit for a bill it no longer shows.
 *
 * Every query is held to the customer's organization explicitly, as the
 * global scope only applies to a signed-in user.
 */
class CustomerStatements
{
    public function build(Customer $customer, Currency $currency, CarbonInterface $from, CarbonInterface $to): CustomerStatement
    {
        $from = CarbonImmutable::instance($from)->startOfDay();
        $to = CarbonImmutable::instance($to)->endOfDay();

        $billed = (int) $this->invoices($customer, $currency)
            ->where('issued_at', '<', $from)
            ->sum('total');

        $settled = (int) $this->payments($customer, $currency)
            ->where('payment_date', '<', $from)
            ->sum(DB::raw('amount + tds_amount'));

        $openingBalance = $billed - $settled;

        return new CustomerStatement(
            organization: $customer->organization,
            customer: $customer,
            currency: $currency,
            from: $from,
            to: $to->startOfDay(),
            openingBalance: $openingBalance,
            lines: $this->lines($customer, $currency, $from, $to, $openingBalance),
        );
    }

    /**
     * The currencies a statement can be drawn up in: those the customer was
     * billed in, their own first. A customer not yet billed can still have one
     * in their own currency, saying nothing is owed.
     *
     * @return list<Currency>
     */
    public function currencies(Customer $customer): array
    {
        $own = $customer->currency ?? $customer->organization?->currency ?? Currency::default();

        return $this->billable($customer)
            ->distinct()
            ->toBase()
            ->pluck('currency')
            ->map(fn (string $currency): Currency => Currency::from($currency))
            ->push($own)
            ->unique(fn (Currency $currency): string => $currency->value)
            ->sortBy(fn (Currency $currency): string => ($currency === $own ? '0' : '1').$currency->value)
            ->values()
            ->all();
    }

    /**
     * The organization's current financial year to date, and the whole of the
     * one before. "Current" is the one today falls in, so this moves with the
     * clock; it is worked out here rather than in the browser so it follows
     * the organization's financial year setting.
     *
     * @return array{this_year: array{from: string, to: string}, last_year: array{from: string, to: string}}
     */
    public function periods(Organization $organization): array
    {
        $start = CarbonImmutable::instance($organization->getFinancialYearStartDate())->startOfDay();

        return [
            'this_year' => ['from' => $start->toDateString(), 'to' => today()->toDateString()],
            'last_year' => ['from' => $start->subYear()->toDateString(), 'to' => $start->subDay()->toDateString()],
        ];
    }

    /**
     * The invoices and payments dated within the period, oldest first, with
     * the running balance after each.
     *
     * @return list<StatementLine>
     */
    private function lines(Customer $customer, Currency $currency, CarbonImmutable $from, CarbonImmutable $to, int $openingBalance): array
    {
        $entries = [];

        $invoices = $this->invoices($customer, $currency)
            ->whereBetween('issued_at', [$from, $to])
            ->get();

        foreach ($invoices as $invoice) {
            $entries[] = [
                'date' => CarbonImmutable::instance($invoice->issued_at)->startOfDay(),
                'type' => StatementEntryType::INVOICE,
                'id' => $invoice->id,
                'invoice' => $invoice->invoice_number,
                'details' => $this->invoiceDetails($invoice),
                'debit' => $invoice->total,
                'credit' => 0,
            ];
        }

        $payments = $this->payments($customer, $currency)
            ->whereBetween('payment_date', [$from, $to])
            ->with('invoice:id,invoice_number')
            ->get();

        foreach ($payments as $payment) {
            $date = CarbonImmutable::instance($payment->payment_date)->startOfDay();

            if ($payment->amount > 0) {
                $entries[] = [
                    'date' => $date,
                    'type' => StatementEntryType::PAYMENT,
                    'id' => $payment->id,
                    'invoice' => $payment->invoice->invoice_number,
                    'details' => $this->paymentDetails($payment),
                    'debit' => 0,
                    'credit' => $payment->amount,
                ];
            }

            // A line of its own rather than folded into the payment, so the
            // payment matches the amount on the customer's bank statement.
            if ($payment->tds_amount > 0) {
                $entries[] = [
                    'date' => $date,
                    'type' => StatementEntryType::TDS,
                    'id' => $payment->id,
                    'invoice' => $payment->invoice->invoice_number,
                    'details' => $payment->tds_section
                        ? __('documents.statement.details.tds_section', ['section' => $payment->tds_section])
                        : '',
                    'debit' => 0,
                    'credit' => $payment->tds_amount,
                ];
            }
        }

        usort($entries, fn (array $a, array $b): int => [$a['date'], $a['type']->sameDayOrder(), $a['id']]
            <=> [$b['date'], $b['type']->sameDayOrder(), $b['id']]);

        $balance = $openingBalance;

        return array_map(function (array $entry) use (&$balance): StatementLine {
            $balance += $entry['debit'] - $entry['credit'];

            return new StatementLine(
                date: $entry['date'],
                type: $entry['type'],
                invoiceNumber: $entry['invoice'],
                details: $entry['details'],
                debit: $entry['debit'],
                credit: $entry['credit'],
                balance: $balance,
            );
        }, $entries);
    }

    private function invoiceDetails(Invoice $invoice): string
    {
        $parts = array_filter([
            $invoice->subject,
            $invoice->due_at ? __('documents.statement.details.due', ['date' => $invoice->due_at->format('d/m/Y')]) : null,
            // The debit is the total, which this TDS has already come off.
            $invoice->hasTds() ? __('documents.statement.details.net_of_tds', ['amount' => $invoice->formatted_tds_amount]) : null,
        ]);

        return implode(' · ', $parts);
    }

    private function paymentDetails(Payment $payment): string
    {
        $method = $payment->payment_method;

        $parts = array_filter([
            $method === null ? null : (Lang::has("documents.payment_methods.{$method}")
                ? __("documents.payment_methods.{$method}")
                : Str::headline($method)),
            $payment->reference,
        ]);

        return implode(' · ', $parts);
    }

    /**
     * The customer's invoices a statement counts, in one currency. Applied to
     * the query given, so the payments can be held to the same invoices.
     *
     * @param  Builder<Invoice>|null  $query
     * @return Builder<Invoice>
     */
    private function invoices(Customer $customer, Currency $currency, ?Builder $query = null): Builder
    {
        $query = $this->billable($customer, $query);

        // Qualified: inside the payments' whereHas, payments has a currency too.
        return $query->where($query->qualifyColumn('currency'), $currency);
    }

    /**
     * Payments against the invoices a statement counts, in one currency.
     *
     * @return Builder<Payment>
     */
    private function payments(Customer $customer, Currency $currency): Builder
    {
        return Payment::query()->whereHas(
            'invoice',
            fn (Builder $invoice) => $this->invoices($customer, $currency, $invoice),
        );
    }

    /**
     * Invoices the customer was billed: sent, partly paid or paid, in any
     * currency. Soft-deleted ones are left out by the model's own scope.
     *
     * @param  Builder<Invoice>|null  $query
     * @return Builder<Invoice>
     */
    private function billable(Customer $customer, ?Builder $query = null): Builder
    {
        return ($query ?? Invoice::query())
            ->forOrganization($customer->organization_id)
            ->where('customer_id', $customer->id)
            ->invoices()
            ->whereNotIn('status', [InvoiceStatus::DRAFT, InvoiceStatus::VOID]);
    }
}
