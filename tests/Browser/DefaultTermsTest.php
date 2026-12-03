<?php

use App\Models\User;

/*
 * A person saves their usual terms once; each new invoice starts with them,
 * and with a returning customer's own terms once that customer is picked.
 * Terms they type themselves are never replaced.
 */
it('saves the terms new documents start with', function () {
    $user = User::factory()->withPersonalTeam()->create(['email' => 'default-terms-settings@example.test']);
    $organization = createOrganizationWithLocation([], [], $user);

    $this->actingAs($user);

    $this->visit("/organizations/{$organization->id}/edit?tab=terms")
        ->assertNoJavascriptErrors()
        ->assertSee('Terms & Conditions')
        ->fill('#default-terms', 'Payment is due within 30 days.')
        ->click('button:has-text("Save Terms")')
        ->waitForText('Saved.');

    expect($organization->fresh()->default_terms)->toBe('Payment is due within 30 days.');
});

it("starts a new invoice with the saved terms, then the customer's last ones", function () {
    $user = User::factory()->withPersonalTeam()->create(['email' => 'default-terms@example.test']);
    $organization = createOrganizationWithLocation(['default_terms' => 'Payment is due within 30 days.'], [], $user);
    $returning = createCustomerWithLocation(['name' => 'Returning Customer'], [], $organization);
    $newcomer = createCustomerWithLocation(['name' => 'New Customer'], [], $organization);
    createInvoiceWithItems(['invoice_number' => 'INV-26007', 'terms' => 'Pay within 7 days of delivery.'], null, $organization, $returning);

    $this->actingAs($user);

    $customer = 'select:has(option:text("Select customer"))';
    $terms = 'textarea[placeholder="e.g. Payment due within 7 days..."]';

    $this->visit('/invoices/create')
        ->assertNoJavascriptErrors()
        ->assertValue($terms, 'Payment is due within 30 days.')
        ->assertSee('Your default terms')
        ->select($customer, (string) $returning->id)
        ->waitForText('Taken from INV-26007.')
        ->assertValue($terms, 'Pay within 7 days of delivery.')
        ->select($customer, (string) $newcomer->id)
        ->waitForText('Your default terms')
        ->assertValue($terms, 'Payment is due within 30 days.')
        ->fill($terms, 'Our own wording for this one.')
        ->select($customer, (string) $returning->id)
        ->assertValue($terms, 'Our own wording for this one.')
        ->assertDontSee('Taken from INV-26007.');
});
