<?php

use App\Ai\Agents\PaymentReader;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Prompts\AgentPrompt;

beforeEach(function () {
    config(['ai.providers.anthropic.key' => 'test-key']);
    RateLimiter::clear('payment-suggestions');
    $this->travelTo('2026-12-10 10:00:00');
});

function paidOrganization(array $attributes = []): Organization
{
    return createOrganizationWithLocation(array_merge(['ai_drafting_enabled' => true], $attributes));
}

function northwindCustomer(Organization $organization): Customer
{
    return createCustomerWithLocation(['name' => 'Northwind Traders Pvt Ltd'], [], $organization);
}

/**
 * An open invoice for ₹1,18,000 (₹1,00,000 and 18% GST) unless told otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function openInvoice(Organization $organization, ?Customer $customer, string $number, array $attributes = []): Invoice
{
    return createInvoiceWithItems(array_merge([
        'invoice_number' => $number,
        'status' => 'sent',
        'issued_at' => '2026-11-20',
        'due_at' => '2026-12-20',
        'subtotal' => 10000000,
        'tax' => 1800000,
        'total' => 11800000,
        'amount_paid' => 0,
    ], $attributes), [['description' => 'Retainer', 'quantity' => 1, 'unit_price' => 10000000, 'tax_rate' => 1800]], $organization, $customer);
}

/**
 * One payment as PaymentReader returns it, with only what a test cares about.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function statementLine(array $overrides = []): array
{
    return array_merge([
        'payer' => null,
        'amount' => '118000.00',
        'tds_amount' => null,
        'tds_section' => null,
        'currency' => null,
        'date' => null,
        'method' => null,
        'reference' => null,
        'invoices' => [],
        'narration' => null,
    ], $overrides);
}

function suggestFor(Invoice $invoice, array $lines, ?User $user = null, array $payload = ['text' => 'Received 118000 from Northwind Traders, UTR 9001.']): TestResponse
{
    PaymentReader::fake([['payments' => $lines]]);

    return test()->actingAs($user ?? $invoice->organization->owner)->postJson("/invoices/{$invoice->id}/payment-suggestion", $payload);
}

it('fills the form from the invoice a payment names, whatever its punctuation, and saves nothing', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    suggestFor($invoice, [statementLine([
        'payer' => 'NORTHWIND',
        'date' => '2026-12-05',
        'method' => 'bank_transfer',
        'reference' => 'UTR9001',
        'invoices' => [['number' => 'inv 26001', 'amount' => null]],
        'narration' => 'NEFT-NORTHWIND-INV 26001',
    ])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment', [
            'amount' => 11800000,
            'tds_amount' => 0,
            'tds_section' => null,
            'payment_date' => '2026-12-05',
            'payment_method' => 'bank_transfer',
            'reference' => 'UTR9001',
            'notes' => 'NEFT-NORTHWIND-INV 26001',
        ])
        ->assertJsonPath('suggestion.reason', 'The document names INV-26001.')
        ->assertJsonPath('suggestion.warnings', [])
        ->assertJsonPath('suggestion.read', 1)
        ->assertJsonPath('suggestion.source', 'pasted text');

    expect(Payment::count())->toBe(0)
        ->and($invoice->fresh()->amount_paid)->toBe(0);
});

it('never shows the AI the organizations invoices or customers', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    suggestFor($invoice, [])->assertOk();

    PaymentReader::assertPrompted(fn (AgentPrompt $prompt) => $prompt->contains('Received 118000 from Northwind Traders, UTR 9001.')
        && ! $prompt->contains('INV-26001')
        && ! str_contains((string) $prompt->agent->instructions(), 'INV-26001')
        && ! str_contains((string) $prompt->agent->instructions(), 'Northwind'));
});

it('sends an uploaded statement to the AI as a document', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    PaymentReader::fake([['payments' => []]]);

    $this->actingAs($organization->owner)->post("/invoices/{$invoice->id}/payment-suggestion", [
        'file' => UploadedFile::fake()->createWithContent('statement.pdf', "%PDF-1.4\n1 0 obj << >> endobj\n%%EOF"),
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('suggestion.source', 'statement.pdf');

    PaymentReader::assertPrompted(fn (AgentPrompt $prompt) => $prompt->attachments->count() === 1);
});

it('reads a note and a statement together, telling the AI which is which', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    PaymentReader::fake([['payments' => [statementLine(['invoices' => [['number' => 'INV-26001', 'amount' => null]]])]]]);

    $this->actingAs($organization->owner)->post("/invoices/{$invoice->id}/payment-suggestion", [
        'text' => 'Northwind paid 1,18,000 for INV-26001, statement attached.',
        'file' => UploadedFile::fake()->createWithContent('statement.pdf', "%PDF-1.4\n1 0 obj << >> endobj\n%%EOF"),
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('suggestion.source', 'statement.pdf')
        ->assertJsonPath('suggestion.read', 1);

    PaymentReader::assertPrompted(fn (AgentPrompt $prompt) => $prompt->attachments->count() === 1
        && $prompt->contains('<note>')
        && $prompt->contains('Northwind paid 1,18,000 for INV-26001, statement attached.')
        && ! $prompt->contains('<document>'));
});

it('matches a payment from its payer and the balance when it names no invoice', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    suggestFor($invoice, [statementLine(['payer' => 'NORTHWIND TRADE', 'reference' => 'UTR77'])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment.amount', 11800000)
        ->assertJsonPath('suggestion.reason', 'NORTHWIND TRADE paid ₹1,18,000.00, the balance due.')
        ->assertJsonPath('suggestion.warnings', []);
});

it('suggests a part payment when the customer paid less than is due', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    suggestFor($invoice, [statementLine(['payer' => 'Northwind Traders', 'amount' => '50000.00'])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment.amount', 5000000)
        ->assertJsonPath('suggestion.reason', 'Northwind Traders paid ₹50,000.00, less than the ₹1,18,000.00 due.');
});

it('works out TDS from the balance when the customer paid short by exactly that', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    // 10% of the ₹1,00,000 subtotal, before GST, under 194J professional fees.
    suggestFor($invoice, [statementLine(['payer' => 'Northwind Traders', 'amount' => '108000.00'])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment.amount', 10800000)
        ->assertJsonPath('suggestion.payment.tds_amount', 1000000)
        ->assertJsonPath('suggestion.payment.tds_section', '194J')
        ->assertJsonPath('suggestion.reason', 'Northwind Traders paid ₹1,08,000.00, the balance due after 10% TDS under 194J.')
        ->assertJsonPath('suggestion.warnings.0', 'The TDS of ₹10,000.00 is worked out from the balance, not read from the document. Check it against the customer\'s certificate.');
});

it('uses the TDS a document states', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    suggestFor($invoice, [statementLine([
        'amount' => '108000.00',
        'tds_amount' => '10000.00',
        'tds_section' => '194j',
        'invoices' => [['number' => 'INV-26001', 'amount' => null]],
    ])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment.amount', 10800000)
        ->assertJsonPath('suggestion.payment.tds_amount', 1000000)
        ->assertJsonPath('suggestion.payment.tds_section', '194J')
        ->assertJsonPath('suggestion.warnings', []);
});

it('does not add TDS the invoice cannot take, and says so', function (array $organizationAttributes, array $invoiceAttributes, string $warning) {
    $organization = paidOrganization($organizationAttributes);
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001', $invoiceAttributes);

    suggestFor($invoice, [statementLine([
        'amount' => '9000.00',
        'tds_amount' => '1000.00',
        'currency' => $organization->currency->value,
        'invoices' => [['number' => 'INV-26001', 'amount' => null]],
    ])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment.tds_amount', 0)
        ->assertJsonPath('suggestion.payment.tds_section', null)
        ->assertJsonPath('suggestion.payment.amount', 900000)
        ->assertJsonFragment([$warning]);
})->with([
    'an invoice that already deducts it' => [[], ['tds_rate' => 1000, 'tds_amount' => 1000000, 'total' => 10800000], 'The document shows TDS of ₹1,000.00, but this invoice already deducts TDS from its total, so it is not added.'],
    'a seller outside India' => [['country_code' => 'US', 'currency' => 'USD'], [], 'The document shows TDS of $1,000.00, but TDS is not recorded on this invoice, so it is not added.'],
]);

it('never matches a payment in another currency', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    suggestFor($invoice, [statementLine(['payer' => 'Northwind Traders', 'currency' => 'USD', 'amount' => '118000.00'])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment', null)
        ->assertJsonPath('suggestion.warnings', ['The document\'s payments are not in INR, the currency of this invoice.']);
});

it('says when a payment in another currency names the invoice', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    suggestFor($invoice, [statementLine(['currency' => 'USD', 'amount' => '1400.00', 'invoices' => [['number' => 'INV-26001', 'amount' => null]]])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment', null)
        ->assertJsonFragment(['The document shows $1,400.00 for this invoice, but the invoice is in INR, so it is not used.']);
});

it('takes only the amount the document allots to the invoice and offers the others', function () {
    $organization = paidOrganization();
    $customer = northwindCustomer($organization);
    $first = openInvoice($organization, $customer, 'INV-26001', ['subtotal' => 5000000, 'tax' => 0, 'total' => 6000000]);
    $second = openInvoice($organization, $customer, 'INV-26002', ['subtotal' => 4000000, 'tax' => 0, 'total' => 4000000]);

    $line = statementLine([
        'payer' => 'Northwind Traders',
        'amount' => '100000.00',
        'reference' => 'UTR55',
        'invoices' => [['number' => 'INV-26001', 'amount' => '60000.00'], ['number' => 'INV-26002', 'amount' => '40000.00']],
    ]);

    suggestFor($first, [$line])
        ->assertOk()
        ->assertJsonPath('suggestion.payment.amount', 6000000)
        ->assertJsonPath('suggestion.payment.reference', 'UTR55')
        ->assertJsonPath('suggestion.also', [[
            'invoice_id' => $second->id,
            'invoice_number' => 'INV-26002',
            'amount' => 4000000,
            'currency' => 'INR',
            'url' => "/invoices/{$second->id}",
            'reason' => 'The document names it.',
        ]]);

    suggestFor($second, [$line])
        ->assertOk()
        ->assertJsonPath('suggestion.payment.amount', 4000000)
        ->assertJsonPath('suggestion.also.0.invoice_number', 'INV-26001');
});

it('asks for the amount to be checked when a payment covers several invoices without saying how much each', function () {
    $organization = paidOrganization();
    $customer = northwindCustomer($organization);
    $first = openInvoice($organization, $customer, 'INV-26001', ['subtotal' => 5000000, 'tax' => 0, 'total' => 6000000]);
    openInvoice($organization, $customer, 'INV-26002', ['subtotal' => 4000000, 'tax' => 0, 'total' => 4000000]);

    suggestFor($first, [statementLine([
        'amount' => '100000.00',
        'tds_amount' => '1000.00',
        'invoices' => [['number' => 'INV-26001', 'amount' => null], ['number' => 'INV-26002', 'amount' => null]],
    ])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment.amount', 6000000)
        ->assertJsonPath('suggestion.payment.tds_amount', 0)
        ->assertJsonFragment(['This payment covers several invoices and the document does not say how much is for each, so check the amount.'])
        ->assertJsonFragment(['The document shows TDS of ₹1,000.00 for several invoices together. It is not added here: add this invoice\'s share yourself.']);
});

it('offers another invoice of the customer when the amount is exactly its balance', function () {
    $organization = paidOrganization();
    $customer = northwindCustomer($organization);
    $this_one = openInvoice($organization, $customer, 'INV-26001');
    $other = openInvoice($organization, $customer, 'INV-26002', ['subtotal' => 2500000, 'tax' => 0, 'total' => 2500000]);

    suggestFor($this_one, [statementLine(['payer' => 'Northwind Traders', 'amount' => '25000.00'])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment', null)
        ->assertJsonPath('suggestion.also.0.invoice_id', $other->id)
        ->assertJsonPath('suggestion.also.0.reason', 'The amount is its balance due.');
});

it('matches a payment that names nobody only when the amount is the balance', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    suggestFor($invoice, [statementLine(['amount' => '118000.00'])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment.amount', 11800000)
        ->assertJsonPath('suggestion.reason', 'The amount is the balance due, but the document does not say who paid or for which invoice.');

    suggestFor($invoice, [statementLine(['amount' => '117999.00'])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment', null);
});

it('does not take another customers payment for this invoice', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    suggestFor($invoice, [statementLine(['payer' => 'Contoso Ltd', 'amount' => '118000.00'])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment', null)
        ->assertJsonPath('suggestion.warnings', ['The document\'s payment does not match this invoice.']);
});

it('picks the payment that names the invoice over one that only fits the amount', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    suggestFor($invoice, [
        statementLine(['amount' => '118000.00', 'reference' => 'GUESS']),
        statementLine(['amount' => '90000.00', 'reference' => 'NAMED', 'invoices' => [['number' => 'INV-26001', 'amount' => null]]]),
    ])
        ->assertOk()
        ->assertJsonPath('suggestion.payment.reference', 'NAMED')
        ->assertJsonPath('suggestion.payment.amount', 9000000)
        ->assertJsonPath('suggestion.warnings.0', 'Another payment in the document also matches this invoice.')
        ->assertJsonPath('suggestion.read', 2);
});

it('only ever matches the organizations own invoices, even when another uses the same number', function () {
    $organization = paidOrganization();
    $customer = northwindCustomer($organization);
    $first = openInvoice($organization, $customer, 'INV-26001');
    $second = openInvoice($organization, $customer, 'INV-26002');

    $stranger = createOrganizationWithLocation(['ai_drafting_enabled' => true], [], User::factory()->withPersonalTeam()->create());
    $strangers = openInvoice($stranger, northwindCustomer($stranger), 'INV-26001');
    $lookalike = openInvoice($stranger, null, 'INV-26003');

    $line = statementLine(['amount' => '118000.00', 'invoices' => [['number' => 'INV-26001', 'amount' => null], ['number' => 'INV-26003', 'amount' => null]]]);

    suggestFor($second, [$line])
        ->assertOk()
        ->assertJsonPath('suggestion.payment', null)
        ->assertJsonCount(1, 'suggestion.also')
        ->assertJsonPath('suggestion.also.0.invoice_id', $first->id);

    expect([$strangers->id, $lookalike->id])->not->toContain($first->id);
});

it('leaves a number alone that two invoices share once punctuation is ignored', function () {
    $organization = paidOrganization();
    $customer = northwindCustomer($organization);
    $invoice = openInvoice($organization, $customer, 'INV-1');
    openInvoice($organization, $customer, 'INV1');

    suggestFor($invoice, [statementLine(['amount' => '118000.00', 'invoices' => [['number' => 'INV 1', 'amount' => null]]])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment', null);
});

it('offers only open invoices of the right currency as others the document pays', function (array $attributes) {
    $organization = paidOrganization();
    $customer = northwindCustomer($organization);
    $invoice = openInvoice($organization, $customer, 'INV-26001');
    openInvoice($organization, $customer, 'INV-26002', $attributes);

    suggestFor($invoice, [statementLine(['amount' => '1000.00', 'invoices' => [['number' => 'INV-26002', 'amount' => null]]])])
        ->assertOk()
        ->assertJsonPath('suggestion.also', []);
})->with([
    'a paid one' => [['status' => 'paid', 'amount_paid' => 11800000]],
    'a void one' => [['status' => 'void']],
    'a draft' => [['status' => 'draft']],
    'one in another currency' => [['currency' => 'USD']],
]);

it('says so when the document holds no payment received', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    suggestFor($invoice, [statementLine(['amount' => '-500.00']), statementLine(['amount' => null])])
        ->assertOk()
        ->assertJsonPath('suggestion.payment', null)
        ->assertJsonPath('suggestion.read', 0)
        ->assertJsonPath('suggestion.warnings', ['No payments received were found in the document.']);
});

it('does not mention a reference another organization recorded', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');

    $stranger = createOrganizationWithLocation(['ai_drafting_enabled' => true], [], User::factory()->withPersonalTeam()->create());
    $theirs = openInvoice($stranger, northwindCustomer($stranger), 'INV-SECRET-7');
    Payment::create(['invoice_id' => $theirs->id, 'amount' => 100, 'currency' => 'INR', 'payment_date' => '2026-12-01', 'reference' => 'UTR-SHARED']);

    suggestFor($invoice, [statementLine(['reference' => 'utr-shared', 'invoices' => [['number' => 'INV-26001', 'amount' => null]]])])
        ->assertOk()
        ->assertJsonPath('suggestion.warnings', []);
});

it('warns about each thing to check before recording', function (array $line, string $warning, array $invoiceAttributes = []) {
    $organization = paidOrganization();
    $customer = northwindCustomer($organization);
    $invoice = openInvoice($organization, $customer, 'INV-26001', $invoiceAttributes);

    Payment::create(['invoice_id' => openInvoice($organization, $customer, 'INV-26000')->id, 'amount' => 100, 'currency' => 'INR', 'payment_date' => '2026-12-01', 'reference' => 'Utr-Recorded']);

    suggestFor($invoice, [statementLine($line + ['invoices' => [['number' => 'INV-26001', 'amount' => null]]])])
        ->assertOk()
        ->assertJsonFragment([$warning]);
})->with([
    'more than is due' => [['amount' => '150000.00'], 'The document shows ₹1,50,000.00, more than the ₹1,18,000.00 still due.'],
    'a reference already recorded, in any case' => [['reference' => 'UTR-RECORDED'], 'A payment with the reference UTR-RECORDED is already recorded on INV-26000. Check this is not the same one.'],
    'a payer who is not the customer' => [['payer' => 'Contoso Ltd'], 'The payer, Contoso Ltd, is not this invoice\'s customer, Northwind Traders Pvt Ltd.'],
    'a date still to come' => [['date' => '2026-12-24'], 'The document dates this 24 Dec 2026, which has not come yet.'],
    'a date before the invoice existed' => [['date' => '2026-11-01'], 'The document dates this 1 Nov 2026, before the invoice was issued on 20 Nov 2026.'],
    'an invoice number that is not ours, with the customer as payer' => [['payer' => 'Northwind Traders', 'invoices' => [['number' => 'INV-99999', 'amount' => null]]], 'The document names INV-99999, which is not one of your invoices.'],
]);

it('is offered only to organizations that opted in, once a key is set', function (array $attributes, ?string $key) {
    config(['ai.providers.anthropic.key' => $key]);
    $organization = paidOrganization($attributes);
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');
    PaymentReader::fake()->preventStrayPrompts();

    $this->actingAs($organization->owner)->postJson("/invoices/{$invoice->id}/payment-suggestion", ['text' => 'Paid.'])->assertForbidden();
})->with([
    'not opted in' => [['ai_drafting_enabled' => false], 'test-key'],
    'no key' => [[], null],
]);

it('is refused to a member who cannot change invoices', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');
    $viewer = User::factory()->create();
    $organization->users()->attach($viewer, ['role' => 'viewer']);
    $viewer->switchTeam($organization);
    PaymentReader::fake()->preventStrayPrompts();

    $this->actingAs($viewer)->postJson("/invoices/{$invoice->id}/payment-suggestion", ['text' => 'Paid.'])->assertForbidden();
});

it('cannot reach another organizations invoice', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');
    $stranger = createOrganizationWithLocation(['ai_drafting_enabled' => true], [], User::factory()->withPersonalTeam()->create());
    PaymentReader::fake()->preventStrayPrompts();

    $this->actingAs($stranger->owner)->postJson("/invoices/{$invoice->id}/payment-suggestion", ['text' => 'Paid.'])->assertNotFound();
});

it('refuses a document that cannot take a payment, without asking the AI', function (array $attributes, string $message) {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001', $attributes);
    PaymentReader::fake()->preventStrayPrompts();

    $this->actingAs($organization->owner)->postJson("/invoices/{$invoice->id}/payment-suggestion", ['text' => 'Paid.'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.suggestion.0', $message);
})->with([
    'an estimate' => [['type' => 'estimate'], 'Payments can only be recorded on invoices, not estimates.'],
    'a void invoice' => [['status' => 'void'], 'Cannot record payment on a Void invoice.'],
]);

it('needs a message or a file, and only a file of a kind it can read', function (array $payload, string $field) {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');
    PaymentReader::fake()->preventStrayPrompts();

    $this->actingAs($organization->owner)->post("/invoices/{$invoice->id}/payment-suggestion", $payload, ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'nothing' => [[], 'text'],
    'a spreadsheet' => [['file' => UploadedFile::fake()->create('statement.xlsx', 20)], 'file'],
    'a pdf over 10 MB' => [['file' => UploadedFile::fake()->create('statement.pdf', 10241, 'application/pdf')], 'file'],
]);

it('says so when the document cannot be read', function () {
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');
    PaymentReader::fake(fn () => throw new ProviderOverloadedException('Overloaded'));

    $this->actingAs($organization->owner)->postJson("/invoices/{$invoice->id}/payment-suggestion", ['text' => 'Paid.'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.suggestion.0', 'The document could not be read just now. Try again, or fill in the payment yourself.');
});

it('limits how many documents are read in an hour, answering in JSON', function () {
    config(['services.payment_suggestions.per_hour' => 1]);
    $organization = paidOrganization();
    $invoice = openInvoice($organization, northwindCustomer($organization), 'INV-26001');
    PaymentReader::fake([['payments' => []], ['payments' => []]]);

    $this->actingAs($organization->owner)->postJson("/invoices/{$invoice->id}/payment-suggestion", ['text' => 'Paid.'])->assertOk();
    $this->actingAs($organization->owner)->postJson("/invoices/{$invoice->id}/payment-suggestion", ['text' => 'Paid.'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.suggestion.0', 'You have read a lot of payment documents in the last hour. Try again later.');

    PaymentReader::assertPromptedTimes(1);
});
