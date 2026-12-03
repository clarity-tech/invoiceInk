<?php

use App\Contracts\Services\PdfServiceInterface;

/**
 * The list's PDF button is followed by a signed-in browser, so it has to lead
 * to the signed-in download. It once pointed at the public PDF route, which
 * takes only a signed share link, and every click answered "Invalid
 * signature". Each link is fetched with the page's own session, the way a
 * click would follow it.
 */
it('downloads the PDF of each listed invoice and estimate', function () {
    $this->mock(PdfServiceInterface::class, function ($mock) {
        $mock->shouldReceive('downloadInvoicePdf')
            ->andReturn(response('%PDF-1.7 invoice', 200, ['Content-Type' => 'application/pdf']));
        $mock->shouldReceive('downloadEstimatePdf')
            ->andReturn(response('%PDF-1.7 estimate', 200, ['Content-Type' => 'application/pdf']));
    });

    $organization = createOrganizationWithLocation();
    $customer = createCustomerWithLocation([], [], $organization);
    createInvoiceWithItems(['invoice_number' => 'INV-26001'], null, $organization, $customer);
    createInvoiceWithItems(['type' => 'estimate', 'invoice_number' => 'EST-26001'], null, $organization, $customer);

    $this->actingAs($organization->owner);

    visit('/invoices')
        ->assertSee('INV-26001')
        ->assertSee('EST-26001')
        ->assertScript(<<<'JS'
            Promise.all(
                [...document.querySelectorAll('a[aria-label^="Download PDF of"]')]
                    .map((link) => fetch(link.href).then(async (response) =>
                        `${response.status} ${await response.text()}`))
            ).then((answers) => answers.sort())
            JS, ['200 %PDF-1.7 estimate', '200 %PDF-1.7 invoice']);
});
