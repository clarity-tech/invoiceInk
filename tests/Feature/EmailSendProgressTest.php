<?php

use App\Enums\EmailDeliveryStatus;
use App\Http\Controllers\EmailWorkerWarmUpController;
use App\Jobs\WarmUpEmailWorker;
use App\Models\EmailDelivery;
use App\Models\Invoice;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * A send is queued, so the request that starts it returns before anything has
 * gone out. These cover what the pages follow it with: where the send lands,
 * how long a delivery counts as still on its way, the check the pages repeat,
 * and waking the worker early.
 */
function invoiceWithDelivery(array $delivery = []): Invoice
{
    $organization = createOrganizationWithLocation();
    $customer = createCustomerWithLocation([], [], $organization);
    $invoice = createInvoiceWithItems(['status' => 'draft'], null, $organization, $customer);

    if ($delivery !== []) {
        EmailDelivery::factory()->create([
            'organization_id' => $organization->id,
            'invoice_id' => $invoice->id,
            ...$delivery,
        ]);
    }

    test()->actingAs($organization->owner);

    return $invoice;
}

test('a send from the editor lands on the document page, which follows it', function () {
    Queue::fake();

    $invoice = invoiceWithDelivery();

    $this->from(route('invoices.edit', $invoice))
        ->post(route('invoices.send-email', $invoice), [
            'recipients' => ['accounts@example.test'],
            'subject' => 'Your invoice',
            'body' => 'Please find the invoice attached.',
        ])
        ->assertRedirect(route('invoices.show', $invoice))
        ->assertSessionHas('success', 'Sending the invoice.');

    $this->get(route('invoices.show', $invoice))
        ->assertInertia(fn (Assert $page) => $page
            ->where('invoice.email_deliveries.0.status', 'queued')
            ->where('emailSending', true));
});

test('a delivery is in progress only while it is unsettled and recent', function (array $delivery, bool $inProgress) {
    $invoice = invoiceWithDelivery($delivery);

    expect($invoice->hasEmailInProgress())->toBe($inProgress);
})->with([
    'queued just now' => [['status' => EmailDeliveryStatus::QUEUED, 'queued_at' => now()], true],
    'sending' => [['status' => EmailDeliveryStatus::SENDING, 'queued_at' => now()->subMinute()], true],
    'sent' => [['status' => EmailDeliveryStatus::SENT, 'queued_at' => now()], false],
    'failed' => [['status' => EmailDeliveryStatus::FAILED, 'queued_at' => now()], false],
    // A job that never ran must not hold Send for good.
    'queued too long ago' => [['status' => EmailDeliveryStatus::QUEUED, 'queued_at' => now()->subMinutes(EmailDelivery::IN_PROGRESS_MINUTES + 1)], false],
]);

test('the editor learns whether a send is still on its way', function () {
    $invoice = invoiceWithDelivery(['status' => EmailDeliveryStatus::SENDING]);

    $this->get(route('invoices.edit', $invoice))
        ->assertInertia(fn (Assert $page) => $page->where('emailSending', true));

    $invoice->emailDeliveries()->update(['status' => EmailDeliveryStatus::SENT]);

    $this->get(route('invoices.edit', $invoice))
        ->assertInertia(fn (Assert $page) => $page->where('emailSending', false));
});

test('the pages ask whether the send has settled, one query a check', function () {
    $invoice = invoiceWithDelivery(['status' => EmailDeliveryStatus::QUEUED]);

    $this->getJson(route('invoices.email-status', $invoice))
        ->assertOk()
        ->assertExactJson(['sending' => true]);

    $invoice->emailDeliveries()->sole()->markSent();

    $this->getJson(route('invoices.email-status', $invoice))
        ->assertExactJson(['sending' => false]);
});

test("another organization's send status is not found", function () {
    $invoice = invoiceWithDelivery(['status' => EmailDeliveryStatus::QUEUED]);

    $outsider = createOrganizationWithLocation([], [], createUserWithTeam())->owner;

    $this->actingAs($outsider)
        ->getJson(route('invoices.email-status', $invoice))
        ->assertNotFound();
});

test('opening the email dialog wakes the worker once for everyone', function () {
    Queue::fake();

    $invoice = invoiceWithDelivery();

    $this->post(route('invoices.email-warm-up', $invoice))->assertNoContent();
    $this->post(route('invoices.email-warm-up', $invoice))->assertNoContent();

    Queue::assertPushed(WarmUpEmailWorker::class, 1);

    // Once the window passes, the next dialog wakes it again.
    $this->travel(EmailWorkerWarmUpController::SECONDS + 1)->seconds();

    $this->post(route('invoices.email-warm-up', $invoice))->assertNoContent();

    Queue::assertPushed(WarmUpEmailWorker::class, 2);
});

test('only someone who can send may wake the worker', function () {
    Queue::fake();

    $invoice = invoiceWithDelivery();

    $this->actingAs(viewerOf($invoice->organization))
        ->post(route('invoices.email-warm-up', $invoice))
        ->assertForbidden();

    Queue::assertNothingPushed();
});
