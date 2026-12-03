<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use Illuminate\Http\JsonResponse;

class InvoiceEmailStatusController extends Controller
{
    /**
     * Whether an email about this document is still on its way. The document
     * and edit pages ask every few seconds after a send, and reload once it
     * settles; this keeps each check to one query rather than a page's worth.
     */
    public function show(Invoice $invoice): JsonResponse
    {
        $this->authorize('view', $invoice);

        return response()->json(['sending' => $invoice->hasEmailInProgress()]);
    }
}
