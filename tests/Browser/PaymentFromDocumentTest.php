<?php

use App\Ai\Agents\PaymentReader;
use App\Models\Payment;
use App\Models\User;

/*
 * Record Payment can read a pasted message or an uploaded statement and fill
 * the form from it. The AI is faked: what is checked is the dialog, and that
 * nothing is recorded until the person presses Record Payment.
 */
function paymentDocumentInvoice(bool $aiOn = true): array
{
    config(['ai.providers.anthropic.key' => 'test-key']);

    $user = User::factory()->withPersonalTeam()->create(['email' => 'payment-document@example.test']);
    $org = createOrganizationWithLocation(['setup_completed_at' => now(), 'ai_drafting_enabled' => $aiOn], [], $user);
    $customer = createCustomerWithLocation(['name' => 'Northwind Traders Pvt Ltd'], [], $org);
    $invoice = createInvoiceWithItems([
        'invoice_number' => 'CT-INV-0301',
        'total' => 11800,
        'amount_paid' => 0,
        'status' => 'sent',
    ], [], $org, $customer);

    return [$user, $invoice];
}

it('records the payment the document described once the person presses Record Payment', function () {
    [$user, $invoice] = paymentDocumentInvoice();

    PaymentReader::fake([['payments' => [[
        'payer' => 'NORTHWIND TRADERS',
        'amount' => '118.00',
        'tds_amount' => null,
        'tds_section' => null,
        'currency' => null,
        'date' => '2026-12-05',
        'method' => 'upi',
        'reference' => 'UTR-4242',
        'invoices' => [['number' => 'CT INV 0301', 'amount' => null]],
        'narration' => 'UPI/NORTHWIND TRADERS/CT INV 0301',
    ]]]]);

    $this->actingAs($user);

    $page = $this->visit("/invoices/{$invoice->id}")
        ->waitForText('CT-INV-0301')
        ->click('button:has-text("Record payment")')
        ->waitForText('Record Payment')
        ->click('button:has-text("Fill from a statement")')
        ->fill('textarea[aria-label="Payment message"]', 'Received 118 from Northwind Traders by UPI, UTR-4242, for CT INV 0301')
        ->click('button:has-text("Read it")')
        ->waitForText('Filled in from pasted text.')
        ->assertSee('The document names CT-INV-0301.')
        ->assertValue('input[placeholder="e.g. TXN-12345"]', 'UTR-4242')
        ->assertValue('input[type="date"]', '2026-12-05');

    // Reading it recorded nothing; pressing Record Payment does.
    expect(Payment::count())->toBe(0);

    $page->click('button[type="submit"]:has-text("Record Payment")')
        ->waitForText('UTR-4242')
        ->assertNoJavaScriptErrors();

    expect(Payment::sole())
        ->amount->toBe(11800)
        ->reference->toBe('UTR-4242')
        ->payment_method->toBe('upi')
        ->and($invoice->fresh()->amount_paid)->toBe(11800);
});

it('does not offer it when the organization has AI off', function () {
    [$user, $invoice] = paymentDocumentInvoice(aiOn: false);

    $this->actingAs($user);

    $this->visit("/invoices/{$invoice->id}")
        ->waitForText('CT-INV-0301')
        ->click('button:has-text("Record payment")')
        ->waitForText('Record Payment')
        ->assertDontSee('Fill from a statement')
        ->assertNoJavaScriptErrors();
});
