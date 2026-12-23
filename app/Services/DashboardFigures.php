<?php

namespace App\Services;

use App\Casts\ExchangeRateCast;
use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The headline figures of the dashboard: what was invoiced, collected, owed
 * and overdue, and the monthly trend. Inky answers from the same methods, so
 * what it says and what the dashboard shows cannot drift apart.
 */
class DashboardFigures
{
    private const RATE_SCALE = ExchangeRateCast::SCALE;

    /**
     * @return array{start: Carbon, end: Carbon}
     */
    public function range(string $period): array
    {
        return match ($period) {
            'this_week' => ['start' => now()->startOfWeek(), 'end' => now()->endOfWeek()],
            'this_month' => ['start' => now()->startOfMonth(), 'end' => now()->endOfMonth()],
            // Without "no overflow", 31 December less a month is 1 December.
            'last_month' => ['start' => now()->subMonthNoOverflow()->startOfMonth(), 'end' => now()->subMonthNoOverflow()->endOfMonth()],
            'this_quarter' => ['start' => now()->firstOfQuarter(), 'end' => now()->lastOfQuarter()->endOfDay()],
            'this_year' => ['start' => now()->startOfYear(), 'end' => now()->endOfYear()],
            'all_time' => ['start' => Carbon::createFromDate(2000, 1, 1), 'end' => now()->endOfDay()],
            default => ['start' => now()->startOfMonth(), 'end' => now()->endOfMonth()],
        };
    }

    /**
     * The four figures at the top, each converted to the organization's
     * currency at the rate its invoice was made at.
     *
     * Two follow the selected period and two do not:
     * - Total Invoiced is what was billed in the period: issued in it, and
     *   neither a draft nor void.
     * - Collected is the payments dated in the period, whenever their invoice
     *   was issued, TDS withheld included as amount_paid counts it.
     * - Outstanding and Overdue are what is owed now. They use the scopes the
     *   invoice list's strip uses, so a figure and the list it opens count the
     *   same invoices.
     *
     * @param  array{start: Carbon, end: Carbon}  $range
     */
    public function stats(array $range, ?Organization $organization): array
    {
        if (! $organization) {
            return [
                'total_revenue' => 0,
                'total_collected' => 0,
                'payment_count' => 0,
                'total_outstanding' => 0,
                'overdue_amount' => 0,
                'owed_in_other_currency' => false,
                'invoice_count' => 0,
                'paid_count' => 0,
                'overdue_count' => 0,
                'currency' => null,
            ];
        }

        $scale = self::RATE_SCALE;
        $home = $organization->currency?->value ?? $organization->currency;

        $billed = $this->invoices($organization)
            ->billed()
            ->whereBetween('issued_at', [$range['start'], $range['end']])
            ->toBase()
            ->selectRaw("
                count(*) as invoice_count,
                coalesce(sum(total * exchange_rate / {$scale}), 0) as total_revenue,
                count(case when status = ? then 1 end) as paid_count
            ", [InvoiceStatus::PAID->value])
            ->first();

        $collected = $this->payments($organization, $range['start'], $range['end'])
            ->selectRaw("
                count(*) as payment_count,
                coalesce(sum((payments.amount + payments.tds_amount) * invoices.exchange_rate / {$scale}), 0) as total_collected
            ")
            ->first();

        // The balance sits inside a CASE, as in InvoiceListSummary: an invoice
        // paid in full but not marked Paid is still overdue and counts as a
        // document, but owes nothing. It also keeps MySQL from subtracting a
        // larger unsigned amount_paid from total, which is an error there.
        $balance = "coalesce(sum(case when amount_paid < total then (total - amount_paid) * exchange_rate / {$scale} else 0 end), 0)";

        // Outstanding spans every period, so the page cannot tell from the
        // period's own currencies whether it was converted: this says so.
        $outstanding = $this->invoices($organization)
            ->outstanding()
            ->toBase()
            ->selectRaw("{$balance} as amount, count(case when currency <> ? then 1 end) as other_currency_documents", [$home])
            ->first();

        // The count and the amount come from one query, so they cannot
        // describe different invoices.
        $overdue = $this->invoices($organization)
            ->overdue()
            ->toBase()
            ->selectRaw("count(*) as documents, {$balance} as amount")
            ->first();

        return [
            'total_revenue' => (int) $billed->total_revenue,
            'total_collected' => (int) $collected->total_collected,
            'payment_count' => (int) $collected->payment_count,
            'total_outstanding' => (int) $outstanding->amount,
            'overdue_amount' => (int) $overdue->amount,
            'owed_in_other_currency' => (int) $outstanding->other_currency_documents > 0,
            'invoice_count' => (int) $billed->invoice_count,
            'paid_count' => (int) $billed->paid_count,
            'overdue_count' => (int) $overdue->documents,
            'currency' => $home,
        ];
    }

    /**
     * The organization's invoices, scoped explicitly as well as by the global
     * scope, which applies no filter when nobody is signed in.
     *
     * @return Builder<Invoice>
     */
    public function invoices(?Organization $organization): Builder
    {
        return Invoice::query()
            ->invoices()
            ->when($organization, fn (Builder $query, Organization $organization) => $query->forOrganization($organization->id));
    }

    /**
     * Payments dated between these two days, each joined to its invoice for
     * the currency and exchange rate to read.
     *
     * Payment has no organization column, so it is reached through the
     * organization's invoices: a subquery that keeps the invoice scopes, so a
     * payment on a deleted invoice stays out, as does one on a void invoice
     * (paidBetween()). This is the same selection the invoice list's "Paid
     * this month" uses. Callers add their own select and grouping.
     */
    public function payments(?Organization $organization, CarbonInterface $start, CarbonInterface $end): QueryBuilder
    {
        $payments = Payment::query()
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->datedBetween($start, $end);

        if ($organization === null) {
            return $payments->toBase()->whereRaw('1 = 0');
        }

        return $payments
            ->whereIn('payments.invoice_id', $this->invoices($organization)->paidBetween($start, $end)->select('invoices.id'))
            ->toBase();
    }

    /**
     * Build the database-specific SQL expression that formats a date column
     * (`issued_at` unless told otherwise) into a `YYYY-MM` month key. Each
     * engine exposes a different function (PostgreSQL: to_char,
     * MySQL/MariaDB: DATE_FORMAT, SQLite: strftime).
     */
    public static function monthKeyExpression(string $driver, string $column = 'issued_at'): string
    {
        return match ($driver) {
            'sqlite' => "strftime('%Y-%m', {$column})",
            'mysql', 'mariadb' => "DATE_FORMAT({$column}, '%Y-%m')",
            default => "to_char({$column}, 'YYYY-MM')", // pgsql
        };
    }

    /**
     * The last $count months (six by default), oldest first. Invoiced goes by the month an
     * invoice was issued; Collected by the month the payment was dated, so a payment
     * made in November on an October invoice is November's.
     */
    public function monthlyTrend(?Organization $organization, int $count = 6): array
    {
        // Counted back from the first of this month: from the 29th to the
        // 31st, subtracting months from today overflows into the next one.
        $thisMonth = now()->startOfMonth();
        $start = $thisMonth->copy()->subMonths($count - 1);
        $end = now()->endOfMonth();

        $driver = DB::getDriverName();
        $issuedMonth = self::monthKeyExpression($driver);
        $paidMonth = self::monthKeyExpression($driver, 'payments.payment_date');

        $scale = self::RATE_SCALE;
        $invoiced = $this->invoices($organization)
            ->billed()
            ->whereBetween('issued_at', [$start, $end])
            ->toBase()
            ->selectRaw("{$issuedMonth} as month_key, coalesce(sum(total * exchange_rate / {$scale}), 0) as invoiced")
            ->groupByRaw($issuedMonth)
            ->get()
            ->keyBy('month_key');

        $collected = $this->payments($organization, $start, $end)
            ->selectRaw("{$paidMonth} as month_key, coalesce(sum((payments.amount + payments.tds_amount) * invoices.exchange_rate / {$scale}), 0) as collected")
            ->groupByRaw($paidMonth)
            ->get()
            ->keyBy('month_key');

        $months = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $date = $thisMonth->copy()->subMonths($i);
            $key = $date->format('Y-m');

            $months[] = [
                'label' => $date->format('M Y'),
                'short' => $date->format('M'),
                'invoiced' => (int) ($invoiced->get($key)?->invoiced ?? 0),
                'collected' => (int) ($collected->get($key)?->collected ?? 0),
            ];
        }

        return $months;
    }
}
