<?php

use App\Enums\InvoiceStatus;
use App\Models\EmailDelivery;
use App\Models\Invoice;
use App\Models\User;

/**
 * Sending is queued: the request returns before the worker has done anything,
 * and in production the worker may take a while to start. Tests send
 * synchronously, so these seed a delivery still on its way and then settle it
 * the way the worker does, to watch the page follow along by itself.
 */
function invoiceBeingSent(string $email, string $number): array
{
    $user = User::factory()->withPersonalTeam()->create(['email' => $email]);
    $org = createOrganizationWithLocation(['setup_completed_at' => now()], [], $user);
    $customer = createCustomerWithLocation(['name' => 'Sandline Pharmacy LLC'], [], $org);
    $invoice = createInvoiceWithItems([
        'invoice_number' => $number,
        'status' => 'draft',
        'issued_at' => now()->subDay(),
        'due_at' => now()->addDays(29),
    ], null, $org, $customer);

    // Queued just now, as the factory makes it.
    $delivery = EmailDelivery::factory()->create([
        'organization_id' => $org->id,
        'invoice_id' => $invoice->id,
        'recipients' => ['accounts@sandline.test'],
    ]);

    return [$user, $invoice, $delivery];
}

/** What SendDocumentEmail does once the mail is away. */
function settleAsSent(Invoice $invoice, EmailDelivery $delivery): void
{
    $delivery->markSent();
    $invoice->update(['status' => InvoiceStatus::SENT]);
}

it('shows a send in progress on the document page, and the outcome once it lands', function () {
    [$user, $invoice, $delivery] = invoiceBeingSent('send-progress@example.test', 'CT-INV-0301');

    $this->actingAs($user);

    $page = $this->visit("/invoices/{$invoice->id}")
        ->waitForText('CT-INV-0301')
        ->assertSee('Sending email…')
        ->assertSee('Draft')
        ->assertNoJavaScriptErrors();

    settleAsSent($invoice, $delivery);

    $page->waitForText('Email sent')
        ->assertDontSee('Sending email…')
        ->assertSee('Sent')
        ->assertNoJavaScriptErrors();
});

it('holds Save & Send on the editor until the send in progress settles', function () {
    [$user, $invoice, $delivery] = invoiceBeingSent('send-progress-edit@example.test', 'CT-INV-0302');

    $this->actingAs($user);

    $page = $this->visit("/invoices/{$invoice->id}/edit")
        ->waitForText('Sending…')
        ->assertButtonDisabled('button:has-text("Sending…")')
        // Saving other edits stays open.
        ->assertButtonEnabled('button[type="submit"]')
        ->assertNoJavaScriptErrors();

    settleAsSent($invoice, $delivery);

    $page->waitForText('Save & Send')
        ->assertButtonEnabled('button:has-text("Save & Send")')
        ->assertNoJavaScriptErrors();
});
