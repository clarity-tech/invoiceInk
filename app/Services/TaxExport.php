<?php

namespace App\Services;

use Akaunting\Money\Currency as MoneyCurrency;
use App\Currency;
use App\Enums\IndianState;
use App\Enums\TaxExportFile;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Organization;
use App\Models\Payment;
use Carbon\CarbonInterface;
use Generator;

/**
 * The rows of each file the Reports page downloads. Amounts are written as
 * plain numbers, without symbols or grouping, so a spreadsheet can add them up.
 */
class TaxExport
{
    /** The GST components, as the saved split labels them ("CGST @ (9%)"). */
    private const GST_COMPONENTS = ['CGST', 'SGST', 'UTGST', 'IGST'];

    public function __construct(private readonly TaxReport $report) {}

    /**
     * @return list<string>
     */
    public function headings(TaxExportFile $file, Organization $organization): array
    {
        $home = $this->homeCurrency($organization)->value;

        return match ($file) {
            TaxExportFile::SALES => [
                'Invoice number', 'Invoice date', 'Due date', 'Status', 'Customer', 'Customer tax ID',
                'Place of supply', 'Currency', 'Taxable value',
                ...$this->gstColumns($organization),
                'Total tax', 'TCS', 'Gross total', 'TDS', 'Net receivable', 'Paid (incl. TDS)', 'Balance',
                'Exchange rate', "Net receivable ({$home})",
            ],
            TaxExportFile::ITEMS => [
                'Invoice number', 'Invoice date', 'Customer', 'HSN/SAC', 'Description', 'Quantity',
                'Currency', 'Unit price', 'Taxable value', 'Tax rate %', 'Tax amount',
            ],
            TaxExportFile::PAYMENTS => [
                'Payment date', 'Invoice number', 'Invoice date', 'Customer', 'Customer tax ID', 'Currency',
                'Amount received', 'TDS withheld', 'TDS section', 'Method', 'Reference', "Credited ({$home})",
            ],
        };
    }

    /**
     * How many rows a file would hold, for the page to say before a download.
     */
    public function count(TaxExportFile $file, Organization $organization, CarbonInterface $start, CarbonInterface $end): int
    {
        return match ($file) {
            TaxExportFile::SALES => $this->report->invoices($organization, $start, $end)->count(),
            TaxExportFile::ITEMS => InvoiceItem::query()
                ->whereIn('invoice_id', $this->report->invoices($organization, $start, $end)->select('invoices.id'))
                ->count(),
            TaxExportFile::PAYMENTS => $this->report->payments($organization, $start, $end)->count(),
        };
    }

    /**
     * @return Generator<int, list<string|int|null>>
     */
    public function rows(TaxExportFile $file, Organization $organization, CarbonInterface $start, CarbonInterface $end): Generator
    {
        yield from match ($file) {
            TaxExportFile::SALES => $this->sales($organization, $start, $end),
            TaxExportFile::ITEMS => $this->items($organization, $start, $end),
            TaxExportFile::PAYMENTS => $this->payments($organization, $start, $end),
        };
    }

    private function sales(Organization $organization, CarbonInterface $start, CarbonInterface $end): Generator
    {
        $invoices = $this->report->invoices($organization, $start, $end)
            ->with(['customer', 'customerLocation'])
            ->orderBy('issued_at')
            ->orderBy('id');

        /** @var Invoice $invoice */
        foreach ($invoices->lazy(200) as $invoice) {
            $currency = $invoice->currency;
            $money = fn (int $amount): string => $this->amount($amount, $currency);
            $convertible = ! $invoice->isForeignCurrency() || $invoice->hasComparableExchangeRate();

            yield [
                $invoice->invoice_number,
                $invoice->issued_at?->toDateString(),
                $invoice->due_at?->toDateString(),
                $invoice->status->label(),
                $invoice->customer?->name,
                $invoice->customerLocation?->tax_id,
                IndianState::tryFrom((string) $invoice->place_of_supply)?->label(),
                $currency->value,
                $money((int) $invoice->subtotal),
                ...$this->gstAmounts($organization, $invoice),
                $money((int) $invoice->tax),
                $money((int) $invoice->tcs_amount),
                $money((int) $invoice->subtotal + (int) $invoice->tax + (int) $invoice->tcs_amount),
                $money((int) $invoice->tds_amount),
                $money((int) $invoice->total),
                $money((int) $invoice->amount_paid),
                $money(max(0, (int) $invoice->total - (int) $invoice->amount_paid)),
                // A foreign invoice still on the 1.0 placeholder has no rate to state.
                $convertible ? (string) $invoice->exchange_rate : null,
                $convertible
                    ? $this->amount($invoice->toOrganizationCurrency((int) $invoice->total), $this->homeCurrency($organization))
                    : null,
            ];
        }
    }

    private function items(Organization $organization, CarbonInterface $start, CarbonInterface $end): Generator
    {
        $invoices = $this->report->invoices($organization, $start, $end)
            ->with(['customer', 'items' => fn ($items) => $items->orderBy('id')])
            ->orderBy('issued_at')
            ->orderBy('id');

        /** @var Invoice $invoice */
        foreach ($invoices->lazy(200) as $invoice) {
            foreach ($invoice->items as $item) {
                yield [
                    $invoice->invoice_number,
                    $invoice->issued_at?->toDateString(),
                    $invoice->customer?->name,
                    $item->sac_code,
                    $item->description,
                    $item->quantity,
                    $invoice->currency->value,
                    $this->amount((int) $item->unit_price, $invoice->currency),
                    $this->amount($item->getLineTotal(), $invoice->currency),
                    (string) (($item->tax_rate ?? 0) / 100),
                    $this->amount($item->getTaxAmount(), $invoice->currency),
                ];
            }
        }
    }

    private function payments(Organization $organization, CarbonInterface $start, CarbonInterface $end): Generator
    {
        $payments = $this->report->payments($organization, $start, $end)
            ->with(['invoice.customer', 'invoice.customerLocation'])
            ->orderBy('payment_date')
            ->orderBy('id');

        /** @var Payment $payment */
        foreach ($payments->lazy(200) as $payment) {
            $invoice = $payment->invoice;

            yield [
                $payment->payment_date->toDateString(),
                $invoice->invoice_number,
                $invoice->issued_at?->toDateString(),
                $invoice->customer?->name,
                $invoice->customerLocation?->tax_id,
                $invoice->currency->value,
                $this->amount((int) $payment->amount, $invoice->currency),
                $this->amount((int) $payment->tds_amount, $invoice->currency),
                $payment->tds_section,
                $payment->payment_method,
                $payment->reference,
                $payment->received_amount === null
                    ? null
                    : $this->amount($payment->received_amount, $this->homeCurrency($organization)),
            ];
        }
    }

    /**
     * Only an Indian organization has a CGST/SGST/IGST split to report.
     *
     * @return list<string>
     */
    private function gstColumns(Organization $organization): array
    {
        return $organization->country_code?->value === 'IN' ? self::GST_COMPONENTS : [];
    }

    /**
     * @return list<string>
     */
    private function gstAmounts(Organization $organization, Invoice $invoice): array
    {
        return array_map(function (string $component) use ($invoice): string {
            $amount = 0;

            foreach ($invoice->tax_breakdown ?? [] as $label => $value) {
                if (str_starts_with($label, $component.' ')) {
                    $amount += $value;
                }
            }

            return $this->amount($amount, $invoice->currency);
        }, $this->gstColumns($organization));
    }

    private function homeCurrency(Organization $organization): Currency
    {
        return $organization->currency ?? Currency::default();
    }

    /** Minor units as a plain decimal, to as many places as the currency has. */
    private function amount(int $minorUnits, Currency $currency): string
    {
        $places = (new MoneyCurrency($currency->value))->getPrecision();

        if ($places === 0) {
            return (string) $minorUnits;
        }

        $scale = 10 ** $places;
        $absolute = abs($minorUnits);

        return sprintf('%s%d.%0'.$places.'d', $minorUnits < 0 ? '-' : '', intdiv($absolute, $scale), $absolute % $scale);
    }
}
