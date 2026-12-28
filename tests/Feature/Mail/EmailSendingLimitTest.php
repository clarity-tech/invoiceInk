<?php

use App\Jobs\SendCustomerReminder;
use App\Jobs\SendDocumentEmail;
use App\Models\EmailDelivery;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;

function sendableInvoice(?Organization $organization = null): Invoice
{
    $organization ??= createOrganizationWithLocation();

    return createInvoiceWithItems(
        ['status' => 'sent', 'due_at' => now()->subDays(5)],
        null,
        $organization,
        createCustomerWithLocation([], [], $organization),
    );
}

function sendByEmail(User $user, Invoice $invoice, string $form, array $addresses = []): TestResponse
{
    [$url, $fields] = match ($form) {
        'document' => ["/invoices/{$invoice->id}/send-email", []],
        'reminder' => ["/customers/{$invoice->customer_id}/send-reminder", ['invoice_ids' => [$invoice->id]]],
    };

    return test()->actingAs($user)->from('/invoices')->post($url, [
        'recipients' => ['accounts@customer.test'],
        'subject' => 'Invoice',
        'body' => '<p>Please pay.</p>',
        ...$fields,
        ...$addresses,
    ]);
}

/**
 * @return list<string>
 */
function addresses(int $count, string $prefix): array
{
    return array_map(fn (int $number): string => "{$prefix}{$number}@customer.test", range(1, $count));
}

beforeEach(function () {
    Bus::fake();
});

it('counts documents and reminders against one hourly limit', function () {
    config(['app.email_limits.per_hour' => 2]);
    $invoice = sendableInvoice();
    $owner = $invoice->organization->owner;

    sendByEmail($owner, $invoice, 'document')->assertSessionHasNoErrors();
    sendByEmail($owner, $invoice, 'reminder')->assertSessionHasNoErrors();

    foreach (['document', 'reminder'] as $form) {
        sendByEmail($owner, $invoice, $form)
            ->assertRedirect('/invoices')
            ->assertSessionHasErrors(['recipients' => __('messages.email_limit.rate_limited')]);
    }

    Bus::assertDispatchedTimes(SendDocumentEmail::class, 1);
    Bus::assertDispatchedTimes(SendCustomerReminder::class, 1);
    expect(EmailDelivery::withoutGlobalScopes()->count())->toBe(2);
});

it('keeps one user reaching the limit from stopping another', function () {
    config(['app.email_limits.per_hour' => 1]);
    $first = sendableInvoice();
    $second = sendableInvoice();

    sendByEmail($first->organization->owner, $first, 'document')->assertSessionHasNoErrors();
    sendByEmail($first->organization->owner, $first, 'document')->assertSessionHasErrors('recipients');

    sendByEmail($second->organization->owner, $second, 'document')->assertSessionHasNoErrors();
});

it('lets a user send again an hour later', function () {
    config(['app.email_limits.per_hour' => 1]);
    $invoice = sendableInvoice();
    $owner = $invoice->organization->owner;

    sendByEmail($owner, $invoice, 'document')->assertSessionHasNoErrors();
    $this->travel(61)->minutes();

    sendByEmail($owner, $invoice, 'document')->assertSessionHasNoErrors();
    Bus::assertDispatchedTimes(SendDocumentEmail::class, 2);
});

it('takes as many To and Cc addresses as the cap allows', function (string $form) {
    config(['app.email_limits.recipients' => 3]);
    $invoice = sendableInvoice();

    sendByEmail($invoice->organization->owner, $invoice, $form, [
        'recipients' => addresses(2, 'to'),
        'cc' => addresses(1, 'cc'),
    ])->assertSessionHasNoErrors();
})->with(['document', 'reminder']);

it('refuses an email with more To and Cc addresses than the cap', function (string $form, int $to, int $cc) {
    config(['app.email_limits.recipients' => 3]);
    $invoice = sendableInvoice();

    sendByEmail($invoice->organization->owner, $invoice, $form, [
        'recipients' => addresses($to, 'to'),
        'cc' => addresses($cc, 'cc'),
    ])->assertSessionHasErrors([
        'recipients' => __('messages.email_limit.too_many_recipients', ['limit' => 3]),
    ]);

    Bus::assertNothingDispatched();
})->with(['document', 'reminder'])->with([
    'too many in To' => [4, 0],
    'too many once Cc is counted' => [1, 3],
]);
