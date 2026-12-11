<?php

use App\Currency;
use App\Enums\InvoiceStatus;
use App\Mail\CustomerReminderMail;
use App\Mail\DocumentMailer;
use App\Models\Customer;
use App\Models\Invoice;
use App\ValueObjects\ContactCollection;
use Illuminate\Database\Eloquent\Collection;

/**
 * @return array<mixed>|null
 */
function gmailMarkupIn(string $html): ?array
{
    $found = preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

    expect($found)->toBeLessThanOrEqual(1);

    return $found ? json_decode($matches[1][0], true, flags: JSON_THROW_ON_ERROR) : null;
}

function renderDocumentEmailFor(Invoice $invoice, bool $includeViewOnlineButton = true): string
{
    return (new DocumentMailer(
        $invoice,
        new ContactCollection([['name' => 'Test', 'email' => 'test@example.test']]),
        includeViewOnlineButton: $includeViewOnlineButton,
    ))->renderHtml();
}

function renderReminderEmailFor(Customer $customer, Invoice ...$invoices): string
{
    return (new CustomerReminderMail(
        $customer,
        new Collection($invoices),
        new ContactCollection([['name' => '', 'email' => 'accounts@customer.test']]),
        'Payment reminder',
        '<p>Please pay.</p>',
    ))->renderHtml();
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 11, 1)->setTime(10, 0));
});

it('tells Gmail what an invoice email still asks to be paid', function () {
    $organization = createOrganizationWithLocation();
    $customer = createCustomerWithLocation(['name' => 'Globex Corp'], [], $organization);
    $invoice = createInvoiceWithItems([
        'invoice_number' => 'INV-GM-001',
        'order_number' => 'PO-77',
        'status' => InvoiceStatus::PARTIALLY_PAID,
        'currency' => 'USD',
        'total' => 11800,
        'amount_paid' => 1800,
        'due_at' => '2026-11-15',
    ], null, $organization, $customer);

    $html = renderDocumentEmailFor($invoice);
    $markup = gmailMarkupIn($html);
    $amountDue = ['@type' => 'PriceSpecification', 'price' => '100.00', 'priceCurrency' => 'USD'];

    expect($markup)->toMatchArray([
        '@context' => 'http://schema.org',
        '@type' => 'Invoice',
        'accountId' => 'INV-GM-001',
        'provider' => ['@type' => 'Organization', 'name' => 'Test Organization Inc.'],
        'customer' => ['@type' => 'Organization', 'name' => 'Globex Corp'],
        'paymentDue' => '2026-11-15T00:00:00+00:00',
        'paymentStatus' => 'PaymentDue',
        'totalPaymentDue' => $amountDue,
        'minimumPaymentDue' => $amountDue,
        'referencesOrder' => ['@type' => 'Order', 'orderNumber' => 'PO-77'],
    ])
        ->and($markup['potentialAction'])->toBe(['@type' => 'ViewAction', 'url' => $markup['url'], 'name' => 'View invoice'])
        ->and($html)->toContain('href="'.e($markup['url']).'"');
});

it('reports where the invoice stands on payment', function (array $attributes, string $paymentStatus, string $price) {
    $invoice = createInvoiceWithItems(array_merge(['currency' => 'USD', 'total' => 11800], $attributes));

    expect(gmailMarkupIn(renderDocumentEmailFor($invoice)))
        ->paymentStatus->toBe($paymentStatus)
        ->totalPaymentDue->price->toBe($price);
})->with([
    'a draft on its first send' => [['status' => InvoiceStatus::DRAFT, 'due_at' => '2026-11-15'], 'PaymentDue', '118.00'],
    // Never overdue as a draft, but this email sends it, already late.
    'a draft first sent after its due date' => [['status' => InvoiceStatus::DRAFT, 'due_at' => '2026-10-20'], 'PaymentPastDue', '118.00'],
    // Due today is not past due: the test clock reads 2026-11-01 10:00 UTC.
    'due today' => [['status' => InvoiceStatus::SENT, 'due_at' => '2026-11-01'], 'PaymentDue', '118.00'],
    'past its due date' => [['status' => InvoiceStatus::SENT, 'due_at' => '2026-10-20'], 'PaymentPastDue', '118.00'],
    'paid' => [['status' => InvoiceStatus::PAID, 'amount_paid' => 11800, 'due_at' => '2026-10-20'], 'PaymentComplete', '0.00'],
]);

it('leaves out what is not a bill', function (array $attributes) {
    expect(gmailMarkupIn(renderDocumentEmailFor(createInvoiceWithItems($attributes))))->toBeNull();
})->with([
    'an estimate' => [['type' => 'estimate']],
    'a void invoice' => [['status' => InvoiceStatus::VOID]],
]);

it('offers no View button when the email carries no link to the invoice', function () {
    $html = renderDocumentEmailFor(createInvoiceWithItems(['status' => InvoiceStatus::SENT]), includeViewOnlineButton: false);

    expect(gmailMarkupIn($html))->not->toHaveKeys(['url', 'potentialAction'])
        ->and($html)->not->toContain('invoices\/view');
});

it('puts the total of every invoice in a combined reminder into one Invoice', function () {
    $organization = createOrganizationWithLocation();
    $customer = createCustomerWithLocation(['name' => 'Globex Corp'], [], $organization);
    $later = createInvoiceWithItems([
        'invoice_number' => 'REM-GM-LATER',
        'status' => InvoiceStatus::PARTIALLY_PAID,
        'currency' => 'USD',
        'total' => 20000,
        'amount_paid' => 5000,
        'due_at' => '2026-11-20',
    ], null, $organization, $customer);
    $earlier = createInvoiceWithItems([
        'invoice_number' => 'REM-GM-EARLIER',
        'status' => InvoiceStatus::SENT,
        'currency' => 'USD',
        'total' => 11800,
        'due_at' => '2026-10-20',
    ], null, $organization, $customer);

    $html = renderReminderEmailFor($customer, $later, $earlier);
    $markup = gmailMarkupIn($html);
    $amountDue = ['@type' => 'PriceSpecification', 'price' => '268.00', 'priceCurrency' => 'USD'];

    // The body adds the balances up in "Total due (USD)"; so does the markup.
    expect($html)->toContain('Total due (USD)', Currency::USD->formatAmount(26800))
        ->and($markup)->toBe([
            '@context' => 'http://schema.org',
            '@type' => 'Invoice',
            'accountId' => 'REM-GM-EARLIER, REM-GM-LATER',
            'provider' => ['@type' => 'Organization', 'name' => 'Test Organization Inc.'],
            'customer' => ['@type' => 'Organization', 'name' => 'Globex Corp'],
            'paymentDue' => '2026-10-20T00:00:00+00:00',
            'paymentStatus' => 'PaymentPastDue',
            'totalPaymentDue' => $amountDue,
            'minimumPaymentDue' => $amountDue,
        ]);
});

it('does not call a combined reminder past due until one of its invoices is', function () {
    $organization = createOrganizationWithLocation();
    $customer = createCustomerWithLocation([], [], $organization);
    $invoices = collect(['2026-11-20', '2026-11-01'])->map(fn (string $dueAt): Invoice => createInvoiceWithItems(
        ['status' => InvoiceStatus::SENT, 'currency' => 'USD', 'total' => 11800, 'due_at' => $dueAt],
        null,
        $organization,
        $customer,
    ));

    // The test clock reads 2026-11-01 10:00 UTC: due today is not past due.
    expect(gmailMarkupIn(renderReminderEmailFor($customer, ...$invoices)))
        ->paymentStatus->toBe('PaymentDue')
        ->paymentDue->toBe('2026-11-01T00:00:00+00:00')
        ->totalPaymentDue->price->toBe('236.00');
});

it('never adds invoices of different currencies together in a reminder', function () {
    $organization = createOrganizationWithLocation();
    $customer = createCustomerWithLocation([], [], $organization);
    $dollars = createInvoiceWithItems(['invoice_number' => 'REM-GM-USD-1', 'status' => InvoiceStatus::SENT, 'currency' => 'USD', 'total' => 11800, 'due_at' => '2026-10-20'], null, $organization, $customer);
    $euros = createInvoiceWithItems(['invoice_number' => 'REM-GM-EUR', 'status' => InvoiceStatus::SENT, 'currency' => 'EUR', 'total' => 5000, 'due_at' => '2026-10-25'], null, $organization, $customer);
    $moreDollars = createInvoiceWithItems(['invoice_number' => 'REM-GM-USD-2', 'status' => InvoiceStatus::PARTIALLY_PAID, 'currency' => 'USD', 'total' => 20000, 'amount_paid' => 5000, 'due_at' => '2026-11-20'], null, $organization, $customer);

    $html = renderReminderEmailFor($customer, $dollars, $euros, $moreDollars);
    $markup = gmailMarkupIn($html);

    expect($html)->toContain('Total due (USD)', 'Total due (EUR)')
        ->and(array_column($markup, 'accountId'))->toBe(['REM-GM-USD-1, REM-GM-USD-2', 'REM-GM-EUR'])
        ->and(array_column(array_column($markup, 'totalPaymentDue'), 'price'))->toBe(['268.00', '50.00'])
        ->and(array_column(array_column($markup, 'totalPaymentDue'), 'priceCurrency'))->toBe(['USD', 'EUR'])
        // The euro invoice sits third in the table but alone in its currency: it keeps its own link.
        ->and($markup[1])->toBe(gmailMarkupIn(renderDocumentEmailFor($euros)));
});

it('words a reminder for one invoice as that invoice\'s own email does', function () {
    $organization = createOrganizationWithLocation();
    $customer = createCustomerWithLocation([], [], $organization);
    $invoice = createInvoiceWithItems([
        'invoice_number' => 'REM-GM-ONLY',
        'order_number' => 'PO-78',
        'status' => InvoiceStatus::PARTIALLY_PAID,
        'currency' => 'USD',
        'total' => 11800,
        'amount_paid' => 1800,
        'due_at' => '2026-11-15',
    ], null, $organization, $customer);

    $markup = gmailMarkupIn(renderReminderEmailFor($customer, $invoice));

    expect($markup)->toBe(gmailMarkupIn(renderDocumentEmailFor($invoice)))
        ->and($markup)->toHaveKeys(['url', 'potentialAction', 'referencesOrder'])
        ->and($markup['totalPaymentDue']['price'])->toBe('100.00');
});

it('leaves what is not a bill out of the markup of a reminder', function () {
    $organization = createOrganizationWithLocation();
    $customer = createCustomerWithLocation([], [], $organization);
    $owed = createInvoiceWithItems(['invoice_number' => 'REM-GM-OWED', 'status' => InvoiceStatus::SENT, 'currency' => 'USD', 'total' => 11800], null, $organization, $customer);
    $void = createInvoiceWithItems(['invoice_number' => 'REM-GM-VOID', 'status' => InvoiceStatus::VOID, 'currency' => 'USD', 'total' => 99900], null, $organization, $customer);
    $estimate = createInvoiceWithItems(['invoice_number' => 'REM-GM-EST', 'type' => 'estimate', 'currency' => 'USD', 'total' => 99900], null, $organization, $customer);

    $markup = gmailMarkupIn(renderReminderEmailFor($customer, $owed, $void, $estimate));

    expect($markup)->accountId->toBe('REM-GM-OWED')
        ->and($markup['totalPaymentDue']['price'])->toBe('118.00');
    expect(gmailMarkupIn(renderReminderEmailFor($customer, $void, $estimate)))->toBeNull();
});

it('keeps a name typed into the app from breaking out of the markup', function () {
    $name = 'Acme</script><script>alert(1)</script>';
    $organization = createOrganizationWithLocation();
    $invoice = createInvoiceWithItems(
        ['status' => InvoiceStatus::SENT],
        null,
        $organization,
        createCustomerWithLocation(['name' => $name], [], $organization),
    );

    $html = renderDocumentEmailFor($invoice);

    expect(substr_count($html, '</script>'))->toBe(1)
        ->and(gmailMarkupIn($html)['customer']['name'])->toBe($name);
});
