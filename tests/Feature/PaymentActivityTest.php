<?php

use App\Enums\InvoiceStatus;
use App\Enums\PaymentActivityEvent;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentActivity;
use App\Models\User;
use App\Services\PaymentService;

/**
 * A signed-in owner and a sent invoice of 1,000.00, without payments.
 *
 * @return array{0: User, 1: Invoice}
 */
function anInvoiceToPay(string $status = 'sent'): array
{
    $user = User::factory()->withPersonalTeam()->create(['name' => 'Priya Nair']);
    $org = createOrganizationWithLocation([], [], $user);
    $invoice = createInvoiceWithItems(['status' => $status, 'total' => 100000], null, $org);

    return [$user, $invoice];
}

function aRecordedPayment(Invoice $invoice, array $overrides = []): Payment
{
    return app(PaymentService::class)->recordPayment($invoice, array_merge([
        'amount' => 40000,
        'payment_date' => '2026-12-01',
        'payment_method' => 'bank_transfer',
        'reference' => 'TXN-1',
    ], $overrides));
}

// --- What gets written ---

test('recording a payment writes an entry with the whole payment', function () {
    [$user, $invoice] = anInvoiceToPay();

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", [
            'amount' => 38000,
            'tds_amount' => 2000,
            'tds_section' => '194C',
            'payment_date' => '2026-12-01',
            'payment_method' => 'upi',
            'reference' => 'TXN-1',
            'notes' => 'First instalment',
        ])
        ->assertSessionHasNoErrors();

    $payment = Payment::sole();
    $entry = PaymentActivity::sole();

    expect($entry)
        ->organization_id->toBe($invoice->organization_id)
        ->invoice_id->toBe($invoice->id)
        ->payment_id->toBe($payment->id)
        ->user_id->toBe($user->id)
        ->user_name->toBe('Priya Nair')
        ->event->toBe(PaymentActivityEvent::RECORDED)
        ->currency->toBe($invoice->currency)
        ->old_values->toBeNull()
        ->new_values->toBe([
            'amount' => 38000,
            'tds_amount' => 2000,
            'tds_section' => '194C',
            'received_amount' => null,
            'payment_date' => '2026-12-01',
            'payment_method' => 'upi',
            'reference' => 'TXN-1',
            'notes' => 'First instalment',
        ])
        ->and($entry->created_at)->not->toBeNull();
});

test('editing a payment writes an entry with only the fields that changed', function () {
    [$user, $invoice] = anInvoiceToPay();
    $payment = aRecordedPayment($invoice);

    $this->actingAs($user)
        ->put("/invoices/{$invoice->id}/payments/{$payment->id}", [
            'amount' => 70000,
            'tds_amount' => 0,
            'payment_date' => '2026-12-01',
            'payment_method' => 'bank_transfer',
            'reference' => 'TXN-2',
            'notes' => '',
        ])
        ->assertSessionHasNoErrors();

    $entry = PaymentActivity::where('event', 'edited')->sole();

    expect($entry)
        ->organization_id->toBe($invoice->organization_id)
        ->invoice_id->toBe($invoice->id)
        ->payment_id->toBe($payment->id)
        ->user_id->toBe($user->id)
        ->user_name->toBe('Priya Nair')
        ->old_values->toBe(['amount' => 40000, 'reference' => 'TXN-1'])
        ->new_values->toBe(['amount' => 70000, 'reference' => 'TXN-2'])
        ->and(PaymentActivity::count())->toBe(2);
});

test('an edit that clears a field is logged with the field going to null', function () {
    [$user, $invoice] = anInvoiceToPay();
    $payment = aRecordedPayment($invoice, ['notes' => 'Cheque to follow']);

    $this->actingAs($user)
        ->put("/invoices/{$invoice->id}/payments/{$payment->id}", [
            'amount' => 40000,
            'payment_date' => '2026-12-01',
            'payment_method' => 'bank_transfer',
            'reference' => 'TXN-1',
            'notes' => null,
        ])
        ->assertSessionHasNoErrors();

    expect(PaymentActivity::where('event', 'edited')->sole())
        ->old_values->toBe(['notes' => 'Cheque to follow'])
        ->new_values->toBe(['notes' => null]);
});

test('an edit that touches nothing writes no entry', function () {
    [$user, $invoice] = anInvoiceToPay();
    $payment = aRecordedPayment($invoice);

    $this->actingAs($user)
        ->put("/invoices/{$invoice->id}/payments/{$payment->id}", [
            'amount' => 40000,
            'tds_amount' => 0,
            'tds_section' => null,
            'payment_date' => '2026-12-01T00:00:00.000000Z',
            'payment_method' => 'bank_transfer',
            'reference' => 'TXN-1',
            'notes' => null,
        ])
        ->assertSessionHasNoErrors();

    expect(PaymentActivity::count())->toBe(1)
        ->and(PaymentActivity::sole()->event)->toBe(PaymentActivityEvent::RECORDED);
});

test('deleting a payment writes an entry that outlives it', function () {
    [$user, $invoice] = anInvoiceToPay();
    $payment = aRecordedPayment($invoice);

    $this->actingAs($user)
        ->from(route('invoices.show', $invoice))
        ->delete("/invoices/{$invoice->id}/payments/{$payment->id}")
        ->assertRedirect(route('invoices.show', $invoice));

    expect(Payment::count())->toBe(0);

    $entry = PaymentActivity::where('event', 'deleted')->sole();

    expect($entry)
        ->payment_id->toBe($payment->id)
        ->invoice_id->toBe($invoice->id)
        ->user_name->toBe('Priya Nair')
        ->old_values->toBe([
            'amount' => 40000,
            'tds_amount' => 0,
            'tds_section' => null,
            'received_amount' => null,
            'payment_date' => '2026-12-01',
            'payment_method' => 'bank_transfer',
            'reference' => 'TXN-1',
            'notes' => null,
        ])
        ->new_values->toBeNull()
        // The trail of a payment that is gone is still all there.
        ->and(PaymentActivity::where('payment_id', $payment->id)->count())->toBe(2);
});

test('a refused request leaves no entry', function () {
    [$user, $invoice] = anInvoiceToPay('void');

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/payments", ['amount' => 100000, 'payment_date' => '2026-12-01'])
        ->assertSessionHasErrors('amount');

    expect(PaymentActivity::count())->toBe(0);
});

// --- Who did it ---

test('a change made with nobody signed in is attributed to the system', function () {
    [, $invoice] = anInvoiceToPay();

    $payment = aRecordedPayment($invoice);

    $entry = PaymentActivity::withoutGlobalScopes()->sole();

    expect($entry)
        ->user_id->toBeNull()
        ->user_name->toBeNull()
        ->payment_id->toBe($payment->id)
        ->organization_id->toBe($invoice->organization_id)
        ->and($entry->description())->toStartWith('System recorded a payment');
});

test('an entry still names the person once they have been removed', function () {
    [$owner, $invoice] = anInvoiceToPay();
    $editor = User::factory()->create(['name' => 'Arjun Mehta']);
    $invoice->organization->users()->attach($editor, ['role' => 'editor']);
    $editor->switchTeam($invoice->organization);

    $this->actingAs($editor);
    aRecordedPayment($invoice);

    $editor->teams()->detach();
    $editor->forceDelete();

    $entry = PaymentActivity::withoutGlobalScopes()->sole();

    expect($entry->user_id)->toBeNull()
        ->and($entry->user_name)->toBe('Arjun Mehta')
        ->and($entry->description())->toStartWith('Arjun Mehta recorded a payment');
});

// --- All or nothing ---

test('an entry that cannot be written takes the edit down with it', function () {
    [$user, $invoice] = anInvoiceToPay();
    $payment = aRecordedPayment($invoice);
    $this->actingAs($user);

    PaymentActivity::creating(fn () => throw new RuntimeException('The trail is unavailable.'));

    expect(fn () => app(PaymentService::class)->updatePayment($payment, [
        'amount' => 90000,
        'payment_date' => '2026-12-01',
    ]))->toThrow(RuntimeException::class, 'The trail is unavailable.');

    expect($payment->fresh()->amount)->toBe(40000)
        ->and($invoice->fresh()->amount_paid)->toBe(40000);
});

test('an edit that cannot be completed leaves no entry behind', function () {
    [$user, $invoice] = anInvoiceToPay();
    $payment = aRecordedPayment($invoice);
    $this->actingAs($user);

    // Fails once the entry is written, while the invoice is being recalculated.
    Invoice::updating(fn () => throw new RuntimeException('The invoice cannot be saved.'));

    expect(fn () => app(PaymentService::class)->updatePayment($payment, [
        'amount' => 90000,
        'payment_date' => '2026-12-01',
    ]))->toThrow(RuntimeException::class, 'The invoice cannot be saved.');

    expect($payment->fresh()->amount)->toBe(40000)
        ->and(PaymentActivity::where('event', 'edited')->count())->toBe(0)
        ->and(PaymentActivity::count())->toBe(1);
});

test('a deletion that cannot be completed leaves the payment and no entry', function () {
    [$user, $invoice] = anInvoiceToPay();
    $payment = aRecordedPayment($invoice);
    $this->actingAs($user);

    Invoice::updating(fn () => throw new RuntimeException('The invoice cannot be saved.'));

    expect(fn () => app(PaymentService::class)->deletePayment($payment))
        ->toThrow(RuntimeException::class);

    expect(Payment::count())->toBe(1)
        ->and(PaymentActivity::where('event', 'deleted')->count())->toBe(0);
});

test('a payment that cannot be recorded leaves no entry behind', function () {
    [$user, $invoice] = anInvoiceToPay();
    $this->actingAs($user);

    Invoice::updating(fn () => throw new RuntimeException('The invoice cannot be saved.'));

    expect(fn () => aRecordedPayment($invoice))->toThrow(RuntimeException::class);

    expect(Payment::count())->toBe(0)
        ->and(PaymentActivity::count())->toBe(0);
});

// --- What deleting the invoice does to the trail ---

test('moving an invoice to Trash keeps its trail, and restoring brings it back', function () {
    [$user, $invoice] = anInvoiceToPay();
    aRecordedPayment($invoice);

    $this->actingAs($user)->delete("/invoices/{$invoice->id}")->assertRedirect(route('invoices.index'));

    expect(PaymentActivity::count())->toBe(1);

    $this->actingAs($user)
        ->from(route('invoices.trash'))
        ->post("/invoices/{$invoice->id}/restore")
        ->assertRedirect(route('invoices.trash'));

    $this->actingAs($user)
        ->get("/invoices/{$invoice->id}")
        ->assertInertia(fn ($page) => $page->has('paymentActivity', 1));
});

test('deleting an invoice for good deletes its trail with it, and only its own', function () {
    [$user, $invoice] = anInvoiceToPay();
    $other = createInvoiceWithItems(['status' => 'sent'], null, $invoice->organization);
    aRecordedPayment($invoice);
    aRecordedPayment($other, ['reference' => 'TXN-OTHER']);

    $this->actingAs($user)->delete("/invoices/{$invoice->id}")->assertRedirect(route('invoices.index'));
    $this->actingAs($user)
        ->from(route('invoices.trash'))
        ->delete("/invoices/{$invoice->id}/force")
        ->assertRedirect(route('invoices.trash'));

    expect(Payment::count())->toBe(1)
        ->and(PaymentActivity::sole()->invoice_id)->toBe($other->id);
});

// --- What the invoice page shows ---

test('the invoice page carries the trail, newest first, as plain lines', function () {
    [$user, $invoice] = anInvoiceToPay();
    $this->actingAs($user);
    $payment = aRecordedPayment($invoice);

    $this->put("/invoices/{$invoice->id}/payments/{$payment->id}", [
        'amount' => 70000,
        'payment_date' => '2026-12-01',
        'payment_method' => 'bank_transfer',
        'reference' => 'TXN-2',
    ]);

    $this->get("/invoices/{$invoice->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('paymentActivity', 2)
            ->where('paymentActivity.0.event', 'edited')
            ->where('paymentActivity.0.actor_name', 'Priya Nair')
            ->where('paymentActivity.0.description', 'Priya Nair edited a payment: Amount ₹400.00 → ₹700.00, Reference TXN-1 → TXN-2')
            ->where('paymentActivity.1.event', 'recorded')
            ->where('paymentActivity.1.description', 'Priya Nair recorded a payment: Amount ₹400.00, Payment date 1 Dec 2026, Method Bank Transfer, Reference TXN-1')
            ->whereType('paymentActivity.0.created_at', 'string')
            ->whereType('paymentActivity.0.id', 'integer'));
});

test('the invoice page carries only the latest entries', function () {
    [$user, $invoice] = anInvoiceToPay();
    $payment = aRecordedPayment($invoice);
    PaymentActivity::factory()
        ->count(PaymentActivity::SHOWN + 5)
        ->for($invoice)
        ->state(['organization_id' => $invoice->organization_id, 'payment_id' => $payment->id])
        ->create();

    $this->actingAs($user)
        ->get("/invoices/{$invoice->id}")
        ->assertInertia(fn ($page) => $page->has('paymentActivity', PaymentActivity::SHOWN));
});

test('the trail of one invoice or organization is not on another\'s page', function () {
    [$user, $invoice] = anInvoiceToPay();
    $sibling = createInvoiceWithItems([], null, $invoice->organization);
    [, $foreign] = anInvoiceToPay();
    aRecordedPayment($sibling);
    aRecordedPayment($foreign);
    // A row that names this invoice but another organization is not shown on it.
    PaymentActivity::factory()->create([
        'invoice_id' => $invoice->id,
        'organization_id' => $foreign->organization_id,
    ]);

    $this->actingAs($user)
        ->get("/invoices/{$invoice->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('paymentActivity', 0));

    $this->actingAs($user)
        ->get("/invoices/{$sibling->id}")
        ->assertInertia(fn ($page) => $page->has('paymentActivity', 1));
});

test('a member who can only read sees the trail', function () {
    [$owner, $invoice] = anInvoiceToPay();
    aRecordedPayment($invoice);
    $viewer = User::factory()->create();
    $invoice->organization->users()->attach($viewer, ['role' => 'viewer']);
    $viewer->switchTeam($invoice->organization);

    $this->actingAs($viewer)
        ->get("/invoices/{$invoice->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('paymentActivity', 1));
});

test('a typed reference reaches the page as text, not markup', function () {
    [$user, $invoice] = anInvoiceToPay();
    aRecordedPayment($invoice, ['reference' => '<img src=x onerror=alert(1)>']);

    $this->actingAs($user)
        ->get("/invoices/{$invoice->id}")
        ->assertInertia(fn ($page) => $page->where(
            'paymentActivity.0.description',
            fn ($description) => str_contains((string) $description, 'Reference <img src=x onerror=alert(1)>'),
        ));
});

test('the invoice status still follows the payments after the trail was added', function () {
    [$user, $invoice] = anInvoiceToPay();
    $payment = aRecordedPayment($invoice, ['amount' => 100000]);

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::PAID);

    $this->actingAs($user)
        ->from(route('invoices.show', $invoice))
        ->delete("/invoices/{$invoice->id}/payments/{$payment->id}")
        ->assertRedirect(route('invoices.show', $invoice));

    expect($invoice->fresh())
        ->status->toBe(InvoiceStatus::SENT)
        ->amount_paid->toBe(0);
});
