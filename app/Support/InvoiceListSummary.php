<?php

namespace App\Support;

use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The strip above the invoice list: what is outstanding, what of it is
 * overdue, and what came in this month.
 *
 * Each figure is one grouped SQL aggregate, so the cost does not grow with
 * the number of invoices, and each is per currency: rupees and dirhams are
 * never added together. Amounts are in the currency's minor unit, as stored.
 *
 * The figures use the same scopes as the list filters their links set
 * (outstanding(), overdue(), paidBetween()), so a figure and the list it
 * opens always count the same invoices. Estimates are never in them: an
 * estimate is not owed and takes no payments.
 */
final class InvoiceListSummary
{
    /**
     * The three figures, or null when the organization has no invoices yet:
     * a strip of zeros says nothing to someone who has not started.
     *
     * @return array{outstanding: list<array{currency: string, amount: int, count: int}>, overdue: list<array{currency: string, amount: int, count: int}>, paid_this_month: list<array{currency: string, amount: int, count: int}>}|null
     */
    public static function for(Organization $organization): ?array
    {
        if (! self::invoices($organization)->exists()) {
            return null;
        }

        [$monthStart, $monthEnd] = self::thisMonth();

        return [
            'outstanding' => self::balances(self::invoices($organization)->outstanding(), $organization),
            'overdue' => self::balances(self::invoices($organization)->overdue(), $organization),
            'paid_this_month' => self::payments($organization, $monthStart, $monthEnd),
        ];
    }

    /**
     * The first and last day of the current month. Shared with the list
     * filter, so "paid this month" means the same days in both.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function thisMonth(): array
    {
        $today = CarbonImmutable::today();

        return [$today->startOfMonth(), $today->endOfMonth()->startOfDay()];
    }

    /**
     * Invoices of this organization, scoped explicitly as well as by the
     * global scope, which does nothing without a signed-in user.
     *
     * @return Builder<Invoice>
     */
    private static function invoices(Organization $organization): Builder
    {
        return Invoice::query()->forOrganization($organization->id)->invoices();
    }

    /**
     * What is still owed on these invoices, per currency.
     *
     * The balance is summed inside a CASE rather than filtered in WHERE so the
     * count stays the list's count even for an odd row paid in full but not
     * marked Paid. The CASE also keeps MySQL from ever subtracting a larger
     * unsigned amount_paid from total, which is an error there, not a
     * negative number.
     *
     * @param  Builder<Invoice>  $query
     * @return list<array{currency: string, amount: int, count: int}>
     */
    private static function balances(Builder $query, Organization $organization): array
    {
        $rows = $query
            ->toBase()
            ->selectRaw('currency, count(*) as documents, sum(case when amount_paid < total then total - amount_paid else 0 end) as balance')
            ->groupBy('currency')
            ->get()
            ->map(fn (object $row): array => [
                'currency' => (string) $row->currency,
                'amount' => (int) $row->balance,
                'count' => (int) $row->documents,
            ]);

        return self::ordered($rows, $organization);
    }

    /**
     * What this month's payments settled, per currency of the invoice paid:
     * the cash plus any TDS withheld, which is how amount_paid counts them.
     * Payment has no organization column, so it is reached through invoices
     * this organization owns; the subquery keeps the invoice scopes,
     * soft-deleted invoices included.
     *
     * @return list<array{currency: string, amount: int, count: int}>
     */
    private static function payments(Organization $organization, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $rows = Payment::query()
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->whereIn('payments.invoice_id', self::invoices($organization)->paidBetween($start, $end)->select('invoices.id'))
            ->datedBetween($start, $end)
            ->toBase()
            ->selectRaw('invoices.currency as currency, count(distinct payments.invoice_id) as documents, sum(payments.amount + payments.tds_amount) as settled')
            ->groupBy('invoices.currency')
            ->get()
            ->map(fn (object $row): array => [
                'currency' => (string) $row->currency,
                'amount' => (int) $row->settled,
                'count' => (int) $row->documents,
            ]);

        return self::ordered($rows, $organization);
    }

    /**
     * The organization's own currency first, then the rest alphabetically.
     *
     * @param  Collection<int, array{currency: string, amount: int, count: int}>  $rows
     * @return list<array{currency: string, amount: int, count: int}>
     */
    private static function ordered(Collection $rows, Organization $organization): array
    {
        $home = $organization->currency?->value;

        return $rows
            ->sortBy(fn (array $row): string => ($row['currency'] === $home ? '0' : '1').$row['currency'])
            ->values()
            ->all();
    }
}
