<?php

namespace App\Services;

use App\Currency;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use App\ValueObjects\TaxTotals;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * What was billed and collected between two days, for tax. The Reports page,
 * its CSV downloads and Inky all read it from here, so they agree.
 */
class TaxReport
{
    public function __construct(private readonly DashboardFigures $figures) {}

    /**
     * Invoices billed in the period: issued in it, and neither a draft nor
     * void.
     *
     * @return Builder<Invoice>
     */
    public function invoices(Organization $organization, CarbonInterface $start, CarbonInterface $end, ?int $customerId = null): Builder
    {
        return $this->figures->invoices($organization)
            ->billed()
            ->whereBetween('issued_at', [$start, $end])
            ->when($customerId, fn (Builder $query) => $query->where('customer_id', $customerId));
    }

    /**
     * Payments dated in the period on the organization's invoices, void ones
     * left out, whenever the invoice was issued.
     *
     * @return Builder<Payment>
     */
    public function payments(Organization $organization, CarbonInterface $start, CarbonInterface $end, ?int $customerId = null): Builder
    {
        $invoices = $this->figures->invoices($organization)
            ->paidBetween($start, $end)
            ->when($customerId, fn (Builder $query) => $query->where('customer_id', $customerId));

        return Payment::query()
            ->datedBetween($start, $end)
            ->whereIn('payments.invoice_id', $invoices->select('invoices.id'));
    }

    /**
     * Tax billed on the period's invoices and TDS withheld on its payments,
     * one set of totals per currency, in currency code order.
     *
     * @return array<string, TaxTotals>
     */
    public function totals(Organization $organization, CarbonInterface $start, CarbonInterface $end, ?int $customerId = null): array
    {
        $totals = [];

        foreach ($this->invoices($organization, $start, $end, $customerId)->lazyById(200) as $invoice) {
            $code = $invoice->currency->value;
            $totals[$code] ??= new TaxTotals($invoice->currency);
            $totals[$code]->add($invoice);
        }

        $withheld = $this->figures->payments($organization, $start, $end)
            ->when($customerId, fn ($query) => $query->where('invoices.customer_id', $customerId))
            ->selectRaw('invoices.currency as currency, coalesce(sum(payments.tds_amount), 0) as tds')
            ->groupBy('invoices.currency')
            ->get();

        foreach ($withheld as $row) {
            if ((int) $row->tds > 0) {
                $totals[$row->currency] ??= new TaxTotals(Currency::from($row->currency));
                $totals[$row->currency]->tdsWithheld = (int) $row->tds;
            }
        }

        ksort($totals);

        foreach ($totals as $total) {
            ksort($total->components);
        }

        return $totals;
    }
}
