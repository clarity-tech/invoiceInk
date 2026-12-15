<?php

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;

/*
 * The amount the bank credited for a payment on an invoice in another
 * currency. The fictional seller below keeps its books in INR and has billed
 * a customer USD 8,000.00 at an exchange rate of 82.50 on the issue date, so
 * the invoice is worth ₹6,60,000.00 at issue. The customer pays the whole of
 * it and the bank credits ₹6,64,400.00: a realised rate of 83.05 and an
 * exchange gain of ₹4,400.00.
 *
 * Every amount is in minor units, so USD 8,000.00 is 800000 and
 * ₹6,64,400.00 is 66440000.
 */

/**
 * A USD invoice for 8,000.00, raised at 82.50, in an organization whose own
 * currency is INR.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: User, 1: Invoice}
 */
function usdInvoiceForInrSeller(array $attributes = []): array
{
    $user = User::factory()->withPersonalTeam()->create();
    $org = createOrganizationWithLocation(['currency' => 'INR'], [], $user);
    $invoice = createInvoiceWithItems(array_merge([
        'status' => 'sent',
        'currency' => 'USD',
        'exchange_rate' => 82.5,
        'subtotal' => 800000,
        'tax' => 0,
        'total' => 800000,
    ], $attributes), null, $org);

    return [$user, $invoice];
}

/** The body of the payment dialog's request, with whatever the test overrides. */
function paymentBody(array $overrides = []): array
{
    return array_merge([
        'amount' => 800000,
        'payment_date' => '2026-12-05',
    ], $overrides);
}

describe('recording what the bank credited', function () {
    test('is stored beside the payment, and the rate and gain come from it', function () {
        [$user, $invoice] = usdInvoiceForInrSeller();

        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody(['received_amount' => 66440000]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $payment = Payment::sole();

        expect($payment->amount)->toBe(800000)
            ->and($payment->received_amount)->toBe(66440000)
            ->and($payment->realisedRate())->toBe('83.050000')
            ->and($payment->valueAtIssueRate())->toBe(66000000)
            ->and($payment->exchangeDifference())->toBe(440000)
            ->and($payment->cashValueInOrganizationCurrency())->toBe(66440000);
    });

    test('never changes what the invoice says is paid', function () {
        [$user, $invoice] = usdInvoiceForInrSeller();

        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody(['received_amount' => 66440000]));

        // Settled in USD, whatever the bank turned it into.
        expect($invoice->fresh())
            ->amount_paid->toBe(800000)
            ->status->toBe(InvoiceStatus::PAID);
    });

    test('is the same whether the bank paid more or less than the issue-date value', function () {
        [$user, $invoice] = usdInvoiceForInrSeller();

        // ₹6,58,800.00 for USD 8,000.00: a rate of 82.35 against 82.50.
        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody(['received_amount' => 65880000]));

        expect(Payment::sole())
            ->realisedRate()->toBe('82.350000')
            ->exchangeDifference()->toBe(-120000);
    });

    test('is kept per payment when an invoice is paid in parts', function () {
        [$user, $invoice] = usdInvoiceForInrSeller();

        // USD 3,000.00 -> ₹2,49,300.00 (83.10), then USD 5,000.00 -> ₹4,15,000.00 (83.00).
        $this->actingAs($user)->post("/invoices/{$invoice->id}/payments", paymentBody([
            'amount' => 300000, 'received_amount' => 24930000, 'payment_date' => '2026-12-01',
        ]));
        $this->actingAs($user)->post("/invoices/{$invoice->id}/payments", paymentBody([
            'amount' => 500000, 'received_amount' => 41500000, 'payment_date' => '2026-12-05',
        ]));

        $invoice = $invoice->fresh(['organization', 'payments']);
        $valuation = $invoice->paymentValuation();

        expect($invoice->payments->pluck('received_amount')->sort()->values()->all())->toBe([24930000, 41500000])
            ->and($invoice->payments->sortBy('amount')->map->realisedRate()->values()->all())->toBe(['83.100000', '83.000000'])
            ->and($valuation->received)->toBe(66430000)
            ->and($valuation->atIssueRate)->toBe(66000000)
            ->and($valuation->difference())->toBe(430000)
            ->and($valuation->recordedCount)->toBe(2)
            ->and($valuation->unrecordedCount)->toBe(0)
            ->and($invoice->status)->toBe(InvoiceStatus::PAID);
    });

    test('is optional: blank, null and absent all leave it unrecorded', function (array $body) {
        [$user, $invoice] = usdInvoiceForInrSeller();

        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody($body))
            ->assertSessionHasNoErrors();

        expect(Payment::sole())
            ->received_amount->toBeNull()
            ->hasReceivedAmount()->toBeFalse()
            ->realisedRate()->toBeNull()
            ->exchangeDifference()->toBeNull()
            // Valued at the invoice's own rate, as every payment was before.
            ->cashValueInOrganizationCurrency()->toBe(66000000);
    })->with([
        'absent' => [[]],
        'null' => [['received_amount' => null]],
        // The framework turns an empty string into null before validating.
        'empty string' => [['received_amount' => '']],
    ]);

    test('is accepted on the same payment as TDS, and the TDS is not part of it', function () {
        [$user, $invoice] = usdInvoiceForInrSeller();

        // USD 7,840.00 paid and USD 160.00 withheld; the bank credited ₹6,50,000.00 for the cash.
        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody([
                'amount' => 784000,
                'tds_amount' => 16000,
                'tds_section' => '194J',
                'received_amount' => 65000000,
            ]))
            ->assertSessionHasNoErrors();

        $payment = Payment::sole();

        expect($payment->received_amount)->toBe(65000000)
            ->and($payment->realisedRate())->toBe('82.908163')
            // Cash and TDS together settle the invoice, as before.
            ->and($invoice->fresh()->status)->toBe(InvoiceStatus::PAID)
            // The cash is what the bank credited; the TDS is valued at the invoice's rate.
            ->and($payment->cashValueInOrganizationCurrency())->toBe(65000000)
            ->and($payment->valueInOrganizationCurrency())->toBe(65000000 + 1320000)
            // The gain is on the cash alone: 784000 at 82.50 is ₹6,46,800.00.
            ->and($payment->exchangeDifference())->toBe(65000000 - 64680000);
    });

    test('is refused for a payment of TDS alone, which has no cash to credit', function () {
        [$user, $invoice] = usdInvoiceForInrSeller();

        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody([
                'amount' => 0,
                'tds_amount' => 16000,
                'received_amount' => 1000000,
            ]))
            ->assertSessionHasErrors(['received_amount' => 'Enter the amount paid before the amount received in INR. A payment of TDS alone has none.']);

        expect(Payment::count())->toBe(0);
    });

    test('lets a payment of TDS alone through when it leaves the amount blank, as the dialog does', function () {
        [$user, $invoice] = usdInvoiceForInrSeller();

        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody([
                'amount' => 0,
                'tds_amount' => 16000,
                'received_amount' => null,
            ]))
            ->assertSessionHasNoErrors();

        expect(Payment::sole())->received_amount->toBeNull();
    });
});

describe('validation', function () {
    test('wants a whole number of minor units more than zero', function (mixed $value, string $message) {
        [$user, $invoice] = usdInvoiceForInrSeller();

        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody(['received_amount' => $value]))
            ->assertSessionHasErrors(['received_amount' => $message]);

        expect(Payment::count())->toBe(0)
            ->and($invoice->fresh()->amount_paid)->toBe(0);
    })->with([
        'zero' => [0, 'The amount received in INR must be more than zero. Leave it blank if you do not know it.'],
        'negative' => [-100, 'The amount received in INR must be more than zero. Leave it blank if you do not know it.'],
        'one past the limit' => [Payment::MAX_RECEIVED_AMOUNT + 1, 'The amount received in INR is too large.'],
        'a decimal' => ['664400.50', 'The received amount field must be an integer.'],
        'not a number' => ['six lakh', 'The received amount field must be an integer.'],
        // What a person might paste from a spreadsheet; `integer` takes only plain digits.
        'scientific notation' => ['6.644e7', 'The received amount field must be an integer.'],
        'grouped digits' => ['6,64,40,000', 'The received amount field must be an integer.'],
    ]);

    test('takes whole numbers sent as text, the way a form post sends them, and stores an integer', function (mixed $amount, mixed $received) {
        [$user, $invoice] = usdInvoiceForInrSeller();

        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody(['amount' => $amount, 'received_amount' => $received]))
            ->assertSessionHasNoErrors();

        expect(Payment::sole())
            ->amount->toBe(800000)
            ->received_amount->toBe(66440000)
            ->and($invoice->fresh()->status)->toBe(InvoiceStatus::PAID);
    })->with([
        'digits' => ['800000', '66440000'],
        'padded with spaces' => [' 800000', ' 66440000 '],
        'a JSON number with a zero fraction' => [800000.0, 66440000.0],
    ]);

    test('takes exactly the limit', function () {
        [$user, $invoice] = usdInvoiceForInrSeller();

        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody(['received_amount' => Payment::MAX_RECEIVED_AMOUNT]))
            ->assertSessionHasNoErrors();

        // The realised rate is still worked out, in integers, at the limit.
        expect(Payment::sole()->received_amount)->toBe(9_000_000_000_000)
            ->and(Payment::sole()->realisedRate())->toBe('11250000.000000');
    });

    test('is refused on an invoice in the organization\'s own currency', function () {
        $user = User::factory()->withPersonalTeam()->create();
        $org = createOrganizationWithLocation(['currency' => 'INR'], [], $user);
        $invoice = createInvoiceWithItems(['status' => 'sent', 'currency' => 'INR', 'total' => 800000], null, $org);

        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody(['received_amount' => 800000]))
            ->assertSessionHasErrors(['received_amount' => 'The amount received only applies to an invoice in a currency other than your organization\'s own.']);

        expect(Payment::count())->toBe(0)
            ->and($invoice->fresh()->amount_paid)->toBe(0);
    });

    test('behaves exactly as before on an invoice in the organization\'s own currency', function () {
        $user = User::factory()->withPersonalTeam()->create();
        $org = createOrganizationWithLocation(['currency' => 'INR'], [], $user);
        $invoice = createInvoiceWithItems(['status' => 'sent', 'currency' => 'INR', 'total' => 800000], null, $org);

        // What the dialog sends for an invoice it offers no field on.
        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody(['received_amount' => null]))
            ->assertSessionHasNoErrors();

        expect(Payment::sole())->received_amount->toBeNull()
            ->and($invoice->fresh()->status)->toBe(InvoiceStatus::PAID);
    });

    test('does not let a rejected amount received record the rest of the payment', function () {
        [$user, $invoice] = usdInvoiceForInrSeller();

        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody(['received_amount' => 0]));

        expect(Payment::count())->toBe(0)
            ->and($invoice->fresh()->status)->toBe(InvoiceStatus::SENT);
    });
});

describe('the service', function () {
    test('holds the same rules for a caller other than the controller', function () {
        [, $invoice] = usdInvoiceForInrSeller();
        $service = app(PaymentService::class);

        expect(fn () => $service->recordPayment($invoice, ['amount' => 800000, 'received_amount' => 0, 'payment_date' => '2026-12-05']))
            ->toThrow(InvalidArgumentException::class, 'must be more than zero')
            ->and(fn () => $service->recordPayment($invoice, ['amount' => 0, 'tds_amount' => 100, 'received_amount' => 5, 'payment_date' => '2026-12-05']))
            ->toThrow(InvalidArgumentException::class, 'TDS alone')
            ->and(Payment::count())->toBe(0);

        $payment = $service->recordPayment($invoice, ['amount' => 800000, 'received_amount' => 66440000, 'payment_date' => '2026-12-05']);

        expect($payment->received_amount)->toBe(66440000);
    });

    test('refuses it on an invoice in the organization\'s own currency', function () {
        $user = User::factory()->withPersonalTeam()->create();
        $org = createOrganizationWithLocation(['currency' => 'INR'], [], $user);
        $invoice = createInvoiceWithItems(['status' => 'sent', 'currency' => 'INR', 'total' => 800000], null, $org);

        expect(fn () => app(PaymentService::class)->recordPayment($invoice, ['amount' => 800000, 'received_amount' => 800000, 'payment_date' => '2026-12-05']))
            ->toThrow(InvalidArgumentException::class, 'other than your organization');
    });
});

describe('who can record it', function () {
    test('is refused for another organization\'s invoice, and nothing is stored', function () {
        [, $invoice] = usdInvoiceForInrSeller();

        $stranger = User::factory()->withPersonalTeam()->create();
        createOrganizationWithLocation(['currency' => 'INR'], [], $stranger);

        $this->actingAs($stranger)
            ->post("/invoices/{$invoice->id}/payments", paymentBody(['received_amount' => 66440000]))
            ->assertNotFound();

        expect(Payment::count())->toBe(0)
            ->and($invoice->fresh()->amount_paid)->toBe(0);
    });

    test('needs the same permission as any payment', function () {
        [$owner, $invoice] = usdInvoiceForInrSeller();

        $this->actingAs(viewerOf($owner->currentTeam))
            ->post("/invoices/{$invoice->id}/payments", paymentBody(['received_amount' => 66440000]))
            ->assertForbidden();

        expect(Payment::count())->toBe(0);
    });

    test('is not open to a guest', function () {
        [, $invoice] = usdInvoiceForInrSeller();

        $this->post("/invoices/{$invoice->id}/payments", paymentBody(['received_amount' => 66440000]))
            ->assertRedirect('/login');

        expect(Payment::count())->toBe(0);
    });
});

describe('what the pages are given', function () {
    test('the detail and edit pages carry it on each payment, with the rate and the organization\'s currency', function () {
        [$user, $invoice] = usdInvoiceForInrSeller();
        Payment::factory()->forInvoice($invoice)->received(66440000)->create(['amount' => 800000, 'tds_amount' => 0]);

        foreach (["/invoices/{$invoice->id}", "/invoices/{$invoice->id}/edit"] as $url) {
            $this->actingAs($user)
                ->get($url)
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->where('invoice.payments.0.received_amount', 66440000)
                    ->where('invoice.exchange_rate', '82.500000')
                    ->where('invoice.currency', 'USD')
                    ->where('invoice.organization.currency', 'INR'));
        }
    });

    test('a payment recorded before the column existed arrives as null', function () {
        [$user, $invoice] = usdInvoiceForInrSeller();
        Payment::factory()->forInvoice($invoice)->create(['amount' => 800000, 'tds_amount' => 0]);

        $this->actingAs($user)
            ->get("/invoices/{$invoice->id}")
            ->assertInertia(fn ($page) => $page->where('invoice.payments.0.received_amount', null));
    });

    test('deleting a payment takes its amount received with it', function () {
        [$user, $invoice] = usdInvoiceForInrSeller();

        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody(['amount' => 300000, 'received_amount' => 24930000]));
        $this->actingAs($user)
            ->post("/invoices/{$invoice->id}/payments", paymentBody(['amount' => 500000, 'received_amount' => 41500000]));

        $this->actingAs($user)
            ->delete("/invoices/{$invoice->id}/payments/".Payment::where('amount', 300000)->value('id'))
            ->assertRedirect();

        $valuation = $invoice->fresh(['organization', 'payments'])->paymentValuation();

        expect($valuation->received)->toBe(41500000)
            ->and($valuation->recordedCount)->toBe(1)
            ->and($invoice->fresh()->amount_paid)->toBe(500000);
    });
});
