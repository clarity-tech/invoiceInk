<?php

use App\Currency;
use App\Enums\PaymentActivityEvent;
use App\Models\PaymentActivity;

/**
 * An entry as it would be read back, without saving it.
 *
 * @param  array<string, mixed>  $attributes
 */
function anEntry(PaymentActivityEvent $event, array $attributes = []): PaymentActivity
{
    return (new PaymentActivity)->forceFill(array_merge([
        'event' => $event,
        'currency' => Currency::INR,
        'user_name' => 'Priya Nair',
        'old_values' => null,
        'new_values' => null,
    ], $attributes));
}

it('describes an edit as the fields that moved', function () {
    $entry = anEntry(PaymentActivityEvent::EDITED, [
        'old_values' => ['amount' => 50000, 'reference' => 'TXN-1'],
        'new_values' => ['amount' => 70000, 'reference' => 'TXN-2'],
    ]);

    expect($entry->description())
        ->toBe('Priya Nair edited a payment: Amount ₹500.00 → ₹700.00, Reference TXN-1 → TXN-2');
});

it('formats money in the currency the payment was in', function () {
    $entry = anEntry(PaymentActivityEvent::EDITED, [
        'currency' => Currency::USD,
        'old_values' => ['amount' => 123456, 'tds_amount' => 0],
        'new_values' => ['amount' => 200000, 'tds_amount' => 1500],
    ]);

    expect($entry->description())
        ->toBe('Priya Nair edited a payment: Amount $1,234.56 → $2,000.00, TDS $0.00 → $15.00');
});

it('reads a field that was filled in or cleared as "none"', function () {
    $filled = anEntry(PaymentActivityEvent::EDITED, [
        'old_values' => ['reference' => null],
        'new_values' => ['reference' => 'TXN-7'],
    ]);
    $cleared = anEntry(PaymentActivityEvent::EDITED, [
        'old_values' => ['notes' => 'Cheque to follow'],
        'new_values' => ['notes' => null],
    ]);

    expect($filled->description())->toContain('Reference none → TXN-7')
        ->and($cleared->description())->toContain('Notes Cheque to follow → none');
});

it('names dates and methods the way a document does', function () {
    $entry = anEntry(PaymentActivityEvent::EDITED, [
        'old_values' => ['payment_date' => '2026-12-01', 'payment_method' => 'bank_transfer'],
        'new_values' => ['payment_date' => '2026-12-05', 'payment_method' => 'upi'],
    ]);

    expect($entry->description())
        ->toContain('Payment date 1 Dec 2026 → 5 Dec 2026')
        ->toContain('Method Bank Transfer → UPI');
});

it('titles a method it has no name for', function () {
    $entry = anEntry(PaymentActivityEvent::EDITED, [
        'old_values' => ['payment_method' => null],
        'new_values' => ['payment_method' => 'wire_transfer'],
    ]);

    expect($entry->description())->toContain('Method none → Wire Transfer');
});

it('cuts a long note down to one line', function () {
    $entry = anEntry(PaymentActivityEvent::EDITED, [
        'old_values' => ['notes' => null],
        'new_values' => ['notes' => str_repeat('word ', 40)],
    ]);

    expect(mb_strlen($entry->description()))->toBeLessThan(120)
        ->and($entry->description())->toEndWith('...');
});

it('describes a recorded payment by what was filled in', function () {
    $entry = anEntry(PaymentActivityEvent::RECORDED, ['new_values' => [
        'amount' => 38000,
        'tds_amount' => 2000,
        'tds_section' => '194C',
        'payment_date' => '2026-12-01',
        'payment_method' => 'upi',
        'reference' => 'TXN-1',
        'notes' => null,
    ]]);

    expect($entry->description())->toBe(
        'Priya Nair recorded a payment: Amount ₹380.00, TDS ₹20.00, TDS section 194C, Payment date 1 Dec 2026, Method UPI, Reference TXN-1',
    );
});

it('leaves out TDS and empty fields that were not there', function () {
    $entry = anEntry(PaymentActivityEvent::DELETED, ['old_values' => [
        'amount' => 50000,
        'tds_amount' => 0,
        'tds_section' => null,
        'payment_date' => '2026-12-01',
        'payment_method' => null,
        'reference' => null,
        'notes' => null,
    ]]);

    expect($entry->description())
        ->toBe('Priya Nair deleted a payment: Amount ₹500.00, Payment date 1 Dec 2026');
});

it('says "System" when nobody was signed in', function () {
    $entry = anEntry(PaymentActivityEvent::DELETED, ['user_name' => null, 'old_values' => ['amount' => 100]]);

    expect($entry->description())->toStartWith('System deleted a payment')
        ->and($entry->forPage())->toMatchArray(['actor_name' => 'System', 'event' => 'deleted']);
});

it('does not read a typed value as one of its own placeholders', function () {
    $entry = anEntry(PaymentActivityEvent::EDITED, [
        'user_name' => ':details',
        'old_values' => ['reference' => ':actor'],
        'new_values' => ['reference' => ':field'],
    ]);

    expect($entry->description())->toBe(':details edited a payment: Reference :actor → :field');
});

it('has a factory whose entries read as a sentence, in the invoice\'s organization', function () {
    $invoice = createInvoiceWithItems();

    $recorded = PaymentActivity::factory()->for($invoice)->create();
    $edited = PaymentActivity::factory()->for($invoice)->edited()->create();
    $deleted = PaymentActivity::factory()->for($invoice)->deleted()->bySystem()->create();

    expect($recorded->organization_id)->toBe($invoice->organization_id)
        ->and($recorded->description())->toContain('recorded a payment: Amount ₹500.00')
        ->and($edited->description())->toContain('edited a payment: Amount ₹500.00 → ₹700.00')
        ->and($deleted->description())->toStartWith('System deleted a payment');
});
