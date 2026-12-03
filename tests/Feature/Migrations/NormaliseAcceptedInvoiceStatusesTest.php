<?php

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use Illuminate\Support\Carbon;

/*
 * RefreshDatabase has already run the migration against an empty table, so
 * each test writes the old data first and then runs it again by hand.
 */

beforeEach(function () {
    $this->organization = createOrganizationWithLocation();
    $this->customer = createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $this->organization);
});

function normaliseAcceptedInvoices(string $direction = 'up'): void
{
    $migration = require database_path('migrations/2026_12_04_120000_normalise_accepted_invoice_statuses.php');

    $migration->{$direction}();
}

function legacyDocument(object $test, array $attributes): Invoice
{
    return createInvoiceWithItems(array_merge([
        'subtotal' => 100000,
        'tax' => 0,
        'total' => 100000,
    ], $attributes), null, $test->organization, $test->customer);
}

it('gives an accepted invoice the status its payments add up to', function (int $amountPaid, InvoiceStatus $expected) {
    $invoice = legacyDocument($this, ['status' => 'accepted', 'amount_paid' => $amountPaid]);

    normaliseAcceptedInvoices();

    expect($invoice->fresh()->status)->toBe($expected);
})->with([
    'nothing paid' => [0, InvoiceStatus::SENT],
    'part paid' => [40000, InvoiceStatus::PARTIALLY_PAID],
    'paid in full' => [100000, InvoiceStatus::PAID],
    'overpaid' => [120000, InvoiceStatus::PAID],
]);

it('leaves accepted estimates alone', function () {
    $estimate = legacyDocument($this, ['type' => 'estimate', 'status' => 'accepted']);

    normaliseAcceptedInvoices();

    expect($estimate->fresh()->status)->toBe(InvoiceStatus::ACCEPTED);
});

it('leaves invoices in any other status alone', function (string $status, int $amountPaid) {
    $invoice = legacyDocument($this, ['status' => $status, 'amount_paid' => $amountPaid]);

    normaliseAcceptedInvoices();

    expect($invoice->fresh()->status->value)->toBe($status);
})->with([
    'draft' => ['draft', 0],
    'sent' => ['sent', 0],
    'partially paid' => ['partially_paid', 40000],
    'paid' => ['paid', 100000],
    // Void keeps its status whatever was paid, as recalculation does.
    'void with payments' => ['void', 100000],
]);

it('fixes soft-deleted invoices too, so restoring one does not bring Accepted back', function () {
    $invoice = legacyDocument($this, ['status' => 'accepted']);
    $invoice->delete();

    normaliseAcceptedInvoices();

    expect(Invoice::withTrashed()->find($invoice->id)->status)->toBe(InvoiceStatus::SENT);
});

it('changes nothing when run a second time', function () {
    $sent = legacyDocument($this, ['status' => 'accepted']);
    $paid = legacyDocument($this, ['status' => 'accepted', 'amount_paid' => 100000]);

    normaliseAcceptedInvoices();
    normaliseAcceptedInvoices();

    expect($sent->fresh()->status)->toBe(InvoiceStatus::SENT)
        ->and($paid->fresh()->status)->toBe(InvoiceStatus::PAID);
});

it('does not touch updated_at, since no one edited the invoice', function () {
    $invoice = legacyDocument($this, ['status' => 'accepted']);
    $invoice->forceFill(['updated_at' => Carbon::parse('2026-06-01 10:00:00')])->saveQuietly();

    normaliseAcceptedInvoices();

    expect($invoice->fresh()->updated_at->toDateTimeString())->toBe('2026-06-01 10:00:00');
});

it('does not restore Accepted when rolled back', function () {
    $invoice = legacyDocument($this, ['status' => 'accepted']);

    normaliseAcceptedInvoices();
    normaliseAcceptedInvoices('down');

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::SENT);
});
