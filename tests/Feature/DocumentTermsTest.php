<?php

use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Default terms: a new invoice or estimate starts with the organization's
 * saved terms, and picking a customer swaps them for the terms last used with
 * that customer on the same type of document.
 */

function termsOrganization(array $attributes = []): Organization
{
    return createOrganizationWithLocation(array_merge([
        'default_terms' => 'Payment is due within 30 days.',
    ], $attributes), [], createUserWithTeam());
}

function termsCustomer(Organization $organization, string $name = 'Northwind Traders'): Customer
{
    return createCustomerWithLocation(['name' => $name], [], $organization);
}

function viewerOf(Organization $organization): User
{
    $viewer = User::factory()->create();
    $organization->users()->attach($viewer, ['role' => 'viewer']);
    $viewer->switchTeam($organization);

    return $viewer;
}

describe('saving default terms', function () {
    it('saves the terms new invoices and estimates start with', function () {
        $organization = termsOrganization(['default_terms' => null]);
        $settings = route('organizations.edit', ['organization' => $organization, 'tab' => 'terms']);

        $this->actingAs($organization->owner)->from($settings)
            ->put(route('organizations.update-terms', $organization), ['default_terms' => 'Due on receipt.'])
            ->assertRedirect($settings);

        expect($organization->fresh()->default_terms)->toBe('Due on receipt.');
    });

    it('clears terms saved empty', function () {
        $organization = termsOrganization();

        $this->actingAs($organization->owner)
            ->put(route('organizations.update-terms', $organization), ['default_terms' => ''])
            ->assertSessionHasNoErrors();

        expect($organization->fresh()->default_terms)->toBeNull();
    });

    it('refuses terms longer than 255 characters', function () {
        $organization = termsOrganization();

        $this->actingAs($organization->owner)
            ->put(route('organizations.update-terms', $organization), ['default_terms' => str_repeat('a', 256)])
            ->assertSessionHasErrors('default_terms');
    });

    it('is only for members who manage the organization', function () {
        $organization = termsOrganization();

        $this->actingAs(viewerOf($organization))
            ->put(route('organizations.update-terms', $organization), ['default_terms' => 'Mine now.'])
            ->assertForbidden();

        expect($organization->fresh()->default_terms)->toBe('Payment is due within 30 days.');
    });
});

describe('a new document', function () {
    it('starts with the default terms, invoice or estimate', function (string $route) {
        $organization = termsOrganization();

        $this->actingAs($organization->owner)->get(route($route))
            ->assertInertia(fn (Assert $page) => $page
                ->where('defaults.terms', 'Payment is due within 30 days.')
                ->where('defaults.terms_from', null));
    })->with(['invoice' => 'invoices.create', 'estimate' => 'estimates.create']);

    it('starts empty when no default is saved', function () {
        $organization = termsOrganization(['default_terms' => null]);

        $this->actingAs($organization->owner)->get(route('invoices.create'))
            ->assertInertia(fn (Assert $page) => $page->where('defaults.terms', ''));
    });

    it("keeps a duplicate's terms, even empty ones", function (?string $sourceTerms, ?string $from) {
        $organization = termsOrganization();
        $source = createInvoiceWithItems(['invoice_number' => 'INV-26004', 'terms' => $sourceTerms], null, $organization, termsCustomer($organization));

        $this->actingAs($organization->owner)->get(route('invoices.create', ['from' => $source->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('defaults.terms', $sourceTerms ?? '')
                ->where('defaults.terms_from', $from));
    })->with([
        'with terms' => ['Net 7.', 'INV-26004'],
        'without' => [null, null],
    ]);
});

describe("a customer's terms", function () {
    it('are the ones last used with them on the same type of document', function () {
        $organization = termsOrganization();
        $customer = termsCustomer($organization);
        $other = termsCustomer($organization, 'Globex Corporation');
        createInvoiceWithItems(['invoice_number' => 'INV-26001', 'issued_at' => '2026-08-31', 'terms' => 'Older terms.'], null, $organization, $customer);
        createInvoiceWithItems(['invoice_number' => 'INV-26002', 'issued_at' => '2026-09-30', 'terms' => 'Last used.'], null, $organization, $customer);
        createInvoiceWithItems(['invoice_number' => 'INV-26003', 'issued_at' => '2026-10-15', 'terms' => null], null, $organization, $customer);
        createInvoiceWithItems(['invoice_number' => 'EST-26001', 'type' => 'estimate', 'issued_at' => '2026-10-20', 'terms' => 'An estimate.'], null, $organization, $customer);
        createInvoiceWithItems(['invoice_number' => 'INV-26005', 'issued_at' => '2026-10-25', 'terms' => 'Archived.'], null, $organization, $customer)->delete();
        createInvoiceWithItems(['invoice_number' => 'INV-26006', 'issued_at' => '2026-10-30', 'terms' => 'Someone else.'], null, $organization, $other);

        $this->actingAs($organization->owner)
            ->getJson(route('customers.terms', ['customer' => $customer, 'type' => 'invoice']))
            ->assertOk()
            ->assertExactJson(['terms' => 'Last used.', 'terms_from' => 'INV-26002']);

        $this->getJson(route('customers.terms', ['customer' => $customer, 'type' => 'estimate']))
            ->assertExactJson(['terms' => 'An estimate.', 'terms_from' => 'EST-26001']);
    });

    it("are the organization's default when they have none", function () {
        $organization = termsOrganization();
        $customer = termsCustomer($organization);
        createInvoiceWithItems(['terms' => null], null, $organization, $customer);

        $this->actingAs($organization->owner)
            ->getJson(route('customers.terms', ['customer' => $customer, 'type' => 'estimate']))
            ->assertExactJson(['terms' => 'Payment is due within 30 days.', 'terms_from' => null]);
    });

    it("are not shown for another organization's customer", function () {
        $organization = termsOrganization();
        $theirs = termsCustomer(termsOrganization());

        $this->actingAs($organization->owner)
            ->getJson(route('customers.terms', ['customer' => $theirs, 'type' => 'invoice']))
            ->assertNotFound();
    });

    it('need a document type', function () {
        $organization = termsOrganization();
        $customer = termsCustomer($organization);

        $this->actingAs($organization->owner)
            ->getJson(route('customers.terms', ['customer' => $customer, 'type' => 'receipt']))
            ->assertJsonValidationErrors('type');
    });

    it('are only for members who can create documents', function () {
        $organization = termsOrganization();
        $customer = termsCustomer($organization);

        $this->actingAs(viewerOf($organization))
            ->getJson(route('customers.terms', ['customer' => $customer, 'type' => 'invoice']))
            ->assertForbidden();
    });
});
