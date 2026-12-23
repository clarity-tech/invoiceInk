<?php

namespace App\Http\Controllers;

use App\Enums\ReportPeriod;
use App\Enums\TaxExportFile;
use App\Http\Requests\TaxReportRequest;
use App\Services\TaxExport;
use App\Services\TaxReport;
use App\Support\Csv;
use App\ValueObjects\TaxTotals;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The tax figures of a period, and the CSV files an accountant works from. */
class TaxReportController extends Controller
{
    public function index(TaxReportRequest $request, TaxReport $report, TaxExport $export): Response
    {
        $organization = $request->user()->currentTeam;
        ['start' => $start, 'end' => $end] = $request->range($organization);

        return Inertia::render('Reports/Tax', [
            'period' => $request->periodKey(),
            'periods' => [
                ...array_map(
                    fn (ReportPeriod $period): array => ['value' => $period->value, 'label' => $period->label()],
                    ReportPeriod::cases(),
                ),
                ['value' => TaxReportRequest::CUSTOM, 'label' => 'Custom range'],
            ],
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'totals' => array_map(
                fn (TaxTotals $total): array => [
                    'currency' => $total->currency->value,
                    'invoiceCount' => $total->invoiceCount,
                    'taxable' => $total->taxable,
                    'tax' => $total->tax,
                    'components' => array_map(
                        fn (string $label, int $amount): array => ['label' => $label, 'amount' => $amount],
                        array_keys($total->components),
                        array_values($total->components),
                    ),
                    'tcs' => $total->tcs,
                    'tdsOnInvoices' => $total->tdsOnInvoices,
                    'tdsWithheld' => $total->tdsWithheld,
                ],
                array_values($report->totals($organization, $start, $end)),
            ),
            'counts' => [
                'sales' => $export->count(TaxExportFile::SALES, $organization, $start, $end),
                'items' => $export->count(TaxExportFile::ITEMS, $organization, $start, $end),
                'payments' => $export->count(TaxExportFile::PAYMENTS, $organization, $start, $end),
            ],
        ]);
    }

    public function download(TaxReportRequest $request, TaxExportFile $file, TaxExport $export): StreamedResponse
    {
        $organization = $request->user()->currentTeam;
        ['start' => $start, 'end' => $end] = $request->range($organization);

        $name = Str::slug($organization->company_name ?? $organization->name) ?: 'organization';

        return response()->streamDownload(
            function () use ($export, $file, $organization, $start, $end): void {
                $stream = fopen('php://output', 'w');

                fwrite($stream, Csv::BYTE_ORDER_MARK);
                Csv::write($stream, $export->headings($file, $organization));

                foreach ($export->rows($file, $organization, $start, $end) as $row) {
                    Csv::write($stream, $row);
                }

                fclose($stream);
            },
            "{$name}-{$file->filename()}-{$start->toDateString()}-to-{$end->toDateString()}.csv",
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }
}
