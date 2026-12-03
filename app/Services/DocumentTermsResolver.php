<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Organization;
use App\ValueObjects\SuggestedTerms;

/**
 * Which terms a new document starts with: the ones last used for the same
 * customer on the same type of document, otherwise the organization's saved
 * default, which invoices and estimates share. Only prefills a form; a
 * document is saved with whatever the person leaves in the field.
 */
class DocumentTermsResolver
{
    /**
     * @param  'invoice'|'estimate'  $type
     */
    public function for(Organization $organization, string $type, ?Customer $customer = null): SuggestedTerms
    {
        $last = $customer === null ? null : $this->lastUsed($organization, $type, $customer);

        return $last
            ? SuggestedTerms::fromInvoice($last)
            : new SuggestedTerms((string) $organization->default_terms);
    }

    /**
     * The customer's latest document of this type that has terms. Held to the
     * organization explicitly, as the global scope only applies when someone is
     * signed in. Archived documents are left out.
     *
     * @param  'invoice'|'estimate'  $type
     */
    private function lastUsed(Organization $organization, string $type, Customer $customer): ?Invoice
    {
        return Invoice::query()
            ->forOrganization($organization->id)
            ->where('customer_id', $customer->id)
            ->where('type', $type)
            ->whereNotNull('terms')
            ->where('terms', '!=', '')
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->first(['id', 'invoice_number', 'terms']);
    }
}
