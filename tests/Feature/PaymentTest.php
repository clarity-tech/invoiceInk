<?php

use App\Enums\InvoiceStatus;
use App\Models\Payment;
use App\Models\User;

// --- Record payment ---

test('can record a payment for an invoice', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems(
        ['status' => 'sent', 'total' => 100000],
        [['description' => 'Service', 'quantity' => 1, 'unit_price' => 100000, 'tax_rate' => 0]],
        $org,
    );

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", [
            'amount' => 50000,
            'payment_date' => '2026-03-27',
            'payment_method' => 'bank_transfer',
            'reference' => 'TXN-001',
            'notes' => 'Partial payment',
        ])
        ->assertRedirect();

    expect(Payment::count())->toBe(1);

    $invoice->refresh();
    expect($invoice->amount_paid)->toBe(50000)
        ->and($invoice->status)->toBe(InvoiceStatus::PARTIALLY_PAID);
});

test('full payment marks invoice as paid', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems(
        ['status' => 'sent', 'total' => 100000],
        [['description' => 'Service', 'quantity' => 1, 'unit_price' => 100000, 'tax_rate' => 0]],
        $org,
    );

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", [
            'amount' => 100000,
            'payment_date' => '2026-03-27',
        ])
        ->assertRedirect();

    $invoice->refresh();
    expect($invoice->amount_paid)->toBe(100000)
        ->and($invoice->status)->toBe(InvoiceStatus::PAID);
});

test('multiple payments accumulate correctly', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems(
        ['status' => 'sent', 'total' => 100000],
        [['description' => 'Service', 'quantity' => 1, 'unit_price' => 100000, 'tax_rate' => 0]],
        $org,
    );

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", [
            'amount' => 30000,
            'payment_date' => '2026-03-25',
        ]);

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", [
            'amount' => 70000,
            'payment_date' => '2026-03-27',
        ]);

    expect(Payment::count())->toBe(2);

    $invoice->refresh();
    expect($invoice->amount_paid)->toBe(100000)
        ->and($invoice->status)->toBe(InvoiceStatus::PAID);
});

// --- Delete payment ---

test('can delete a payment and updates invoice status', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems(
        ['status' => 'sent', 'total' => 100000],
        [['description' => 'Service', 'quantity' => 1, 'unit_price' => 100000, 'tax_rate' => 0]],
        $org,
    );

    // Record then delete
    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", [
            'amount' => 100000,
            'payment_date' => '2026-03-27',
        ]);

    $payment = Payment::first();

    $this->actingAs($user)
        ->delete("/invoices/{$invoice->id}/payments/{$payment->id}")
        ->assertRedirect();

    expect(Payment::count())->toBe(0);

    $invoice->refresh();
    expect($invoice->amount_paid)->toBe(0)
        ->and($invoice->status)->toBe(InvoiceStatus::SENT);
});

// --- Which documents take payments ---
//
// One rule, in PaymentService, for the endpoints and for the buttons: an
// invoice takes payments unless it is void, and an estimate never does. A
// draft does -- a payment means it reached the customer, however it got
// there -- and the payment moves it to Partially Paid or Paid.

test('a void invoice refuses a payment and stays void', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems(['status' => 'void', 'total' => 100000], null, $org);

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", [
            'amount' => 100000,
            'payment_date' => '2026-03-27',
        ])
        ->assertSessionHasErrors(['amount' => 'Cannot record payment on a Void invoice.']);

    expect(Payment::count())->toBe(0)
        ->and($invoice->fresh())
        ->status->toBe(InvoiceStatus::VOID)
        ->amount_paid->toBe(0);
});

test('an estimate refuses a payment', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $estimate = createInvoiceWithItems(['type' => 'estimate', 'status' => 'sent', 'total' => 100000], null, $org);

    $this->actingAs($user)
        ->post("/invoices/{$estimate->id}/payments", [
            'amount' => 100000,
            'payment_date' => '2026-03-27',
        ])
        ->assertSessionHasErrors(['amount' => 'Payments can only be recorded on invoices, not estimates.']);

    expect(Payment::count())->toBe(0)
        ->and($estimate->fresh()->status)->toBe(InvoiceStatus::SENT);
});

test('a payment on a draft invoice moves it out of draft', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems(['status' => 'draft', 'total' => 100000], null, $org);

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", [
            'amount' => 40000,
            'payment_date' => '2026-03-27',
        ])
        ->assertSessionHasNoErrors();

    expect(Payment::count())->toBe(1)
        ->and($invoice->fresh())
        ->status->toBe(InvoiceStatus::PARTIALLY_PAID)
        ->amount_paid->toBe(40000);
});

/*
 * A payment recorded before the invoice was voided can still be removed, as a
 * correction. Recalculating used to send the invoice back to Sent.
 */
test('deleting a payment from a void invoice keeps it void', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems(['status' => 'void', 'total' => 100000, 'amount_paid' => 100000], null, $org);
    $payment = $invoice->payments()->create(['amount' => 100000, 'currency' => $invoice->currency, 'payment_date' => '2026-03-20']);

    $this->actingAs($user)
        ->delete("/invoices/{$invoice->id}/payments/{$payment->id}")
        ->assertRedirect();

    expect(Payment::count())->toBe(0)
        ->and($invoice->fresh())
        ->status->toBe(InvoiceStatus::VOID)
        ->amount_paid->toBe(0);
});

test('the document pages say whether a payment can be recorded', function (array $attributes, bool $expected) {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $document = createInvoiceWithItems($attributes, null, $org);

    $this->actingAs($user)
        ->get("/invoices/{$document->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('acceptsPayments', $expected));

    $this->actingAs($user)
        ->get("/invoices/{$document->id}/edit")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('acceptsPayments', $expected));
})->with([
    'sent invoice' => [['status' => 'sent'], true],
    'draft invoice' => [['status' => 'draft'], true],
    'void invoice' => [['status' => 'void'], false],
    'estimate' => [['type' => 'estimate', 'status' => 'sent'], false],
]);

// --- Validation ---

test('payment requires amount and date', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems([], null, $org);

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", [
            'amount' => '',
            'payment_date' => '',
        ])
        ->assertSessionHasErrors(['amount', 'payment_date']);
});

test('payment amount must be positive', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems([], null, $org);

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", [
            'amount' => 0,
            'payment_date' => '2026-03-27',
        ])
        ->assertSessionHasErrors('amount');
});

// --- TDS withheld by the customer ---

test('cash plus the TDS the customer withheld settles the invoice', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems(['status' => 'sent', 'total' => 100000], null, $org);

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", [
            'amount' => 98000,
            'tds_amount' => 2000,
            'tds_section' => '194C',
            'payment_date' => '2026-11-05',
        ])
        ->assertSessionHasNoErrors();

    $invoice->refresh();
    expect($invoice->amount_paid)->toBe(100000)
        ->and($invoice->total)->toBe(100000)
        ->and($invoice->status)->toBe(InvoiceStatus::PAID)
        ->and(Payment::sole()->tds_amount)->toBe(2000)
        ->and(Payment::sole()->tds_section)->toBe('194C');
});

test('TDS can be recorded on its own after the cash', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems(['status' => 'sent', 'total' => 100000], null, $org);

    $this->actingAs($user)->post("/invoices/{$invoice->id}/payments", [
        'amount' => 98000,
        'payment_date' => '2026-11-05',
    ]);
    expect($invoice->fresh()->status)->toBe(InvoiceStatus::PARTIALLY_PAID);

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", [
            'amount' => 0,
            'tds_amount' => 2000,
            'payment_date' => '2026-11-20',
        ])
        ->assertSessionHasNoErrors();

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::PAID);
});

test('a payment cannot add TDS to an invoice that already deducts it', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems(
        ['status' => 'sent', 'subtotal' => 100000, 'tax' => 0, 'total' => 98000, 'tds_rate' => 200, 'tds_amount' => 2000],
        null,
        $org,
    );

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", [
            'amount' => 98000,
            'tds_amount' => 2000,
            'payment_date' => '2026-11-05',
        ])
        ->assertSessionHasErrors('tds_amount');

    // The dialog always sends the field, so a zero must still go through.
    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", [
            'amount' => 98000,
            'tds_amount' => 0,
            'tds_section' => '194C',
            'payment_date' => '2026-11-05',
        ])
        ->assertSessionHasNoErrors();

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::PAID)
        ->and(Payment::sole()->tds_section)->toBeNull();
});

// --- Authorization ---

test('unauthenticated users cannot record payments', function () {
    $invoice = createInvoiceWithItems();

    $this->post("/invoices/{$invoice->id}/payments", [
        'amount' => 10000,
        'payment_date' => '2026-03-27',
    ])->assertRedirect('/login');
});

// --- Edit page shows payments ---

test('invoice edit page loads with payments data', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems([], null, $org);

    $invoice->payments()->create([
        'amount' => 50000,
        'currency' => $invoice->currency,
        'payment_date' => '2026-03-27',
        'payment_method' => 'bank_transfer',
    ]);

    $this->actingAs($user)
        ->get("/invoices/{$invoice->id}/edit")
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page
            ->component('Invoices/Edit')
            ->has('invoice.payments', 1)
        );
});
