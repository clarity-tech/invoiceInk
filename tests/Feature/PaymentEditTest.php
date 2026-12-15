<?php

use App\Currency;
use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentActivity;
use App\Models\User;

/**
 * A signed-in owner, an invoice of 1,000.00 part-paid with one payment of
 * 400.00 (already counted in amount_paid), and that payment.
 *
 * @param  array<string, mixed>  $invoiceAttributes
 * @param  array<string, mixed>  $paymentAttributes
 * @return array{0: User, 1: Invoice, 2: Payment}
 */
function aPaymentToEdit(array $invoiceAttributes = [], array $paymentAttributes = []): array
{
    $user = User::factory()->withPersonalTeam()->create(['name' => 'Priya Nair']);
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems(array_merge([
        'status' => 'partially_paid',
        'total' => 100000,
        'amount_paid' => 40000,
    ], $invoiceAttributes), null, $org);

    $payment = $invoice->payments()->create(array_merge([
        'amount' => 40000,
        'currency' => $invoice->currency,
        'payment_date' => '2026-12-01',
        'payment_method' => 'bank_transfer',
        'reference' => 'TXN-1',
        'notes' => 'First instalment',
    ], $paymentAttributes));

    return [$user, $invoice, $payment];
}

/**
 * What the payment dialog sends: every field, whether or not it changed.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function paymentForm(Payment $payment, array $overrides = []): array
{
    return array_merge([
        'amount' => $payment->amount,
        'tds_amount' => $payment->tds_amount,
        'tds_section' => $payment->tds_section,
        'received_amount' => $payment->received_amount,
        'payment_date' => $payment->payment_date->toDateString(),
        'payment_method' => $payment->payment_method,
        'reference' => $payment->reference,
        'notes' => $payment->notes,
    ], $overrides);
}

function paymentUrl(Invoice $invoice, Payment $payment): string
{
    return route('invoices.payments.update', [$invoice, $payment], absolute: false);
}

// --- Editing a payment ---

test('a recorded payment can be edited', function () {
    [$user, $invoice, $payment] = aPaymentToEdit();

    $this->actingAs($user)
        ->from(route('invoices.show', $invoice))
        ->put(paymentUrl($invoice, $payment), [
            'amount' => 70000,
            'payment_date' => '2026-12-05',
            'payment_method' => 'upi',
            'reference' => 'TXN-2',
            'notes' => 'Corrected',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('invoices.show', $invoice))
        ->assertSessionHas('success', 'Payment updated.');

    expect($payment->fresh())
        ->amount->toBe(70000)
        ->payment_date->toDateString()->toBe('2026-12-05')
        ->payment_method->toBe('upi')
        ->reference->toBe('TXN-2')
        ->notes->toBe('Corrected')
        ->and(Payment::count())->toBe(1);
});

test('editing keeps the payment on its invoice, in its currency', function () {
    [$user, $invoice, $payment] = aPaymentToEdit();
    $otherInvoice = createInvoiceWithItems([], null, $invoice->organization);

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, [
            'amount' => 45000,
            'currency' => 'USD',
            'invoice_id' => $otherInvoice->id,
        ]))
        ->assertSessionHasNoErrors();

    expect($payment->fresh())
        ->invoice_id->toBe($invoice->id)
        ->currency->toBe($invoice->currency);
});

test('editing a payment moves the invoice between unpaid, part paid and paid', function (
    string $status,
    int $storedAmount,
    int $newAmount,
    InvoiceStatus $expectedStatus,
) {
    [$user, $invoice, $payment] = aPaymentToEdit(
        ['status' => $status, 'amount_paid' => $storedAmount],
        ['amount' => $storedAmount],
    );

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['amount' => $newAmount]))
        ->assertSessionHasNoErrors();

    expect($invoice->fresh())
        ->amount_paid->toBe($newAmount)
        ->status->toBe($expectedStatus);
})->with([
    'part paid up to paid' => ['partially_paid', 40000, 100000, InvoiceStatus::PAID],
    'paid down to part paid' => ['paid', 100000, 60000, InvoiceStatus::PARTIALLY_PAID],
    'part paid, still part paid' => ['partially_paid', 40000, 25000, InvoiceStatus::PARTIALLY_PAID],
]);

test('a payment on a sent invoice can be edited into a part payment', function () {
    // A "sent" invoice with a payment on it, as the seeded and imported ones can be.
    [$user, $invoice, $payment] = aPaymentToEdit(['status' => 'sent', 'amount_paid' => 0]);

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['amount' => 30000]))
        ->assertSessionHasNoErrors();

    expect($invoice->fresh())
        ->amount_paid->toBe(30000)
        ->status->toBe(InvoiceStatus::PARTIALLY_PAID);
});

test('an edit may take a payment past the total, as recording one may', function () {
    [$user, $invoice, $payment] = aPaymentToEdit();

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['amount' => 120000]))
        ->assertSessionHasNoErrors();

    expect($invoice->fresh())
        ->amount_paid->toBe(120000)
        ->status->toBe(InvoiceStatus::PAID);
});

test('the other payments on the invoice still count when one is edited', function () {
    [$user, $invoice, $payment] = aPaymentToEdit();
    $invoice->payments()->create([
        'amount' => 30000,
        'currency' => $invoice->currency,
        'payment_date' => '2026-12-02',
    ]);
    $invoice->update(['amount_paid' => 70000]);

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['amount' => 70000]))
        ->assertSessionHasNoErrors();

    expect($invoice->fresh())
        ->amount_paid->toBe(100000)
        ->status->toBe(InvoiceStatus::PAID);
});

// --- Editing the TDS on a payment ---

test('the TDS on a payment can be changed, and counts toward the invoice', function () {
    [$user, $invoice, $payment] = aPaymentToEdit(
        ['status' => 'paid', 'amount_paid' => 100000],
        ['amount' => 98000, 'tds_amount' => 2000, 'tds_section' => '194C'],
    );

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, [
            'amount' => 96000,
            'tds_amount' => 2000,
            'tds_section' => '194J',
        ]))
        ->assertSessionHasNoErrors();

    expect($payment->fresh())
        ->amount->toBe(96000)
        ->tds_section->toBe('194J')
        ->and($invoice->fresh())
        ->amount_paid->toBe(98000)
        ->status->toBe(InvoiceStatus::PARTIALLY_PAID);
});

test('removing the TDS from a payment also drops its section', function () {
    [$user, $invoice, $payment] = aPaymentToEdit(
        ['status' => 'paid', 'amount_paid' => 100000],
        ['amount' => 98000, 'tds_amount' => 2000, 'tds_section' => '194C'],
    );

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, [
            'amount' => 100000,
            'tds_amount' => 0,
            'tds_section' => '194C',
        ]))
        ->assertSessionHasNoErrors();

    expect($payment->fresh())
        ->tds_amount->toBe(0)
        ->tds_section->toBeNull();
});

test('a payment that is only TDS can be edited, but not emptied', function () {
    [$user, $invoice, $payment] = aPaymentToEdit(
        ['status' => 'paid', 'amount_paid' => 100000],
        ['amount' => 0, 'tds_amount' => 100000, 'tds_section' => '194C'],
    );

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['tds_amount' => 90000]))
        ->assertSessionHasNoErrors();

    expect($payment->fresh()->tds_amount)->toBe(90000);

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['amount' => 0, 'tds_amount' => 0]))
        ->assertSessionHasErrors(['amount' => 'Enter the amount received or the TDS deducted.']);

    expect($payment->fresh()->tds_amount)->toBe(90000);
});

test('an invoice whose payments carry TDS still lets that payment be edited', function () {
    // The invoice has no TDS of its own: InvoiceController::update() refuses to
    // add it once a payment carries some, so the two never overlap.
    [$user, $invoice, $payment] = aPaymentToEdit(
        ['status' => 'paid', 'amount_paid' => 100000],
        ['amount' => 98000, 'tds_amount' => 2000, 'tds_section' => '194C'],
    );

    expect($invoice->hasTds())->toBeFalse();

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, [
            'amount' => 97000,
            'tds_amount' => 3000,
        ]))
        ->assertSessionHasNoErrors();

    expect($payment->fresh())->tds_amount->toBe(3000);
});

test('a payment cannot be edited to add TDS to an invoice that already deducts it', function () {
    [$user, $invoice, $payment] = aPaymentToEdit([
        'status' => 'partially_paid',
        'subtotal' => 100000,
        'tax' => 0,
        'total' => 98000,
        'tds_rate' => 200,
        'tds_amount' => 2000,
        'amount_paid' => 40000,
    ]);

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['tds_amount' => 2000, 'tds_section' => '194C']))
        ->assertSessionHasErrors(['tds_amount' => 'This invoice already deducts TDS from its total.']);

    expect($payment->fresh()->tds_amount)->toBe(0);

    // The dialog always sends the field, so a zero must still go through.
    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['amount' => 45000, 'tds_amount' => 0]))
        ->assertSessionHasNoErrors();

    expect($payment->fresh()->amount)->toBe(45000);
});

test('TDS counted twice, on the invoice and a payment, can be corrected by editing the payment', function () {
    [$user, $invoice, $payment] = aPaymentToEdit(
        ['status' => 'paid', 'subtotal' => 100000, 'tax' => 0, 'total' => 98000, 'tds_rate' => 200, 'tds_amount' => 2000, 'amount_paid' => 100000],
        ['amount' => 98000, 'tds_amount' => 2000, 'tds_section' => '194C'],
    );

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['tds_amount' => 0]))
        ->assertSessionHasNoErrors();

    expect($payment->fresh())->tds_amount->toBe(0)
        ->and($invoice->fresh()->amount_paid)->toBe(98000);
});

// --- Validation ---

test('an edited payment is validated like a recorded one', function (array $overrides, string|array $errors) {
    [$user, $invoice, $payment] = aPaymentToEdit();

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, $overrides))
        ->assertSessionHasErrors($errors);

    expect($payment->fresh())
        ->amount->toBe(40000)
        ->reference->toBe('TXN-1');
})->with([
    'no amount' => [['amount' => ''], 'amount'],
    'a negative amount' => [['amount' => -1], 'amount'],
    'a fractional amount' => [['amount' => 10.5], 'amount'],
    'a negative TDS' => [['tds_amount' => -5], 'tds_amount'],
    'nothing at all' => [['amount' => 0, 'tds_amount' => 0], ['amount' => 'Enter the amount received or the TDS deducted.']],
    'no date' => [['payment_date' => ''], 'payment_date'],
    'a date that is not one' => [['payment_date' => 'last Tuesday-ish'], 'payment_date'],
    'a reference that is too long' => [['reference' => str_repeat('x', 256)], 'reference'],
    'notes that are too long' => [['notes' => str_repeat('x', 1001)], 'notes'],
    'a section that is too long' => [['tds_amount' => 100, 'tds_section' => str_repeat('1', 21)], 'tds_section'],
]);

// --- Whose payment it is ---

test('a payment of another invoice cannot be edited through this one', function () {
    [$user, $invoice, $payment] = aPaymentToEdit();
    $other = createInvoiceWithItems(['amount_paid' => 5000], null, $invoice->organization);
    $theirs = $other->payments()->create(['amount' => 5000, 'currency' => $other->currency, 'payment_date' => '2026-12-01']);

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $theirs), paymentForm($theirs, ['amount' => 9000]))
        ->assertNotFound();

    expect($theirs->fresh()->amount)->toBe(5000)
        ->and($other->fresh()->amount_paid)->toBe(5000)
        ->and(PaymentActivity::count())->toBe(0);
});

test('another organization\'s invoice and payment cannot be edited', function () {
    [$user, $invoice, $payment] = aPaymentToEdit();
    [, $foreignInvoice, $foreignPayment] = aPaymentToEdit();

    $this->actingAs($user)
        ->put(paymentUrl($foreignInvoice, $foreignPayment), paymentForm($foreignPayment, ['amount' => 90000]))
        ->assertNotFound();

    // Their payment, reached through an invoice of ours.
    $this->actingAs($user)
        ->put(paymentUrl($invoice, $foreignPayment), paymentForm($foreignPayment, ['amount' => 90000]))
        ->assertNotFound();

    expect($foreignPayment->fresh()->amount)->toBe(40000)
        ->and($foreignInvoice->fresh()->amount_paid)->toBe(40000)
        ->and($payment->fresh()->amount)->toBe(40000)
        ->and(PaymentActivity::withoutGlobalScopes()->count())->toBe(0);
});

test('a member who can only read cannot edit a payment', function () {
    [$owner, $invoice, $payment] = aPaymentToEdit();
    $viewer = User::factory()->create();
    $invoice->organization->users()->attach($viewer, ['role' => 'viewer']);
    $viewer->switchTeam($invoice->organization);

    $this->actingAs($viewer)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['amount' => 90000]))
        ->assertForbidden();

    expect($payment->fresh()->amount)->toBe(40000)
        ->and(PaymentActivity::count())->toBe(0);
});

test('a member who can update but not delete may still edit a payment', function () {
    [$owner, $invoice, $payment] = aPaymentToEdit();
    $editor = User::factory()->create();
    $invoice->organization->users()->attach($editor, ['role' => 'editor']);
    $editor->switchTeam($invoice->organization);

    $this->actingAs($editor)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['amount' => 41000]))
        ->assertSessionHasNoErrors();

    expect($payment->fresh()->amount)->toBe(41000);

    $this->actingAs($editor)
        ->delete("/invoices/{$invoice->id}/payments/{$payment->id}")
        ->assertForbidden();
});

test('unauthenticated users cannot edit payments', function () {
    [, $invoice, $payment] = aPaymentToEdit();

    $this->put(paymentUrl($invoice, $payment), paymentForm($payment))
        ->assertRedirect('/login');
});

// --- Void invoices and estimates ---

/*
 * Deleting a payment stays open on a void invoice as a correction. Editing is
 * the gentler correction, so it is open too: the invoice stays void and its
 * amount_paid follows its payments.
 */
test('a payment on a void invoice can be corrected and the invoice stays void', function () {
    [$user, $invoice, $payment] = aPaymentToEdit(
        ['status' => 'void', 'amount_paid' => 40000],
    );

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['amount' => 100000]))
        ->assertSessionHasNoErrors();

    expect($payment->fresh()->amount)->toBe(100000)
        ->and($invoice->fresh())
        ->status->toBe(InvoiceStatus::VOID)
        ->amount_paid->toBe(100000);
});

test('a payment on an estimate cannot be edited', function () {
    [$user, $estimate, $payment] = aPaymentToEdit(
        ['type' => 'estimate', 'status' => 'sent', 'amount_paid' => 0],
    );

    $this->actingAs($user)
        ->put(paymentUrl($estimate, $payment), paymentForm($payment, ['amount' => 90000]))
        ->assertSessionHasErrors(['amount' => 'Payments can only be edited on invoices, not estimates.']);

    expect($payment->fresh()->amount)->toBe(40000)
        ->and($estimate->fresh())
        ->status->toBe(InvoiceStatus::SENT)
        ->amount_paid->toBe(0)
        ->and(PaymentActivity::count())->toBe(0);
});

// --- Saving without changing anything ---

test('saving a payment without changing it does nothing to the payment or the invoice', function () {
    [$user, $invoice, $payment] = aPaymentToEdit(
        [],
        ['amount' => 38000, 'tds_amount' => 2000, 'tds_section' => '194C'],
    );
    $storedPayment = $payment->fresh()->getAttributes();
    $storedInvoice = $invoice->fresh()->getAttributes();

    $this->travel(2)->hours();

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment))
        ->assertSessionHasNoErrors();

    expect($payment->fresh()->getAttributes())->toBe($storedPayment)
        ->and($invoice->fresh()->getAttributes())->toBe($storedInvoice)
        ->and(PaymentActivity::count())->toBe(0);
});

test('a form that sends a TDS section with no TDS is still a no-op', function () {
    [$user, $invoice, $payment] = aPaymentToEdit();

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['tds_amount' => 0, 'tds_section' => '194C']))
        ->assertSessionHasNoErrors();

    expect($payment->fresh()->tds_section)->toBeNull()
        ->and(PaymentActivity::count())->toBe(0);
});

// --- The amount the bank credited ---

/**
 * A signed-in owner whose own currency is INR, a USD invoice of 8,000.00
 * raised at 82.50, and its one payment: the whole amount, credited by the bank
 * as ₹6,64,400.00.
 *
 * @return array{0: User, 1: Invoice, 2: Payment}
 */
function aCreditedPayment(): array
{
    $user = User::factory()->withPersonalTeam()->create(['name' => 'Priya Nair']);
    $org = createOrganizationWithLocation(['currency' => 'INR'], [], $user);
    $invoice = createInvoiceWithItems([
        'status' => 'paid',
        'currency' => 'USD',
        'exchange_rate' => 82.5,
        'subtotal' => 800000,
        'tax' => 0,
        'total' => 800000,
        'amount_paid' => 800000,
    ], null, $org);

    $payment = $invoice->payments()->create([
        'amount' => 800000,
        'currency' => 'USD',
        'received_amount' => 66440000,
        'payment_date' => '2026-12-05',
    ]);

    return [$user, $invoice, $payment];
}

test('the amount the bank credited can be corrected, and the trail names only it', function () {
    [$user, $invoice, $payment] = aCreditedPayment();

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['received_amount' => 66000000]))
        ->assertSessionHasNoErrors();

    $entry = PaymentActivity::sole();

    expect($payment->fresh()->received_amount)->toBe(66000000)
        ->and($entry->old_values)->toBe(['received_amount' => 66440000])
        ->and($entry->new_values)->toBe(['received_amount' => 66000000])
        ->and($entry->description())->toContain(
            'Received '.Currency::INR->formatAmount(66440000).' → '.Currency::INR->formatAmount(66000000),
        );
});

test('saving the dialog as it opened keeps what the bank credited, and writes no entry', function () {
    [$user, $invoice, $payment] = aCreditedPayment();

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['notes' => 'Chased twice']))
        ->assertSessionHasNoErrors();

    $entry = PaymentActivity::sole();

    expect($payment->fresh()->received_amount)->toBe(66440000)
        ->and($entry->new_values)->toBe(['notes' => 'Chased twice']);
});

test('a form that leaves the amount the bank credited blank clears it, and the trail says so', function () {
    [$user, $invoice, $payment] = aCreditedPayment();

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['received_amount' => null]))
        ->assertSessionHasNoErrors();

    $entry = PaymentActivity::sole();

    expect($payment->fresh()->received_amount)->toBeNull()
        ->and($entry->old_values)->toBe(['received_amount' => 66440000])
        ->and($entry->new_values)->toBe(['received_amount' => null])
        ->and($entry->description())->toContain('Received '.Currency::INR->formatAmount(66440000).' → none');
});

test('the trail of a recorded payment carries what the bank credited', function () {
    [$user, $invoice] = aCreditedPayment();
    $invoice->payments()->delete();
    $invoice->update(['status' => 'sent', 'amount_paid' => 0]);

    $this->actingAs($user)
        ->post(route('invoices.payments.store', $invoice, absolute: false), [
            'amount' => 800000,
            'received_amount' => 66440000,
            'payment_date' => '2026-12-05',
        ])
        ->assertSessionHasNoErrors();

    $entry = PaymentActivity::sole();

    expect($entry->new_values['received_amount'])->toBe(66440000)
        ->and($entry->description())->toContain('Received '.Currency::INR->formatAmount(66440000));
});

test('an edit cannot add what the bank credited where nothing is converted', function () {
    [$user, $invoice, $payment] = aPaymentToEdit();

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['received_amount' => 40000]))
        ->assertSessionHasErrors('received_amount');

    expect($payment->fresh()->received_amount)->toBeNull()
        ->and(PaymentActivity::count())->toBe(0);
});

test('an edit cannot keep what the bank credited on a payment with no cash left in it', function () {
    [$user, $invoice, $payment] = aCreditedPayment();

    $this->actingAs($user)
        ->put(paymentUrl($invoice, $payment), paymentForm($payment, ['amount' => 0, 'tds_amount' => 5000]))
        ->assertSessionHasErrors('received_amount');

    expect($payment->fresh())
        ->amount->toBe(800000)
        ->received_amount->toBe(66440000)
        ->and(PaymentActivity::count())->toBe(0);
});
