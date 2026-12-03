<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Invoice;
use App\Services\DocumentTermsResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The terms a new document for this customer starts with, which the document
 * form fetches when a customer is picked.
 */
class CustomerTermsController extends Controller
{
    public function show(Request $request, DocumentTermsResolver $resolver, int $customer): JsonResponse
    {
        $this->authorize('create', Invoice::class);

        $validated = $request->validate([
            'type' => ['required', 'in:invoice,estimate'],
        ]);

        $organization = $request->user()->currentTeam;

        $customer = Customer::query()->forOrganization($organization->id)->findOrFail($customer);

        return response()->json($resolver->for($organization, $validated['type'], $customer));
    }
}
