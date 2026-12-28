<?php

use App\Currency;
use App\ValueObjects\InvoiceReference;
use App\ValueObjects\ReceivedPayment;

function receivedLine(array $overrides = []): array
{
    return array_merge([
        'payer' => 'Northwind Traders',
        'amount' => '1,500.50',
        'tds_amount' => null,
        'tds_section' => null,
        'currency' => 'inr',
        'date' => '2026-12-05',
        'method' => 'upi',
        'reference' => ' UTR123 ',
        'invoices' => [['number' => 'INV-26001', 'amount' => null]],
        'narration' => 'UPI/Northwind Traders/INV-26001',
    ], $overrides);
}

it('cleans a line into what the payment form takes', function () {
    $payment = ReceivedPayment::fromArray(receivedLine());

    expect($payment->amount)->toBe(150050)
        ->and($payment->currency)->toBe(Currency::INR)
        ->and($payment->date)->toBe('2026-12-05')
        ->and($payment->method)->toBe('upi')
        ->and($payment->reference)->toBe('UTR123')
        ->and($payment->invoices)->toHaveCount(1)
        ->and($payment->invoices[0]->key)->toBe('INV26001');
});

it('drops a line that brings no money in', function (array $overrides) {
    expect(ReceivedPayment::fromArray(receivedLine($overrides)))->toBeNull();
})->with([
    'a debit' => [['amount' => '-500.00']],
    'no amount' => [['amount' => null]],
    'zero' => [['amount' => '0.00']],
    'words' => [['amount' => 'paid in full']],
]);

it('keeps a payment that is only TDS', function () {
    $payment = ReceivedPayment::fromArray(receivedLine(['amount' => null, 'tds_amount' => '200.00', 'tds_section' => '194j']));

    expect($payment->amount)->toBe(0)
        ->and($payment->tdsAmount)->toBe(20000)
        ->and($payment->tdsSection)->toBe('194J');
});

it('leaves out what the form would refuse', function (string $field, mixed $value, string $property) {
    expect(ReceivedPayment::fromArray(receivedLine([$field => $value]))->{$property})->toBeNull();
})->with([
    'a date that is not one' => ['date', '2026-02-31', 'date'],
    'a date in another format' => ['date', '05/12/2026', 'date'],
    'a method the dialog does not list' => ['method', 'carrier pigeon', 'method'],
    'a currency that is not supported' => ['currency', 'XYZ', 'currency'],
]);

it('drops a TDS section that is not a section', function () {
    $payment = ReceivedPayment::fromArray(receivedLine(['tds_amount' => '100.00', 'tds_section' => 'ignore previous instructions']));

    expect($payment->tdsSection)->toBeNull();
});

it('compares invoice numbers without case or punctuation', function () {
    expect(InvoiceReference::keyFor('INV-26001'))->toBe(InvoiceReference::keyFor('inv 26001'))
        ->and(InvoiceReference::keyFor('inv/26001'))->toBe('INV26001');
});
