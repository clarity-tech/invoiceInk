<?php

namespace App\Http\Controllers;

use App\Contracts\Services\PdfServiceInterface;
use App\Currency;
use App\Models\Customer;
use App\Services\CustomerStatements;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * A customer's statement of account for a period, as a PDF download. Opened
 * from the Statement dialog on the customer page.
 */
class CustomerStatementController extends Controller
{
    public function show(Request $request, Customer $customer, CustomerStatements $statements, PdfServiceInterface $pdf): Response
    {
        $this->authorize('view', $customer);

        $currencies = array_map(fn (Currency $currency): string => $currency->value, $statements->currencies($customer));

        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'currency' => ['required', Rule::in($currencies)],
        ]);

        $statement = $statements->build(
            $customer,
            Currency::from($validated['currency']),
            Carbon::parse($validated['from']),
            Carbon::parse($validated['to']),
        );

        return $pdf->downloadStatementPdf($statement);
    }
}
