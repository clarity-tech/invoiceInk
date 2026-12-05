<?php

/**
 * The list's Total column says what is still owed on each outstanding
 * invoice, from `remaining_balance`. That is an accessor, so the model does
 * not serialise it; the list adds it per row, and the column goes blank if it
 * ever stops doing so.
 */
test('the invoice list sends each document what is still owed on it', function () {
    $organization = createOrganizationWithLocation();
    $customer = createCustomerWithLocation([], [], $organization);
    $this->actingAs($organization->owner);

    createInvoiceWithItems([
        'invoice_number' => 'INV-PART-1',
        'status' => 'partially_paid',
        'total' => 5900000,
        'amount_paid' => 2000000,
    ], null, $organization, $customer);

    $this->get('/invoices')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoices.data.0.invoice_number', 'INV-PART-1')
            ->where('invoices.data.0.remaining_balance', 3900000)
            ->where('invoices.data.0.amount_paid', 2000000)
        );
});
