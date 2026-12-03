<?php

use App\Enums\InvoiceStatus;
use App\Models\Invoice;

/**
 * isOverdue() / daysOverdue() mirror scopeOverdue(), which the dashboard uses
 * as a query. The list needs the same answer per row, so the rule exists in
 * both forms and these pin them to the same behaviour.
 */
it('is overdue once the due date has passed and money is still owed', function () {
    $invoice = new Invoice([
        'status' => InvoiceStatus::SENT,
        'due_at' => now()->subDays(3),
    ]);

    expect($invoice->isOverdue())->toBeTrue()
        ->and($invoice->daysOverdue())->toBe(3);
});

it('is not overdue before the due date', function () {
    $invoice = new Invoice([
        'status' => InvoiceStatus::SENT,
        'due_at' => now()->addDay(),
    ]);

    expect($invoice->isOverdue())->toBeFalse()
        ->and($invoice->daysOverdue())->toBeNull();
});

it('is never overdue once paid, however old', function () {
    $invoice = new Invoice([
        'status' => InvoiceStatus::PAID,
        'due_at' => now()->subYear(),
    ]);

    expect($invoice->isOverdue())->toBeFalse()
        ->and($invoice->daysOverdue())->toBeNull();
});

it('is never overdue once void', function () {
    $invoice = new Invoice([
        'status' => InvoiceStatus::VOID,
        'due_at' => now()->subYear(),
    ]);

    expect($invoice->isOverdue())->toBeFalse();
});

it('is not overdue without a due date', function () {
    $invoice = new Invoice([
        'status' => InvoiceStatus::SENT,
        'due_at' => null,
    ]);

    expect($invoice->isOverdue())->toBeFalse()
        ->and($invoice->daysOverdue())->toBeNull();
});

it('counts whole days, so the hour of day does not change the answer', function () {
    // Due late yesterday, read early today: still exactly one day late.
    $this->travelTo(now()->startOfDay()->addHours(2));

    $invoice = new Invoice([
        'status' => InvoiceStatus::SENT,
        'due_at' => now()->subDay()->endOfDay(),
    ]);

    expect($invoice->daysOverdue())->toBe(1);
});

it('still counts a partially paid document as overdue', function () {
    $invoice = new Invoice([
        'status' => InvoiceStatus::PARTIALLY_PAID,
        'due_at' => now()->subDays(10),
    ]);

    expect($invoice->isOverdue())->toBeTrue()
        ->and($invoice->daysOverdue())->toBe(10);
});

/*
 * `due_at` holds midnight UTC of the due date. Compared with the current
 * instant, that made a document overdue from 00:00 UTC -- 05:30 in India -- on
 * the day it fell due. 02:00 UTC is inside that window.
 */
it('is due today, not overdue, on its due date', function (string $now) {
    $this->travelTo($now);

    $invoice = new Invoice([
        'status' => InvoiceStatus::SENT,
        'due_at' => '2026-12-04',
    ]);

    expect($invoice->isOverdue())->toBeFalse()
        ->and($invoice->daysOverdue())->toBeNull()
        ->and($invoice->isDueToday())->toBeTrue();
})->with([
    'the first second of the day' => '2026-12-04 00:00:00',
    'before 05:30 in India' => '2026-12-04 02:00:00',
    'the last second of the day' => '2026-12-04 23:59:59',
]);

it('is overdue by one day from the start of the day after', function (string $now) {
    $this->travelTo($now);

    $invoice = new Invoice([
        'status' => InvoiceStatus::SENT,
        'due_at' => '2026-12-04',
    ]);

    expect($invoice->isOverdue())->toBeTrue()
        ->and($invoice->daysOverdue())->toBe(1)
        ->and($invoice->isDueToday())->toBeFalse();
})->with([
    'just after midnight' => '2026-12-05 00:00:01',
    'before 05:30 in India' => '2026-12-05 02:00:00',
    'late in the day' => '2026-12-05 23:00:00',
]);

it('is neither due today nor overdue before the due date', function () {
    $this->travelTo('2026-12-03 23:59:59');

    $invoice = new Invoice([
        'status' => InvoiceStatus::SENT,
        'due_at' => '2026-12-04',
    ]);

    expect($invoice->isOverdue())->toBeFalse()
        ->and($invoice->isDueToday())->toBeFalse();
});

it('is never due today once paid or void', function (InvoiceStatus $status) {
    $this->travelTo('2026-12-04 02:00:00');

    $invoice = new Invoice([
        'status' => $status,
        'due_at' => '2026-12-04',
    ]);

    expect($invoice->isDueToday())->toBeFalse()
        ->and($invoice->isOverdue())->toBeFalse();
})->with([InvoiceStatus::PAID, InvoiceStatus::VOID]);
