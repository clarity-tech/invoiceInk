<?php

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Organization;
use App\Support\UpiQr;

/*
 * The "scan to pay" code on a rupee invoice. The UPI ID is a made-up one on a
 * handle no bank has, so nothing here can be paid.
 */

function upiOrganization(array $bank = []): Organization
{
    return createOrganizationWithLocation([
        'currency' => 'INR',
        'bank_details' => [
            'account_name' => 'Example Studio & Co',
            'bank_name' => 'Example Bank',
            'upi_id' => 'examplestudio@notabank',
            ...$bank,
        ],
    ]);
}

function upiInvoice(Organization $organization, array $attributes = []): Invoice
{
    return createInvoiceWithItems([
        'type' => 'invoice',
        'status' => InvoiceStatus::SENT,
        'currency' => 'INR',
        'invoice_number' => 'INV-26001',
        'subtotal' => 1000000,
        'tax' => 180000,
        'total' => 1180000,
        ...$attributes,
    ], [], $organization);
}

/** @return array<string, string> */
function upiParameters(string $link): array
{
    parse_str((string) parse_url($link, PHP_URL_QUERY), $parameters);

    return $parameters;
}

it('asks for the balance due, naming the payee and the invoice', function () {
    $organization = upiOrganization();
    // TDS is already off the total; a part payment comes off the balance.
    $invoice = upiInvoice($organization, ['total' => 1080000, 'tds_amount' => 100000, 'status' => InvoiceStatus::PARTIALLY_PAID]);
    $invoice->forceFill(['amount_paid' => 80050])->save();

    $link = UpiQr::for($invoice, $organization)->link();

    expect($link)->toStartWith('upi://pay?pa=examplestudio@notabank&pn=Example%20Studio%20%26%20Co&')
        ->and(upiParameters($link))->toBe([
            'pa' => 'examplestudio@notabank',
            'pn' => 'Example Studio & Co',
            'am' => '9999.50',
            'cu' => 'INR',
            'tn' => 'Invoice INV-26001',
        ]);
});

it('falls back to the organization\'s name for the payee', function () {
    $organization = upiOrganization(['account_name' => '']);
    $organization->update(['company_name' => 'Example Studio Pvt Ltd']);

    expect(upiParameters(UpiQr::for(upiInvoice($organization), $organization)->link())['pn'])
        ->toBe('Example Studio Pvt Ltd');
});

it('draws the link as an SVG', function () {
    $organization = upiOrganization();
    $image = UpiQr::for(upiInvoice($organization), $organization)->image();

    expect($image)->toStartWith('data:image/svg+xml;base64,')
        ->and(base64_decode(substr($image, 26)))->toContain('<svg');
});

it('is left off where there is nothing to pay by UPI', function (array $bank, array $attributes, int $paid) {
    $organization = upiOrganization($bank);
    $invoice = upiInvoice($organization, $attributes);
    $invoice->forceFill(['amount_paid' => $paid])->save();

    expect(UpiQr::for($invoice, $organization))->toBeNull();
})->with([
    'no UPI ID' => [['upi_id' => ''], [], 0],
    'an estimate' => [[], ['type' => 'estimate'], 0],
    'another currency' => [[], ['currency' => 'USD'], 0],
    'a void invoice' => [[], ['status' => InvoiceStatus::VOID], 0],
    'marked paid' => [[], ['status' => InvoiceStatus::PAID], 0],
    'nothing left' => [[], [], 1180000],
]);

it('shows the code on the public invoice, with no link to tap', function () {
    $organization = upiOrganization();

    $this->get(upiInvoice($organization)->shareUrl())
        ->assertOk()
        ->assertSee('Scan to pay with UPI')
        ->assertSee('examplestudio@notabank')
        ->assertSee('src="data:image/svg+xml;base64,', false)
        ->assertDontSee('href="upi:', false);
});

it('shows no code on an estimate', function () {
    $organization = upiOrganization();

    $this->get(upiInvoice($organization, ['type' => 'estimate'])->shareUrl())
        ->assertOk()
        ->assertDontSee('Scan to pay with UPI')
        ->assertDontSee('examplestudio@notabank');
});

describe('saving the UPI ID', function () {
    beforeEach(function () {
        $this->organization = createOrganizationWithLocation(['currency' => 'INR']);
        $this->actingAs($this->organization->owner);
        $this->save = fn (array $data) => $this->put(route('organizations.update-bank-details', $this->organization), $data);
    });

    it('keeps it with the bank details', function () {
        ($this->save)(['bank_name' => 'Example Bank', 'bank_upi_id' => 'examplestudio@notabank'])
            ->assertSessionHasNoErrors();

        expect($this->organization->refresh()->bank_details->upiId)->toBe('examplestudio@notabank');
    });

    it('refuses what is not a UPI ID', function (string $upiId) {
        ($this->save)(['bank_name' => 'Example Bank', 'bank_upi_id' => $upiId])
            ->assertSessionHasErrors('bank_upi_id');
    })->with(['examplestudio', '@notabank', 'example studio@notabank', 'a@b@notabank', 'examplestudio@notabank&am=1']);

    it('asks for the bank name too, rather than dropping the ID', function () {
        ($this->save)(['bank_upi_id' => 'examplestudio@notabank'])
            ->assertSessionHasErrors('bank_name');
    });
});
