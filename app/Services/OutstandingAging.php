<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Accounts-receivable aging: what is owed, by how overdue it is, one total per
 * currency since an organization may invoice in several and those cannot be
 * added together. The MCP report and Inky both read it from here.
 */
class OutstandingAging
{
    /** @var list<array{key: string, label: string, from: int|null, to: int|null}> */
    public const BUCKETS = [
        ['key' => 'not_yet_due', 'label' => 'Not yet due', 'from' => null, 'to' => 0],
        ['key' => 'overdue_1_30', 'label' => '1-30 days overdue', 'from' => 1, 'to' => 30],
        ['key' => 'overdue_31_60', 'label' => '31-60 days overdue', 'from' => 31, 'to' => 60],
        ['key' => 'overdue_61_90', 'label' => '61-90 days overdue', 'from' => 61, 'to' => 90],
        ['key' => 'overdue_90_plus', 'label' => 'Over 90 days overdue', 'from' => 91, 'to' => null],
    ];

    /**
     * @param  string|null  $customerName  keep customers whose name contains this
     * @param  int|null  $customerId  keep one customer
     * @return array{organization: string, as_of: string, open_invoice_count: int, note: string, by_currency: list<array<string, mixed>>}
     */
    public function report(Organization $organization, ?string $customerName = null, ?int $customerId = null, ?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? Carbon::now())->copy()->startOfDay();

        // Everything with a balance, not just wholly unpaid documents: the
        // Invoice::unpaid() scope means "amount_paid = 0" and would silently
        // drop partially paid invoices, understating what is owed.
        $query = Invoice::query()
            ->forOrganization($organization->id)
            ->invoices()
            ->whereNotIn('status', [InvoiceStatus::PAID, InvoiceStatus::VOID])
            ->whereColumn('amount_paid', '<', 'total')
            ->with('customer');

        if ($customerId !== null) {
            $query->where('customer_id', $customerId);
        }

        if ($customerName !== null) {
            $query->whereHas(
                'customer',
                fn (Builder $customer) => $customer->withoutGlobalScopes()
                    ->where('organization_id', $organization->id)
                    ->where('name', 'like', '%'.$customerName.'%')
            );
        }

        $invoices = $query->get();

        $byCurrency = $invoices
            ->groupBy(fn (Invoice $invoice): string => $invoice->currency?->value ?? 'unknown')
            ->map(fn (Collection $group, string $currency): array => $this->summariseCurrency($group, $currency, $asOf))
            ->values()
            ->all();

        return [
            'organization' => $organization->name,
            'as_of' => $asOf->toDateString(),
            'open_invoice_count' => $invoices->count(),
            'note' => 'Totals are per currency and must not be added across currencies.',
            'by_currency' => $byCurrency,
        ];
    }

    /**
     * @param  Collection<int, Invoice>  $invoices
     * @return array<string, mixed>
     */
    private function summariseCurrency(Collection $invoices, string $currency, Carbon $asOf): array
    {
        $buckets = [];

        foreach (self::BUCKETS as $bucket) {
            $matching = $invoices->filter(
                fn (Invoice $invoice): bool => $this->bucketKeyFor($invoice, $asOf) === $bucket['key']
            );

            $buckets[] = [
                'key' => $bucket['key'],
                'label' => $bucket['label'],
                'invoice_count' => $matching->count(),
                'balance_cents' => $matching->sum(fn (Invoice $invoice): int => $invoice->remaining_balance),
            ];
        }

        $totalCents = $invoices->sum(fn (Invoice $invoice): int => $invoice->remaining_balance);

        return [
            'currency' => $currency,
            'invoice_count' => $invoices->count(),
            'total_outstanding_cents' => $totalCents,
            'total_outstanding' => $invoices->first()?->formatMoney($totalCents),
            'buckets' => $buckets,
            'oldest_due_date' => $invoices->min(fn (Invoice $invoice): ?string => $invoice->due_at?->toDateString()),
        ];
    }

    private function bucketKeyFor(Invoice $invoice, Carbon $asOf): string
    {
        if ($invoice->due_at === null || $invoice->due_at->startOfDay()->greaterThanOrEqualTo($asOf)) {
            return 'not_yet_due';
        }

        $daysOverdue = $invoice->due_at->startOfDay()->diffInDays($asOf);

        foreach (self::BUCKETS as $bucket) {
            if ($bucket['from'] === null) {
                continue;
            }

            $withinLowerBound = $daysOverdue >= $bucket['from'];
            $withinUpperBound = $bucket['to'] === null || $daysOverdue <= $bucket['to'];

            if ($withinLowerBound && $withinUpperBound) {
                return $bucket['key'];
            }
        }

        return 'overdue_90_plus';
    }
}
