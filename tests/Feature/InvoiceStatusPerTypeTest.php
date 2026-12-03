<?php

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Payment;
use Inertia\Testing\AssertableInertia;

/*
 * Invoices and estimates share one status column, but not one set of statuses:
 * an invoice is never "Accepted" and an estimate is never paid. Every way a
 * status reaches the database is covered here, along with the invoices saved
 * as Accepted before the form stopped offering it.
 */

const INVOICE_STATUS_OPTIONS = [
    'draft' => 'Draft',
    'sent' => 'Sent',
    'partially_paid' => 'Partially Paid',
    'paid' => 'Paid',
    'void' => 'Void',
];

const ESTIMATE_STATUS_OPTIONS = [
    'draft' => 'Draft',
    'sent' => 'Sent',
    'accepted' => 'Accepted',
    'void' => 'Void',
];

beforeEach(function () {
    $this->organization = createOrganizationWithLocation();
    $this->actingAs($this->organization->owner);
    $this->customer = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $this->organization);
});

/**
 * What the form posts, for a document of the given type and status.
 *
 * @return array<string, mixed>
 */
function statusFormPayload(object $test, string $type, string $status): array
{
    return [
        'type' => $type,
        'organization_id' => $test->organization->id,
        'customer_id' => $test->customer->id,
        'organization_location_id' => $test->organization->primaryLocation->id,
        'customer_location_id' => $test->customer->primaryLocation->id,
        'customer_shipping_location_id' => $test->customer->primaryLocation->id,
        'status' => $status,
        'issued_at' => now()->format('Y-m-d'),
        'due_at' => now()->addDays(30)->format('Y-m-d'),
        'items' => [
            ['description' => 'Website maintenance', 'quantity' => 1, 'unit_price' => 100000, 'tax_rate' => 0],
        ],
    ];
}

describe('the form', function () {
    test('offers an invoice only the statuses an invoice can have', function () {
        $this->get(route('invoices.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('statusOptions', INVOICE_STATUS_OPTIONS)
            );
    });

    test('offers an estimate only the statuses an estimate can have', function () {
        $this->get(route('estimates.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('statusOptions', ESTIMATE_STATUS_OPTIONS)
            );
    });

    test('offers the same per-type statuses when editing', function (string $type, array $expected) {
        $document = createInvoiceWithItems(['type' => $type, 'status' => 'sent'], null, $this->organization, $this->customer);

        $this->get(route('invoices.edit', $document))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('statusOptions', $expected)
                ->where('statusCorrection', null)
            );
    })->with([
        'invoice' => ['invoice', INVOICE_STATUS_OPTIONS],
        'estimate' => ['estimate', ESTIMATE_STATUS_OPTIONS],
    ]);
});

describe('saving a new document', function () {
    it('rejects Accepted on an invoice', function () {
        $this->post(route('invoices.store'), statusFormPayload($this, 'invoice', 'accepted'))
            ->assertSessionHasErrors([
                'status' => 'An invoice can only be Draft, Sent, Partially Paid, Paid or Void.',
            ]);

        expect(Invoice::count())->toBe(0);
    });

    it('rejects the paid statuses on an estimate', function (string $status) {
        $this->post(route('invoices.store'), statusFormPayload($this, 'estimate', $status))
            ->assertSessionHasErrors([
                'status' => 'An estimate can only be Draft, Sent, Accepted or Void.',
            ]);

        expect(Invoice::count())->toBe(0);
    })->with(['partially_paid', 'paid']);

    it('saves every status that belongs to the type', function (string $type, string $status) {
        $this->post(route('invoices.store'), statusFormPayload($this, $type, $status))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('invoices', ['type' => $type, 'status' => $status]);
    })->with([
        ['invoice', 'draft'],
        ['invoice', 'sent'],
        ['invoice', 'partially_paid'],
        ['invoice', 'paid'],
        ['invoice', 'void'],
        ['estimate', 'draft'],
        ['estimate', 'sent'],
        ['estimate', 'accepted'],
        ['estimate', 'void'],
    ]);
});

describe('saving an existing document', function () {
    it('rejects Accepted on an invoice', function () {
        $invoice = createInvoiceWithItems(['status' => 'sent'], null, $this->organization, $this->customer);

        $this->put(route('invoices.update', $invoice), statusFormPayload($this, 'invoice', 'accepted'))
            ->assertSessionHasErrors('status');

        expect($invoice->fresh()->status)->toBe(InvoiceStatus::SENT);
    });

    it('rejects Paid on an estimate', function () {
        $estimate = createInvoiceWithItems(['type' => 'estimate', 'status' => 'sent'], null, $this->organization, $this->customer);

        $this->put(route('invoices.update', $estimate), statusFormPayload($this, 'estimate', 'paid'))
            ->assertSessionHasErrors('status');

        expect($estimate->fresh()->status)->toBe(InvoiceStatus::SENT);
    });

    /*
     * update() writes the posted type as well as the status. The form never
     * changes the type, but a request can, and an accepted estimate relabelled
     * as an invoice would be exactly the record this branch exists to stop.
     */
    it('does not let an accepted estimate be saved as an accepted invoice', function () {
        $estimate = createInvoiceWithItems(['type' => 'estimate', 'status' => 'accepted'], null, $this->organization, $this->customer);

        // Refused at the type: a document's type is fixed once it is saved.
        $this->put(route('invoices.update', $estimate), statusFormPayload($this, 'invoice', 'accepted'))
            ->assertSessionHasErrors('type');

        expect($estimate->fresh())
            ->type->toBe('estimate')
            ->status->toBe(InvoiceStatus::ACCEPTED);
    });
});

describe('payments', function () {
    /*
     * Recording a payment recalculates the status to Paid or Partially Paid.
     * The page offers it on invoices only, but the endpoint took it for an
     * estimate too, and left the estimate reading "Paid".
     */
    it('refuses a payment on an estimate', function () {
        $estimate = createInvoiceWithItems(['type' => 'estimate', 'status' => 'accepted'], null, $this->organization, $this->customer);

        $this->post(route('invoices.payments.store', $estimate), [
            'amount' => $estimate->total,
            'payment_date' => now()->format('Y-m-d'),
        ])->assertSessionHasErrors([
            'amount' => 'Payments can only be recorded on invoices, not estimates.',
        ]);

        expect(Payment::count())->toBe(0)
            ->and($estimate->fresh())
            ->status->toBe(InvoiceStatus::ACCEPTED)
            ->amount_paid->toBe(0);
    });
});

/*
 * Invoices saved as Accepted before this change still exist. Opening one must
 * work, and saving it must not quietly swap the status for another one the
 * user never saw.
 */
describe('an invoice saved as Accepted', function () {
    it('opens with a status worked out from its payments, and says so', function (int $amountPaid, string $expected, string $expectedLabel) {
        $invoice = createInvoiceWithItems([
            'status' => 'accepted',
            'subtotal' => 100000,
            'tax' => 0,
            'total' => 100000,
            'amount_paid' => $amountPaid,
        ], null, $this->organization, $this->customer);

        $this->get(route('invoices.edit', $invoice))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('invoice.status', 'accepted')
                ->where('statusOptions', INVOICE_STATUS_OPTIONS)
                ->where('statusCorrection', [
                    'from' => 'accepted',
                    'from_label' => 'Accepted',
                    'to' => $expected,
                    'to_label' => $expectedLabel,
                ])
            );
    })->with([
        'nothing paid' => [0, 'sent', 'Sent'],
        'part paid' => [40000, 'partially_paid', 'Partially Paid'],
        'fully paid' => [100000, 'paid', 'Paid'],
    ]);

    it('keeps its saved status until the user saves', function () {
        $invoice = createInvoiceWithItems(['status' => 'accepted'], null, $this->organization, $this->customer);

        $this->get(route('invoices.edit', $invoice))->assertOk();
        $this->get(route('invoices.show', $invoice))->assertOk();

        expect($invoice->fresh()->status)->toBe(InvoiceStatus::ACCEPTED);
    });

    it('refuses a save that posts Accepted back', function () {
        $invoice = createInvoiceWithItems(['status' => 'accepted', 'notes' => 'Original notes'], null, $this->organization, $this->customer);

        $this->put(route('invoices.update', $invoice), [
            ...statusFormPayload($this, 'invoice', 'accepted'),
            'notes' => 'Changed notes',
        ])->assertSessionHasErrors('status');

        expect($invoice->fresh())
            ->status->toBe(InvoiceStatus::ACCEPTED)
            ->notes->toBe('Original notes');
    });

    it('takes the status the form proposed once saved', function () {
        $invoice = createInvoiceWithItems(['status' => 'accepted'], null, $this->organization, $this->customer);

        $this->put(route('invoices.update', $invoice), statusFormPayload($this, 'invoice', 'sent'))
            ->assertSessionHasNoErrors();

        expect($invoice->fresh()->status)->toBe(InvoiceStatus::SENT);
    });
});

describe('an estimate saved with a paid status', function () {
    it('opens proposing Accepted', function (string $status) {
        $estimate = createInvoiceWithItems(['type' => 'estimate', 'status' => $status], null, $this->organization, $this->customer);

        $this->get(route('invoices.edit', $estimate))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('statusCorrection.from', $status)
                ->where('statusCorrection.to', 'accepted')
            );
    })->with(['partially_paid', 'paid']);
});

describe('the list status filter', function () {
    test('offers each tab the statuses its documents can have', function () {
        $this->get(route('invoices.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('statusOptionsByTab.invoice', INVOICE_STATUS_OPTIONS)
                ->where('statusOptionsByTab.estimate', ESTIMATE_STATUS_OPTIONS)
                ->where('statusOptionsByTab.all', [
                    'draft' => 'Draft',
                    'sent' => 'Sent',
                    'accepted' => 'Accepted',
                    'partially_paid' => 'Partially Paid',
                    'paid' => 'Paid',
                    'void' => 'Void',
                ])
            );
    });

    it('ignores a status the tab does not offer', function () {
        createInvoiceWithItems(['invoice_number' => 'INV-0001', 'status' => 'sent'], null, $this->organization, $this->customer);
        createInvoiceWithItems(['invoice_number' => 'INV-0002', 'status' => 'paid'], null, $this->organization, $this->customer);

        $this->get(route('invoices.index', ['type' => 'invoice', 'status' => 'accepted']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.status', null)
                ->has('invoices.data', 2)
            );
    });

    it('finds accepted estimates from the All tab', function () {
        createInvoiceWithItems(['invoice_number' => 'EST-0001', 'type' => 'estimate', 'status' => 'accepted'], null, $this->organization, $this->customer);
        createInvoiceWithItems(['invoice_number' => 'INV-0001', 'status' => 'sent'], null, $this->organization, $this->customer);

        $this->get(route('invoices.index', ['status' => 'accepted']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.status', 'accepted')
                ->has('invoices.data', 1)
                ->where('invoices.data.0.invoice_number', 'EST-0001')
            );
    });
});

describe('the dashboard', function () {
    test('breaks invoices down by invoice statuses only', function () {
        createInvoiceWithItems(['status' => 'sent', 'issued_at' => now()], null, $this->organization, $this->customer);
        createInvoiceWithItems(['type' => 'estimate', 'status' => 'accepted', 'issued_at' => now()], null, $this->organization, $this->customer);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('statusBreakdown', fn ($rows) => collect($rows)->pluck('status')->all()
                    === ['draft', 'sent', 'partially_paid', 'paid', 'void'])
                ->where('estimateStats.accepted', 1)
            );
    });

    test('still counts an invoice saved as Accepted, so the breakdown adds up', function () {
        createInvoiceWithItems(['status' => 'accepted', 'issued_at' => now()], null, $this->organization, $this->customer);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('statusBreakdown', fn ($rows) => collect($rows)->firstWhere('status', 'accepted')['count'] === 1)
                ->where('estimateStats.accepted', 0)
            );
    });
});
