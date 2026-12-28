<?php

use App\Enums\EmailTemplateType;
use App\Mail\CustomerReminderMail;
use App\Mail\DocumentMailer;
use App\Mail\Templates\EmailTemplateService;
use App\Models\Invoice;
use App\Models\User;
use App\ValueObjects\ContactCollection;
use Dom\Element;
use Dom\HTMLDocument;

const UNSUPPORTED_MARKUP = '<p data-extra="1" onclick="return false">Body text</p>';

function emailBodyElement(string $html): Element
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('.email-body');
}

function invoiceForEmailBody(): Invoice
{
    return createInvoiceWithItems(['type' => 'invoice', 'invoice_number' => 'INV-BODY-001', 'status' => 'sent']);
}

function emailRecipients(): ContactCollection
{
    return new ContactCollection([['name' => 'Test', 'email' => 'accounts@customer.test']]);
}

it('previews a template with only the formatting the editor offers', function () {
    $user = User::factory()->withPersonalTeam()->create();
    createOrganizationWithLocation([], [], $user);

    $body = $this->actingAs($user)
        ->postJson('/api/email-templates/preview', [
            'subject' => 'Invoice',
            'body' => UNSUPPORTED_MARKUP.'<p>Dear {{customer_name}}, <a href="{{view_url}}">view it</a></p>',
        ])
        ->assertSuccessful()
        ->json('body');

    expect($body)->toContain('Body text', 'Dear Acme Industries', 'href="#preview"')
        ->not->toContain('onclick', 'data-extra');
});

it('emails a written body with only the formatting the editor offers', function () {
    $url = 'https://example.test/pay?invoice=1&signature=abc123';

    $html = (new DocumentMailer(
        invoiceForEmailBody(),
        emailRecipients(),
        customBody: UNSUPPORTED_MARKUP.'<p><a href="'.e($url).'">Pay</a></p>',
    ))->renderHtml();

    $body = emailBodyElement($html);

    expect($body->textContent)->toContain('Body text')
        ->and($body->querySelector('a')->getAttribute('href'))->toBe($url)
        ->and($html)->toContain('View Invoice Online')
        ->not->toContain('onclick', 'data-extra');
});

it('formats a saved template the same way when it supplies the body', function () {
    $invoice = invoiceForEmailBody();
    app(EmailTemplateService::class)->save(
        $invoice->organization,
        EmailTemplateType::InvoiceInitial,
        'Invoice',
        UNSUPPORTED_MARKUP.'<p><a href="{{view_url}}">view it</a></p>',
    );

    $this->freezeTime();
    $html = (new DocumentMailer($invoice, emailRecipients()))->renderHtml();
    $link = emailBodyElement($html)->querySelector('a')->getAttribute('href');

    expect($link)->toContain('/invoices/view/', 'signature=')
        ->and($html)->toContain('Body text')
        ->not->toContain('onclick', 'data-extra');
});

it('emails a customer reminder with only the formatting the editor offers', function () {
    $organization = createOrganizationWithLocation();
    $customer = createCustomerWithLocation([], [], $organization);
    $invoice = createInvoiceWithItems([
        'organization_id' => $organization->id,
        'customer_id' => $customer->id,
        'invoice_number' => 'INV-BODY-002',
        'status' => 'sent',
    ]);

    $html = (new CustomerReminderMail(
        $customer,
        Invoice::withoutGlobalScopes()->whereKey($invoice->id)->get(),
        emailRecipients(),
        'Payment reminder',
        UNSUPPORTED_MARKUP,
    ))->renderHtml();

    expect(emailBodyElement($html)->textContent)->toContain('Body text')
        ->and($html)->toContain('INV-BODY-002')
        ->not->toContain('onclick', 'data-extra');
});
