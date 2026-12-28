<?php

namespace App\Services;

use App\Currency;
use App\Enums\InvoiceStatus;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\ValueObjects\CustomerBalance;
use App\ValueObjects\CustomerOwed;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the customer page reports about the account: the balance in each
 * currency, the documents raised, and the payments received.
 *
 * Every query is held to the customer's organization explicitly. The global
 * scope does the same for a signed-in user, but only then (see
 * .ai/rules/app.md), and Payment has no organization of its own, so it is
 * reached through its invoice.
 */
class CustomerAccount
{
    /** Documents per page in the customer's document list. */
    public const DOCUMENTS_PER_PAGE = 10;

    /** How many of the latest payments the page lists. */
    public const RECENT_PAYMENTS = 10;

    /**
     * What is owed on one invoice, clamped at zero for an overpaid one, as
     * Invoice::getRemainingBalanceAttribute() does. CASE rather than GREATEST
     * because the tests run on SQLite.
     */
    private const OWED = 'case when total > amount_paid then total - amount_paid else 0 end';

    /**
     * The balance in each currency the customer has been invoiced in, the
     * customer's own currency first. Estimates and void invoices count towards
     * none of the figures; a currency with nothing else gets no entry.
     *
     * @return list<CustomerBalance>
     */
    public function balances(Customer $customer): array
    {
        // A draft has not gone to the customer yet, so it holds a currency's
        // place but is not the last invoice they received.
        $lastInvoiced = $this->invoicesOf($customer)
            ->where('status', '!=', InvoiceStatus::VOID)
            ->groupBy('currency')
            ->selectRaw('currency, max(case when status != ? then issued_at end) as last_invoice_at', [InvoiceStatus::DRAFT->value])
            ->toBase()
            ->pluck('last_invoice_at', 'currency');

        if ($lastInvoiced->isEmpty()) {
            return [];
        }

        // The same invoices the page lists under "Unpaid invoices", so the
        // total and the list beside it cannot disagree.
        $outstanding = $this->owedByCurrency($this->invoicesOf($customer)->remindable());

        // The scope the dashboard and the invoice list go by, unchanged. It
        // counts a draft past its due date, so this can exceed `outstanding`.
        $overdue = $this->owedByCurrency($this->invoicesOf($customer)->overdue());

        // What the payments settled, as amount_paid counts it: the cash plus
        // any TDS the customer withheld from it.
        $paid = Payment::query()
            ->whereHas('invoice', fn (Builder $invoice) => $this->scopeToCustomer($invoice, $customer)
                ->invoices()
                ->where('status', '!=', InvoiceStatus::VOID))
            ->where('payment_date', '>=', today()->subYear())
            ->groupBy('currency')
            ->selectRaw('currency, sum(amount + tds_amount) as settled')
            ->toBase()
            ->pluck('settled', 'currency');

        return $lastInvoiced
            ->map(fn (?string $lastInvoiceAt, string $currency): CustomerBalance => new CustomerBalance(
                currency: Currency::from($currency),
                outstanding: (int) ($outstanding[$currency] ?? 0),
                overdue: (int) ($overdue[$currency] ?? 0),
                paidLastTwelveMonths: (int) ($paid[$currency] ?? 0),
                lastInvoiceAt: $lastInvoiceAt === null ? null : Carbon::parse($lastInvoiceAt),
            ))
            ->sortBy(fn (CustomerBalance $balance): string => ($balance->currency === $customer->currency ? '0' : '1').$balance->currency->value)
            ->values()
            ->all();
    }

    /**
     * What each of these customers owes, for the customer list: the same
     * outstanding and overdue as balances(), in two queries however many
     * customers there are. A customer who owes nothing has no entry; one who
     * does has a row per currency, their own currency first.
     *
     * @param  Collection<int, Customer>  $customers
     * @return array<int, list<CustomerOwed>>
     */
    public function owedByCustomer(Collection $customers): array
    {
        // Each scope is applied to a query of its own, held to the
        // organizations these customers belong to.
        $invoices = fn (): Builder => Invoice::query()
            ->invoices()
            ->whereIn('organization_id', $customers->pluck('organization_id')->unique())
            ->whereIn('customer_id', $customers->pluck('id'));

        // Owed per currency, under each customer's id.
        $totals = fn (Builder $query): Collection => $query
            ->groupBy('customer_id', 'currency')
            ->selectRaw('customer_id, currency, sum('.self::OWED.') as owed')
            ->toBase()
            ->get()
            ->groupBy('customer_id')
            ->map(fn (Collection $rows): Collection => $rows->pluck('owed', 'currency'));

        $outstanding = $totals($invoices()->remindable());
        $overdue = $totals($invoices()->overdue());

        return $customers
            ->mapWithKeys(function (Customer $customer) use ($outstanding, $overdue): array {
                $due = $outstanding->get($customer->id, collect());
                $late = $overdue->get($customer->id, collect());

                $owed = $due->union($late)->keys()
                    ->map(fn (string $currency): CustomerOwed => new CustomerOwed(
                        currency: Currency::from($currency),
                        outstanding: (int) ($due[$currency] ?? 0),
                        overdue: (int) ($late[$currency] ?? 0),
                    ))
                    // A balance of nothing is not a debt: an overpaid invoice
                    // past its due date is still "overdue" by status.
                    ->filter(fn (CustomerOwed $owed): bool => $owed->outstanding > 0 || $owed->overdue > 0)
                    ->sortBy(fn (CustomerOwed $owed): string => ($owed->currency === $customer->currency ? '0' : '1').$owed->currency->value)
                    ->values()
                    ->all();

                return [$customer->id => $owed];
            })
            ->filter()
            ->all();
    }

    /**
     * The customer's invoices and estimates, newest first, a page at a time.
     * Its own page parameter, so paging through it leaves the URL readable
     * should the page ever list something else by page.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function documents(Customer $customer): LengthAwarePaginator
    {
        return $this->scopeToCustomer(Invoice::query(), $customer)
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate(self::DOCUMENTS_PER_PAGE, pageName: 'documents_page')
            ->withQueryString()
            ->through(fn (Invoice $invoice): array => [
                'id' => $invoice->id,
                'type' => $invoice->type,
                'invoice_number' => $invoice->invoice_number,
                'status' => $invoice->status->value,
                'issued_at' => $invoice->issued_at?->toDateString(),
                'due_at' => $invoice->due_at?->toDateString(),
                'currency' => $invoice->currency->value,
                'total' => $invoice->total,
                'balance_due' => $this->balanceDue($invoice),
                // As the invoice list reports them, so a row reads the same
                // on both pages.
                'days_overdue' => $invoice->daysOverdue(),
                'is_due_today' => $invoice->isDueToday(),
            ]);
    }

    /**
     * The latest payments against the customer's documents, newest first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function recentPayments(Customer $customer): Collection
    {
        return Payment::query()
            ->whereHas('invoice', fn (Builder $invoice) => $this->scopeToCustomer($invoice, $customer))
            ->with('invoice:id,type,invoice_number')
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->limit(self::RECENT_PAYMENTS)
            ->get()
            ->map(fn (Payment $payment): array => [
                'id' => $payment->id,
                'payment_date' => $payment->payment_date->toDateString(),
                'amount' => $payment->amount,
                'tds_amount' => $payment->tds_amount,
                'currency' => $payment->currency->value,
                'payment_method' => $payment->payment_method,
                'reference' => $payment->reference,
                'invoice' => [
                    'id' => $payment->invoice->id,
                    'invoice_number' => $payment->invoice->invoice_number,
                ],
            ]);
    }

    /**
     * What the customer owes on a document, or null where the question does
     * not arise: an estimate is never paid, a void invoice is not owed, and a
     * draft has not been sent yet.
     */
    private function balanceDue(Invoice $invoice): ?int
    {
        if (! $invoice->isInvoice() || in_array($invoice->status, [InvoiceStatus::DRAFT, InvoiceStatus::VOID], true)) {
            return null;
        }

        return $invoice->remaining_balance;
    }

    /**
     * @param  Builder<Invoice>  $invoices
     * @return Collection<string, int|string>
     */
    private function owedByCurrency(Builder $invoices): Collection
    {
        return $invoices
            ->groupBy('currency')
            ->selectRaw('currency, sum('.self::OWED.') as owed')
            ->toBase()
            ->pluck('owed', 'currency');
    }

    /**
     * @return Builder<Invoice>
     */
    private function invoicesOf(Customer $customer): Builder
    {
        return $this->scopeToCustomer(Invoice::query(), $customer)->invoices();
    }

    /**
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    private function scopeToCustomer(Builder $query, Customer $customer): Builder
    {
        return $query
            ->forOrganization($customer->organization_id)
            ->where('customer_id', $customer->id);
    }
}
