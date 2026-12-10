<?php

namespace App\Http\Controllers;

use App\Casts\ExchangeRateCast;
use App\Enums\InvoiceStatus;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use App\Services\DashboardFigures;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    private const RATE_SCALE = ExchangeRateCast::SCALE;

    public function __construct(private readonly DashboardFigures $figures) {}

    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request): Response
    {
        $period = $request->query('period', 'this_month');
        $range = $this->figures->range($period);
        $organization = $request->user()->currentTeam;

        return Inertia::render('Dashboard', [
            'period' => $period,
            'organizationName' => $organization?->company_name ?? $organization?->name ?? 'Dashboard',
            'stats' => fn () => $this->figures->stats($range, $organization),
            'statusBreakdown' => fn () => $this->getStatusBreakdown($range),
            'recentInvoices' => fn () => $this->getRecentInvoices(),
            'overdueInvoices' => fn () => $this->getOverdueInvoices(),
            'recentPayments' => fn () => $this->getRecentPayments($organization),
            'topCustomers' => fn () => $this->getTopCustomers($range, $organization),
            'monthlyTrend' => fn () => $this->figures->monthlyTrend($organization),
            'customerCount' => fn () => Customer::count(),
            'estimateStats' => fn () => $this->getEstimateStats($range),
            'currencyBreakdown' => fn () => $this->getCurrencyBreakdown($range, $organization),
        ]);
    }

    /**
     * Kept here for the callers that already use it; the expression itself
     * lives with the figures it serves.
     */
    public static function monthKeyExpression(string $driver, string $column = 'issued_at'): string
    {
        return DashboardFigures::monthKeyExpression($driver, $column);
    }

    private function getStatusBreakdown(array $range): array
    {
        $scale = self::RATE_SCALE;
        $counts = Invoice::invoices()
            ->whereBetween('issued_at', [$range['start'], $range['end']])
            ->selectRaw("status, count(*) as count, coalesce(sum(total * exchange_rate / {$scale}), 0) as total_amount")
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        // An invoice's own statuses, then any other one invoices still carry:
        // some were saved as "Accepted" before statuses were per type, and
        // leaving them out would make the breakdown add up to less than the
        // invoices issued. The page hides rows with a count of zero.
        $statuses = collect(InvoiceStatus::forType('invoice'))
            ->concat(collect(InvoiceStatus::cases())
                ->reject(fn (InvoiceStatus $status) => $status->appliesTo('invoice'))
                ->filter(fn (InvoiceStatus $status) => $counts->has($status->value)));

        return $statuses->map(function (InvoiceStatus $status) use ($counts) {
            $data = $counts->get($status->value);

            return [
                'status' => $status->value,
                'label' => $status->label(),
                'count' => (int) ($data?->count ?? 0),
                'total' => (int) ($data?->total_amount ?? 0),
            ];
        })->toArray();
    }

    private function getRecentInvoices(): array
    {
        return Invoice::invoices()
            ->with(['customer'])
            ->latest('issued_at')
            ->limit(5)
            ->get()
            ->map(fn ($inv) => [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'status' => $inv->status->value,
                'customer_name' => $inv->customer?->name ?? 'N/A',
                'issued_at' => $inv->issued_at?->format('M j'),
                'total' => $inv->total,
                'currency' => $inv->currency?->value ?? $inv->currency,
            ])
            ->toArray();
    }

    private function getOverdueInvoices(): array
    {
        return Invoice::invoices()
            ->overdue()
            ->with(['customer'])
            ->orderBy('due_at')
            ->limit(5)
            ->get()
            ->map(fn ($inv) => [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'customer_name' => $inv->customer?->name ?? 'N/A',
                'remaining_balance' => $inv->remaining_balance,
                'currency' => $inv->currency?->value ?? $inv->currency,
                'due_at_human' => $inv->due_at->diffForHumans(),
            ])
            ->toArray();
    }

    private function getRecentPayments(mixed $organization): array
    {
        $orgId = $organization?->id;

        if (! $orgId) {
            return [];
        }

        return Payment::whereHas('invoice', fn ($q) => $q->withoutGlobalScopes()->where('organization_id', $orgId))
            ->with(['invoice.customer'])
            ->latest('payment_date')
            ->limit(5)
            ->get()
            ->map(fn ($payment) => [
                'id' => $payment->id,
                'invoice_number' => $payment->invoice?->invoice_number,
                'customer_name' => $payment->invoice?->customer?->name ?? 'N/A',
                'amount' => $payment->amount,
                'currency' => $payment->currency?->value ?? $payment->currency,
                'payment_method' => $payment->payment_method,
                'payment_date' => $payment->payment_date->format('M j, Y'),
            ])
            ->toArray();
    }

    private function getTopCustomers(array $range, ?Organization $organization): array
    {
        $scale = self::RATE_SCALE;

        return $this->figures->invoices($organization)
            ->billed()
            ->whereBetween('issued_at', [$range['start'], $range['end']])
            ->selectRaw("customer_id, count(*) as invoice_count, coalesce(sum(total * exchange_rate / {$scale}), 0) as total_amount, coalesce(sum(amount_paid * exchange_rate / {$scale}), 0) as total_paid")
            ->groupBy('customer_id')
            ->orderByDesc('total_amount')
            ->limit(5)
            ->with('customer')
            ->get()
            ->map(fn ($row) => [
                'name' => $row->customer?->name ?? 'Unknown',
                'invoice_count' => (int) $row->invoice_count,
                'total' => (int) $row->total_amount,
                'paid' => (int) $row->total_paid,
                'outstanding' => (int) $row->total_amount - (int) $row->total_paid,
            ])
            ->toArray();
    }

    /**
     * Each currency's share of the period, in that currency. Invoiced is what
     * was billed in the period; Collected is the payments dated in it, so a
     * currency with payments but nothing billed still appears.
     *
     * @param  array{start: Carbon, end: Carbon}  $range
     */
    private function getCurrencyBreakdown(array $range, ?Organization $organization): array
    {
        $invoiced = $this->figures->invoices($organization)
            ->billed()
            ->whereBetween('issued_at', [$range['start'], $range['end']])
            ->toBase()
            ->selectRaw('currency, count(*) as invoice_count, coalesce(sum(total), 0) as total')
            ->groupBy('currency')
            ->get()
            ->keyBy('currency');

        $collected = $this->figures->payments($organization, $range['start'], $range['end'])
            ->selectRaw('invoices.currency as currency, coalesce(sum(payments.amount + payments.tds_amount), 0) as collected')
            ->groupBy('invoices.currency')
            ->get()
            ->keyBy('currency');

        return $invoiced->keys()
            ->merge($collected->keys())
            ->unique()
            ->map(fn (string $currency): array => [
                'currency' => $currency,
                'invoice_count' => (int) ($invoiced->get($currency)?->invoice_count ?? 0),
                'total' => (int) ($invoiced->get($currency)?->total ?? 0),
                'collected' => (int) ($collected->get($currency)?->collected ?? 0),
            ])
            ->sortByDesc('total')
            ->values()
            ->all();
    }

    private function getEstimateStats(array $range): array
    {
        $scale = self::RATE_SCALE;
        $result = Invoice::estimates()
            ->whereBetween('issued_at', [$range['start'], $range['end']])
            ->selectRaw("
                count(*) as count,
                coalesce(sum(total * exchange_rate / {$scale}), 0) as total,
                count(case when status = ? then 1 end) as accepted
            ", [InvoiceStatus::ACCEPTED->value])
            ->first();

        return [
            'count' => (int) $result->count,
            'total' => (int) $result->total,
            'accepted' => (int) $result->accepted,
        ];
    }
}
