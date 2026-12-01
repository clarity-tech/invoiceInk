<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Organization;
use App\Services\InvoiceDraftBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The lists behind the Draft with AI dialog's optional picker: which customer
 * the draft is for, then which of their documents to start from. Each list is
 * held to the current organization explicitly, and offered only where drafting
 * itself is.
 */
class InvoiceDraftContextController extends Controller
{
    public function customers(Request $request, InvoiceDraftBuilder $builder): JsonResponse
    {
        $organization = $this->draftingOrganization($request);

        $customers = Customer::query()
            ->where('organization_id', $organization->id)
            ->orderBy('name')
            ->get(['id', 'name', 'currency']);

        return response()->json([
            'customers' => $customers->map(fn (Customer $customer): array => [
                'id' => $customer->id,
                'name' => $customer->name,
                'currency' => $builder->currencyFor($organization, $customer)->value,
            ])->values(),
        ]);
    }

    /**
     * The same documents the AI is shown as reference: the customer's latest,
     * in the currency their next draft is in.
     */
    public function documents(Request $request, InvoiceDraftBuilder $builder, int $customer): JsonResponse
    {
        $organization = $this->draftingOrganization($request);

        $customer = Customer::query()
            ->where('organization_id', $organization->id)
            ->findOrFail($customer);

        return response()->json([
            'documents' => $builder->recentDocuments($organization, $customer)->map(fn (Invoice $invoice): array => [
                'id' => $invoice->id,
                'type' => $invoice->type,
                'invoice_number' => $invoice->invoice_number,
                'subject' => $invoice->subject,
                'issued_at' => $invoice->issued_at?->toDateString(),
                'total' => $invoice->total,
                'currency' => $invoice->currency->value,
            ])->values(),
        ]);
    }

    /**
     * The same checks as drafting: allowed to create invoices, and drafting
     * switched on for the organization.
     */
    private function draftingOrganization(Request $request): Organization
    {
        $this->authorize('create', Invoice::class);

        $organization = $request->user()->currentTeam;

        abort_unless(InvoiceDraftBuilder::isAvailableFor($organization), 403);

        return $organization;
    }
}
