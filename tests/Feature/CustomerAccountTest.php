<?php

use App\Enums\InvoiceStatus;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Organization;
use App\Services\CustomerAccount;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The customer page answers "where do we stand with this customer": the
 * balance in each currency, every document raised, and the latest payments.
 */

function accountOrganization(): Organization
{
    return createOrganizationWithLocation([], [], createUserWithTeam());
}

function accountCustomer(Organization $organization, string $name = 'Northwind Traders'): Customer
{
    return createCustomerWithLocation(['name' => $name, 'currency' => 'INR'], [], $organization);
}

/**
 * An invoice for the customer with the given total, settled by the given
 * payments the way the payment dialog records them.
 *
 * @param  array<string, mixed>  $attributes
 * @param  list<array<string, mixed>>  $payments
 */
function accountInvoice(Customer $customer, int $total, array $attributes = [], array $payments = []): Invoice
{
    $invoice = createInvoiceWithItems(array_merge([
        'status' => InvoiceStatus::SENT,
        'currency' => 'INR',
        'issued_at' => '2026-10-01',
        'due_at' => '2026-12-31',
        'subtotal' => $total,
        'tax' => 0,
        'total' => $total,
    ], $attributes), [], $customer->organization, $customer);

    foreach ($payments as $payment) {
        $invoice->payments()->create(array_merge([
            'currency' => $invoice->currency,
            'tds_amount' => 0,
        ], $payment));
    }

    if ($payments !== []) {
        $invoice->recalculatePaymentStatus();
    }

    return $invoice;
}

/**
 * What the customer list says each customer owes, by name.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function listedOwed(): array
{
    $owed = [];

    test()->get(route('customers.index'))->assertInertia(function (Assert $page) use (&$owed) {
        foreach ($page->toArray()['props']['customers']['data'] as $row) {
            $owed[$row['name']] = $row['owed'];
        }
    });

    return $owed;
}

beforeEach(function () {
    $this->travelTo('2026-12-04 10:00:00');
});

describe('the balance', function () {
    it('is given per currency, never added together', function () {
        $organization = accountOrganization();
        $customer = accountCustomer($organization);

        // Sent and not yet due: outstanding only.
        accountInvoice($customer, 11800, ['issued_at' => '2026-11-25', 'due_at' => '2026-12-25']);
        // Part paid and past due: the remainder is outstanding and overdue.
        accountInvoice($customer, 50000, ['issued_at' => '2026-10-20', 'due_at' => '2026-11-20'], [
            ['amount' => 20000, 'payment_date' => '2026-11-01'],
        ]);
        // Paid within the year, then paid more than a year ago.
        accountInvoice($customer, 10000, ['issued_at' => '2026-05-01'], [
            ['amount' => 10000, 'payment_date' => '2026-06-01'],
        ]);
        accountInvoice($customer, 7000, ['issued_at' => '2025-11-01'], [
            ['amount' => 7000, 'payment_date' => '2025-12-03'],
        ]);
        // A draft not yet sent: not owed, and not the last invoice either.
        accountInvoice($customer, 2500, ['status' => InvoiceStatus::DRAFT, 'issued_at' => '2026-12-01']);
        // A second currency, past due.
        accountInvoice($customer, 42000, ['currency' => 'USD', 'issued_at' => '2026-10-02', 'due_at' => '2026-11-01']);

        $this->actingAs($organization->owner)
            ->get(route('customers.show', $customer))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customers/Show')
                ->where('balances', [
                    [
                        'currency' => 'INR',
                        'outstanding' => 11800 + 30000,
                        'overdue' => 30000,
                        'paid_last_12_months' => 20000 + 10000,
                        'last_invoice_at' => '2026-11-25',
                    ],
                    [
                        'currency' => 'USD',
                        'outstanding' => 42000,
                        'overdue' => 42000,
                        'paid_last_12_months' => 0,
                        'last_invoice_at' => '2026-10-02',
                    ],
                ]));
    });

    it('leaves out estimates and void invoices', function () {
        $organization = accountOrganization();
        $customer = accountCustomer($organization);

        accountInvoice($customer, 5000, ['issued_at' => '2026-09-01', 'due_at' => '2026-09-30']);
        accountInvoice($customer, 90000, ['type' => 'estimate', 'issued_at' => '2026-11-30', 'due_at' => '2026-11-01']);
        // Paid, then voided: neither the invoice nor its payment counts.
        $voided = accountInvoice($customer, 30000, ['issued_at' => '2026-11-28'], [
            ['amount' => 30000, 'payment_date' => '2026-11-29'],
        ]);
        $voided->update(['status' => InvoiceStatus::VOID]);
        // A currency with nothing but a void invoice gets no row at all.
        accountInvoice($customer, 8000, ['currency' => 'EUR', 'status' => InvoiceStatus::VOID]);

        $this->actingAs($organization->owner)
            ->get(route('customers.show', $customer))
            ->assertInertia(fn (Assert $page) => $page->where('balances', [[
                'currency' => 'INR',
                'outstanding' => 5000,
                'overdue' => 5000,
                'paid_last_12_months' => 0,
                'last_invoice_at' => '2026-09-01',
            ]]));
    });

    it('counts TDS the customer withheld as paid, as amount_paid does', function () {
        $organization = accountOrganization();
        $customer = accountCustomer($organization);

        accountInvoice($customer, 100000, [], [
            ['amount' => 60000, 'tds_amount' => 10000, 'payment_date' => '2026-11-15'],
        ]);

        $this->actingAs($organization->owner)
            ->get(route('customers.show', $customer))
            ->assertInertia(fn (Assert $page) => $page
                ->where('balances.0.outstanding', 30000)
                ->where('balances.0.paid_last_12_months', 70000));
    });

    // Overdue goes by Invoice::scopeOverdue(), as the dashboard and the invoice
    // list do, and that scope counts a draft past its due date. Outstanding
    // only counts what went out, so here overdue is the larger of the two.
    it('counts overdue as the overdue scope does, drafts included', function () {
        $organization = accountOrganization();
        $customer = accountCustomer($organization);

        accountInvoice($customer, 4000, ['status' => InvoiceStatus::DRAFT, 'due_at' => '2026-12-03']);
        accountInvoice($customer, 6000, ['due_at' => '2026-12-04']);

        $this->actingAs($organization->owner)
            ->get(route('customers.show', $customer))
            ->assertInertia(fn (Assert $page) => $page
                ->where('balances.0.outstanding', 6000)
                ->where('balances.0.overdue', 4000));
    });

    it('is empty before the first invoice', function () {
        $organization = accountOrganization();
        $customer = accountCustomer($organization);
        accountInvoice($customer, 5000, ['type' => 'estimate']);

        $this->actingAs($organization->owner)
            ->get(route('customers.show', $customer))
            ->assertInertia(fn (Assert $page) => $page->where('balances', []));
    });

    it("is not shown for another organization's customer", function () {
        $organization = accountOrganization();
        $theirs = accountCustomer(accountOrganization(), 'Globex Corporation');
        accountInvoice($theirs, 5000);

        $this->actingAs($organization->owner)
            ->get(route('customers.show', $theirs))
            ->assertNotFound();
    });
});

describe('the customer list', function () {
    it('shows what each customer owes and has overdue, per currency, their own first', function () {
        $organization = accountOrganization();
        $northwind = accountCustomer($organization);
        $lakeside = accountCustomer($organization, 'Lakeside Clinic');

        accountInvoice($northwind, 30000, ['currency' => 'AED', 'due_at' => '2026-11-20']);
        accountInvoice($northwind, 11800, ['due_at' => '2026-12-25']);
        accountInvoice($northwind, 50000, ['due_at' => '2026-11-20'], [
            ['amount' => 20000, 'payment_date' => '2026-11-01'],
        ]);
        // None of these is owed.
        accountInvoice($northwind, 70000, ['status' => InvoiceStatus::VOID, 'due_at' => '2026-11-20']);
        accountInvoice($northwind, 80000, ['type' => 'estimate', 'due_at' => '2026-11-20']);
        accountInvoice($lakeside, 4000, ['due_at' => '2026-12-25']);

        $this->actingAs($organization->owner);

        expect(listedOwed())->toEqual([
            'Northwind Traders' => [
                ['currency' => 'INR', 'outstanding' => 41800, 'overdue' => 30000],
                ['currency' => 'AED', 'outstanding' => 30000, 'overdue' => 30000],
            ],
            'Lakeside Clinic' => [
                ['currency' => 'INR', 'outstanding' => 4000, 'overdue' => 0],
            ],
        ]);
    });

    it('agrees with the customer page, a draft past its due date included', function () {
        $organization = accountOrganization();
        $customer = accountCustomer($organization);
        accountInvoice($customer, 25000, ['status' => InvoiceStatus::DRAFT, 'due_at' => '2026-11-20']);
        accountInvoice($customer, 10000, ['due_at' => '2026-12-25']);

        $this->actingAs($organization->owner);

        $balance = app(CustomerAccount::class)->balances($customer)[0];

        expect(listedOwed()['Northwind Traders'])->toBe([
            ['currency' => 'INR', 'outstanding' => $balance->outstanding, 'overdue' => $balance->overdue],
        ])->and([$balance->outstanding, $balance->overdue])->toBe([10000, 25000]);
    });

    it('says nothing for a customer who owes nothing', function () {
        $organization = accountOrganization();
        $customer = accountCustomer($organization);
        accountInvoice($customer, 10000, ['due_at' => '2026-11-20'], [
            ['amount' => 10000, 'payment_date' => '2026-11-01'],
        ]);
        accountCustomer($organization, 'Never Invoiced');

        $this->actingAs($organization->owner);

        expect(listedOwed())->toEqual(['Northwind Traders' => [], 'Never Invoiced' => []]);
    });

    it("counts only the customers' own organization, signed in or not", function () {
        $organization = accountOrganization();
        $customer = accountCustomer($organization);
        accountInvoice($customer, 10000);

        // A row that points at this customer from another organization.
        $other = accountOrganization();
        accountInvoice($customer, 99000)->forceFill(['organization_id' => $other->id])->save();

        expect(app(CustomerAccount::class)->owedByCustomer(Customer::withoutGlobalScopes()->get()))
            ->toHaveCount(1)
            ->and(app(CustomerAccount::class)->owedByCustomer(Customer::withoutGlobalScopes()->get())[$customer->id][0]->outstanding)
            ->toBe(10000);
    });

    it('asks the database the same number of times however many customers there are', function () {
        $organization = accountOrganization();
        $this->actingAs($organization->owner);

        $queries = function (): int {
            DB::flushQueryLog();
            app(CustomerAccount::class)->owedByCustomer(Customer::all());

            return count(DB::getQueryLog());
        };

        DB::enableQueryLog();
        accountInvoice(accountCustomer($organization), 10000);
        $one = $queries();
        accountInvoice(accountCustomer($organization, 'Lakeside Clinic'), 10000);
        accountInvoice(accountCustomer($organization, 'Riverbend Institute'), 10000);

        expect($queries())->toBe($one);
    });
});

describe('the documents', function () {
    it('lists invoices and estimates newest first, with what is still due', function () {
        $organization = accountOrganization();
        $customer = accountCustomer($organization);
        $someoneElse = accountCustomer($organization, 'Globex Corporation');

        $partial = accountInvoice($customer, 50000, ['invoice_number' => 'INV-26010', 'issued_at' => '2026-11-01', 'due_at' => '2026-11-15'], [
            ['amount' => 20000, 'payment_date' => '2026-11-10'],
        ]);
        $estimate = accountInvoice($customer, 9000, ['invoice_number' => 'EST-26004', 'type' => 'estimate', 'status' => InvoiceStatus::ACCEPTED, 'issued_at' => '2026-11-20']);
        $void = accountInvoice($customer, 7000, ['invoice_number' => 'INV-26008', 'status' => InvoiceStatus::VOID, 'issued_at' => '2026-10-15']);
        $draft = accountInvoice($customer, 3000, ['invoice_number' => 'INV-26012', 'status' => InvoiceStatus::DRAFT, 'issued_at' => '2026-12-01']);
        accountInvoice($someoneElse, 1000, ['issued_at' => '2026-12-02']);

        $this->actingAs($organization->owner)
            ->get(route('customers.show', $customer))
            ->assertInertia(fn (Assert $page) => $page
                ->where('documents.total', 4)
                ->where('documents.data.0.id', $draft->id)
                ->where('documents.data.0.balance_due', null)
                ->where('documents.data.1.id', $estimate->id)
                ->where('documents.data.1.type', 'estimate')
                ->where('documents.data.1.balance_due', null)
                ->where('documents.data.2', [
                    'id' => $partial->id,
                    'type' => 'invoice',
                    'invoice_number' => 'INV-26010',
                    'status' => 'partially_paid',
                    'issued_at' => '2026-11-01',
                    'due_at' => '2026-11-15',
                    'currency' => 'INR',
                    'total' => 50000,
                    'balance_due' => 30000,
                    'days_overdue' => 19,
                    'is_due_today' => false,
                ])
                ->where('documents.data.3.id', $void->id)
                ->where('documents.data.3.balance_due', null));
    });

    it('pages through them ten at a time', function () {
        $organization = accountOrganization();
        $customer = accountCustomer($organization);

        foreach (range(1, 11) as $day) {
            accountInvoice($customer, 1000, ['issued_at' => sprintf('2026-11-%02d', $day)]);
        }

        $this->actingAs($organization->owner)
            ->get(route('customers.show', ['customer' => $customer, 'documents_page' => 2]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('documents.current_page', 2)
                ->where('documents.last_page', 2)
                ->has('documents.data', 1)
                ->where('documents.data.0.issued_at', '2026-11-01'));
    });
});

describe('the payments', function () {
    it('lists the latest received from this customer, newest first', function () {
        $organization = accountOrganization();
        $customer = accountCustomer($organization);

        $invoice = accountInvoice($customer, 100000, ['invoice_number' => 'INV-26020'], [
            ['amount' => 30000, 'payment_date' => '2026-10-05', 'payment_method' => 'cheque'],
            ['amount' => 40000, 'tds_amount' => 5000, 'payment_date' => '2026-11-05', 'payment_method' => 'upi', 'reference' => 'UPI-1188'],
        ]);
        accountInvoice(accountCustomer($organization, 'Globex Corporation'), 9000, [], [
            ['amount' => 9000, 'payment_date' => '2026-11-30'],
        ]);

        $this->actingAs($organization->owner)
            ->get(route('customers.show', $customer))
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments', 2)
                ->where('payments.0', [
                    'id' => $invoice->payments()->where('payment_method', 'upi')->value('id'),
                    'payment_date' => '2026-11-05',
                    'amount' => 40000,
                    'tds_amount' => 5000,
                    'currency' => 'INR',
                    'payment_method' => 'upi',
                    'reference' => 'UPI-1188',
                    'invoice' => ['id' => $invoice->id, 'invoice_number' => 'INV-26020'],
                ])
                ->where('payments.1.payment_date', '2026-10-05'));
    });
});
