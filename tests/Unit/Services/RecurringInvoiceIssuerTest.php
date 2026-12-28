<?php

use App\Enums\EmailDeliveryStatus;
use App\Enums\EmailTemplateType;
use App\Enums\InvoiceStatus;
use App\Enums\OccurrenceReason;
use App\Enums\OccurrenceStatus;
use App\Enums\RecurringDeliveryMode;
use App\Enums\RecurringIssueOutcome;
use App\Exceptions\ExchangeRateUnavailable;
use App\Jobs\SendDocumentEmail;
use App\Models\Customer;
use App\Models\EmailDelivery;
use App\Models\EmailTemplate;
use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Models\InvoiceNumberingSeries;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceItem;
use App\Models\RecurringInvoiceOccurrence;
use App\Services\InvoiceCreator;
use App\Services\RecurringInvoiceGuard;
use App\Services\RecurringInvoiceIssuer;
use App\ValueObjects\ContactCollection;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;

/*
 * Run signed out with two organizations, the way the scheduled run works.
 * OrganizationScope filters nothing without a signed-in user, so these only
 * pass if the issuer and its guard keep organizations apart by the ids they
 * are given. The other organization is set up to be picked by any lookup that
 * forgets to filter: its series and template were created first.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-01 02:30:00'));

    Http::preventStrayRequests();

    $this->otherOrganization = createOrganizationWithLocation([], ['tax_id' => '29AAACB1234C1Z5', 'state' => 'Karnataka']);
    $this->otherCustomer = createCustomerWithLocation([
        'emails' => new ContactCollection([['name' => 'Theirs', 'email' => 'accounts@other.test']]),
    ], [], $this->otherOrganization);
    $this->otherSeries = createNumberingSeries(['prefix' => 'OTH', 'current_number' => 40, 'is_default' => true], $this->otherOrganization);
    EmailTemplate::create([
        'organization_id' => $this->otherOrganization->id,
        'template_type' => EmailTemplateType::InvoiceInitial,
        'subject' => 'Other organization subject',
        'body' => 'Other organization body',
    ]);

    $this->organization = createOrganizationWithLocation([], ['tax_id' => '27ABCDE1234F1Z5', 'state' => 'Maharashtra']);
    $this->customer = createCustomerWithLocation([
        'currency' => 'INR',
        'place_of_supply' => '27',
        'emails' => new ContactCollection([['name' => 'Accounts', 'email' => 'accounts@acme.test']]),
    ], ['state' => 'Maharashtra'], $this->organization);
    $this->series = createNumberingSeries(['prefix' => 'RET', 'current_number' => 7, 'is_default' => true], $this->organization);
    $this->user = $this->organization->owner;

    expect(auth()->check())->toBeFalse();

    $this->issuer = app(RecurringInvoiceIssuer::class);

    // A profile on the organization's customer, with its tax context taken
    // as the form will take it on save.
    $this->profile = function (array $attributes = [], array $items = [[]]): RecurringInvoice {
        $profile = RecurringInvoice::factory()->create(array_merge([
            'organization_id' => $this->organization->id,
            'customer_id' => $this->customer->id,
        ], $attributes));

        foreach ($items as $position => $item) {
            RecurringInvoiceItem::factory()->for($profile)->create(['position' => $position, ...$item]);
        }

        $profile->update(['context_snapshot' => app(RecurringInvoiceGuard::class)->captureContext($profile)]);

        return $profile->fresh();
    };

    $this->assertNothingIssued = function (): void {
        expect(Invoice::withoutGlobalScopes()->count())->toBe(0)
            ->and(EmailDelivery::withoutGlobalScopes()->count())->toBe(0)
            ->and($this->series->fresh()->current_number)->toBe(7)
            ->and($this->otherSeries->fresh()->current_number)->toBe(40);
    };
});

describe('issuing', function () {
    it('creates the draft invoice the profile describes, linked to its cycle', function () {
        $profile = ($this->profile)([
            'subject' => 'Retainer for {month} {year}',
            'notes' => 'Covers {period}',
            'terms' => 'Pay within {year}',
            'order_number' => 'PO-17',
            'place_of_supply' => '27',
            'tds_rate' => 1000,
            'tds_section' => '194J',
            'payment_terms_days' => 15,
        ], [['description' => 'Retainer for {period_start} to {period_end}', 'sac_code' => '998311', 'quantity' => 1, 'unit_price' => 100000, 'tax_rate' => 1800]]);

        $result = $this->issuer->issueNow($this->organization->id, $profile->id, 0, $this->user->id);

        expect($result->outcome)->toBe(RecurringIssueOutcome::Issued);

        $invoice = Invoice::withoutGlobalScopes()->sole();
        expect($invoice)
            ->organization_id->toBe($this->organization->id)
            ->invoice_number->toBe('RET-0008')
            ->invoice_numbering_series_id->toBe($this->series->id)
            ->status->toBe(InvoiceStatus::DRAFT)
            ->issued_at->toDateTimeString()->toBe('2027-01-01 00:00:00')
            ->due_at->toDateTimeString()->toBe('2027-01-16 00:00:00')
            ->currency->value->toBe('INR')
            ->exchange_rate->toBe('1.000000')
            ->place_of_supply->toBe('27')
            ->subject->toBe('Retainer for January 2027')
            ->notes->toBe('Covers 1 Jan 2027 – 31 Jan 2027')
            ->terms->toBe('Pay within 2027')
            ->order_number->toBe('PO-17')
            ->subtotal->toBe(100000)
            ->tax->toBe(18000)
            ->tds_amount->toBe(10000)
            ->tds_section->toBe('194J')
            ->total->toBe(108000)
            ->tax_breakdown->toBe(['CGST @ (9%)' => 9000, 'SGST @ (9%)' => 9000])
            ->recurring_invoice_id->toBe($profile->id)
            ->and($invoice->items->sole()->description)->toBe('Retainer for 1 Jan 2027 to 31 Jan 2027');

        expect($result->occurrence->fresh())
            ->status->toBe(OccurrenceStatus::Issued)
            ->invoice_id->toBe($invoice->id)
            ->occurrence_index->toBe(0)
            ->scheduled_on->toDateString()->toBe('2027-01-01')
            ->period_start->toDateString()->toBe('2027-01-01')
            ->period_end->toDateString()->toBe('2027-01-31')
            ->resolved_by->toBe($this->user->id);

        expect($profile->fresh())
            ->next_occurrence_index->toBe(1)
            ->next_occurrence_on->toDateString()->toBe('2027-02-01')
            ->and($this->series->fresh()->current_number)->toBe(8)
            ->and($this->otherSeries->fresh()->current_number)->toBe(40);
    });

    it('converts a foreign-currency export at the issue date\'s rate, with IGST and no place of supply', function () {
        ExchangeRate::insert([
            ['date' => '2027-01-01', 'base' => 'USD', 'quote' => 'INR', 'rate' => 96.0, 'created_at' => now(), 'updated_at' => now()],
            ['date' => '2027-01-01', 'base' => 'USD', 'quote' => 'AED', 'rate' => 3.6725, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->customer->update(['currency' => 'AED', 'gst_treatment' => 'overseas', 'place_of_supply' => null]);
        $this->customer->primaryLocation->update(['country' => 'AE', 'state' => 'Dubai']);
        $profile = ($this->profile)(['place_of_supply' => null]);

        $this->issuer->issueNow($this->organization->id, $profile->id, 0, $this->user->id);

        expect(Invoice::withoutGlobalScopes()->sole())
            ->currency->value->toBe('AED')
            ->exchange_rate->toBe('26.140231')
            ->place_of_supply->toBeNull()
            ->tax_breakdown->toBe(['IGST @ (18%)' => 18000]);
    });

    it('emails an auto-send invoice once, and only after the transaction commits', function () {
        Queue::fake([SendDocumentEmail::class]);
        $profile = ($this->profile)(['delivery_mode' => RecurringDeliveryMode::AutoSend]);

        $result = DB::transaction(function () use ($profile) {
            $result = $this->issuer->issueDue($this->organization->id, $profile->id);

            expect(Queue::pushed(SendDocumentEmail::class))->toHaveCount(0);

            return $result;
        });

        $delivery = EmailDelivery::withoutGlobalScopes()->sole();
        expect($delivery)
            ->invoice_id->toBe($result->invoice->id)
            ->status->toBe(EmailDeliveryStatus::QUEUED)
            ->template_type->toBe(EmailTemplateType::InvoiceInitial)
            ->recipients->toBe(['accounts@acme.test']);

        expect($result->occurrence->fresh())
            ->email_delivery_id->toBe($delivery->id)
            ->email_dispatched_at->not->toBeNull();

        $pushed = Queue::pushed(SendDocumentEmail::class);
        expect($pushed)->toHaveCount(1)
            ->and($pushed->first()->delivery->id)->toBe($delivery->id)
            ->and($pushed->first()->mailable->recipients->getEmails())->toBe(['accounts@acme.test'])
            ->and($pushed->first()->mailable->customSubject)->not->toContain('Other organization');
    });

    it('emails nothing when the surrounding transaction rolls back', function () {
        Queue::fake([SendDocumentEmail::class]);
        $profile = ($this->profile)(['delivery_mode' => RecurringDeliveryMode::AutoSend]);

        try {
            DB::transaction(function () use ($profile) {
                $this->issuer->issueDue($this->organization->id, $profile->id);

                throw new RuntimeException('Rolled back after the delivery was written.');
            });
        } catch (RuntimeException) {
        }

        Queue::assertNothingPushed();
        ($this->assertNothingIssued)();
    });

    it('never emails an invoice a person issues, even on an auto-send profile', function () {
        Queue::fake([SendDocumentEmail::class]);
        $profile = ($this->profile)(['delivery_mode' => RecurringDeliveryMode::AutoSend]);

        $this->issuer->issueNow($this->organization->id, $profile->id, 0, $this->user->id);

        Queue::assertNothingPushed();
        expect(EmailDelivery::withoutGlobalScopes()->count())->toBe(0);
    });

    it('leaves an ask-me-first profile to the owner on the scheduled run', function () {
        $profile = ($this->profile)(['delivery_mode' => RecurringDeliveryMode::Review]);

        $result = $this->issuer->issueDue($this->organization->id, $profile->id);

        expect($result->outcome)->toBe(RecurringIssueOutcome::Unavailable)
            ->and($profile->fresh()->next_occurrence_index)->toBe(0);
        ($this->assertNothingIssued)();
    });

    it('does not issue a cycle before its date on the scheduled run', function () {
        $profile = ($this->profile)(['delivery_mode' => RecurringDeliveryMode::AutoSend, 'anchor_on' => '2027-01-02', 'next_occurrence_on' => '2027-01-02']);

        expect($this->issuer->issueDue($this->organization->id, $profile->id)->outcome)->toBe(RecurringIssueOutcome::Unavailable);
        ($this->assertNothingIssued)();
    });

    it('fetches a missing exchange rate before taking the profile lock', function () {
        $levelsDuringFetch = [];
        Http::fake(['api.frankfurter.dev/v2/rates*' => function () use (&$levelsDuringFetch) {
            $levelsDuringFetch[] = DB::transactionLevel();

            return Http::response([
                ['date' => '2027-01-01', 'base' => 'USD', 'quote' => 'INR', 'rate' => 96.0],
                ['date' => '2027-01-01', 'base' => 'USD', 'quote' => 'AED', 'rate' => 3.6725],
            ]);
        }]);
        $this->customer->update(['currency' => 'AED', 'gst_treatment' => 'overseas', 'place_of_supply' => null]);
        $profile = ($this->profile)(['place_of_supply' => null]);
        $levelOutside = DB::transactionLevel();

        $result = $this->issuer->issueNow($this->organization->id, $profile->id, 0, $this->user->id);

        expect($levelsDuringFetch)->toBe([$levelOutside])
            ->and($result->invoice->exchange_rate)->toBe('26.140231');
    });

    it('mints no number and writes nothing when the exchange rate is not yet available', function () {
        Http::fake(['api.frankfurter.dev/*' => Http::response([], 500)]);
        $this->customer->update(['currency' => 'AED', 'gst_treatment' => 'overseas', 'place_of_supply' => null]);
        $profile = ($this->profile)(['place_of_supply' => null, 'delivery_mode' => RecurringDeliveryMode::AutoSend]);

        expect(fn () => $this->issuer->issueDue($this->organization->id, $profile->id))
            ->toThrow(ExchangeRateUnavailable::class);

        ($this->assertNothingIssued)();
        expect(RecurringInvoiceOccurrence::withoutGlobalScopes()->count())->toBe(0)
            ->and($profile->fresh()->next_occurrence_index)->toBe(0);
    });
});

describe('guards', function () {
    it('sends the cycle to review with no invoice and an unchanged counter', function (Closure $break, OccurrenceReason $reason) {
        Queue::fake([SendDocumentEmail::class]);
        $profile = ($this->profile)(['delivery_mode' => RecurringDeliveryMode::AutoSend]);
        $break->call($this, $profile);

        $result = $this->issuer->issueDue($this->organization->id, $profile->id);

        expect($result->outcome)->toBe(RecurringIssueOutcome::NeedsReview)
            ->and($result->occurrence->fresh())
            ->status->toBe(OccurrenceStatus::NeedsReview)
            ->reason->toBe($reason)
            ->invoice_id->toBeNull()
            ->attempts->toBe(1);
        ($this->assertNothingIssued)();
        Queue::assertNothingPushed();
        // The cycle is recorded, so the schedule moves on to the next one.
        expect($profile->fresh()->next_occurrence_index)->toBe(1);
    })->with([
        'archived organization' => [fn () => $this->organization->delete(), OccurrenceReason::OrganizationIncomplete],
        'organization setup incomplete' => [fn () => $this->organization->update(['setup_completed_at' => null]), OccurrenceReason::OrganizationIncomplete],
        'archived organization location' => [fn () => $this->organization->primaryLocation->delete(), OccurrenceReason::OrganizationLocationArchived],
        'archived customer' => [fn () => $this->customer->delete(), OccurrenceReason::CustomerArchived],
        'archived billing address' => [fn () => $this->customer->primaryLocation->delete(), OccurrenceReason::CustomerLocationArchived],
        'archived shipping address' => [function (RecurringInvoice $profile) {
            $shipping = createLocation(Customer::class, $this->customer->id, ['state' => 'Maharashtra']);
            $profile->update(['customer_shipping_location_id' => $shipping->id]);
            $shipping->delete();
        }, OccurrenceReason::CustomerLocationArchived],
        '{fy} without a financial year' => [function (RecurringInvoice $profile) {
            $profile->update(['subject' => 'Retainer, {quarter} {fy}']);
            $this->organization->update(['financial_year_type' => null]);
        }, OccurrenceReason::FinancialYearMissing],
        'inactive pinned series' => [function (RecurringInvoice $profile) {
            $profile->update(['invoice_numbering_series_id' => $this->series->id]);
            $this->series->update(['is_active' => false]);
        }, OccurrenceReason::NumberingUnavailable],
        'no active series to number from' => [fn () => $this->series->update(['is_active' => false]), OccurrenceReason::NumberingUnavailable],
        'FY pattern without a financial year' => [function () {
            $this->series->update(['format_pattern' => '{PREFIX}-{FY:2}{SEQUENCE:3}']);
            $this->organization->update(['financial_year_type' => null]);
        }, OccurrenceReason::NumberingUnavailable],
        'supplier GSTIN moved state' => [fn () => $this->organization->primaryLocation->update(['tax_id' => '29ABCDE1234F1Z5']), OccurrenceReason::TaxContextChanged],
        'customer place of supply changed' => [fn () => $this->customer->update(['place_of_supply' => '29']), OccurrenceReason::TaxContextChanged],
        'customer became overseas' => [fn () => $this->customer->update(['gst_treatment' => 'overseas']), OccurrenceReason::TaxContextChanged],
        'customer currency changed' => [fn () => $this->customer->update(['currency' => 'USD']), OccurrenceReason::TaxContextChanged],
        'billing address moved state' => [fn () => $this->customer->primaryLocation->update(['state' => 'Karnataka']), OccurrenceReason::TaxContextChanged],
        'customer GSTIN changed on a profile with no place of supply' => [function (RecurringInvoice $profile) {
            // With no place of supply, the GST split falls back to the customer's GSTIN.
            $profile->update(['place_of_supply' => null]);
            $this->customer->primaryLocation->update(['tax_id' => '29AAACB1234C1Z5']);
        }, OccurrenceReason::TaxContextChanged],
        'a location series now numbers instead' => [fn () => createNumberingSeries([
            'prefix' => 'MUM',
            'location_id' => $this->organization->primary_location_id,
        ], $this->organization), OccurrenceReason::TaxContextChanged],
        'recipient no longer on the customer' => [fn () => $this->customer->update([
            'emails' => new ContactCollection([['name' => 'New', 'email' => 'finance@acme.test']]),
        ]), OccurrenceReason::RecipientsChanged],
        'no recipients' => [fn (RecurringInvoice $profile) => $profile->update(['email_recipients' => []]), OccurrenceReason::NoRecipients],
        'catalog rate withdrawn since saving' => [function (RecurringInvoice $profile) {
            // Saved when GST 12% was still in the catalog.
            $profile->items()->update(['tax_rate' => 1200]);
            $profile->update(['context_snapshot' => [...$profile->context_snapshot->toArray(), 'catalog_rates' => [1200]]]);
        }, OccurrenceReason::RateChanged],
        'rendered subject too long for an invoice' => [fn (RecurringInvoice $profile) => $profile->update([
            'subject' => str_repeat('a', 240).' {period}',
        ]), OccurrenceReason::TextTooLong],
    ]);

    it('shows what changed, before and after, when the tax context moved', function () {
        $profile = ($this->profile)();
        $this->customer->update(['place_of_supply' => '29']);

        $result = $this->issuer->issueNow($this->organization->id, $profile->id, 0, $this->user->id);

        // toEqual, not toBe: MySQL's JSON type stores keys in its own order.
        expect($result->occurrence->fresh()->reason_detail)->toEqual([
            'changes' => ['place_of_supply' => ['before' => '27', 'after' => '29']],
        ]);
    });

    it('records a series deleted mid-issue as a numbering problem, not an archived location', function () {
        $profile = ($this->profile)();
        $this->partialMock(InvoiceCreator::class, function (MockInterface $creator) {
            $creator->shouldReceive('resolveExchangeRate')->andReturn(1.0);
            $creator->shouldReceive('create')
                ->andThrow((new ModelNotFoundException)->setModel(InvoiceNumberingSeries::class, [999]));
        });

        $result = app(RecurringInvoiceIssuer::class)->issueNow($this->organization->id, $profile->id, 0, $this->user->id);

        expect($result->outcome)->toBe(RecurringIssueOutcome::NeedsReview)
            ->and($result->occurrence->fresh())
            ->status->toBe(OccurrenceStatus::NeedsReview)
            ->reason->toBe(OccurrenceReason::NumberingUnavailable)
            ->invoice_id->toBeNull();
        ($this->assertNothingIssued)();
    });

    it('names the address that dropped off the customer', function () {
        $profile = ($this->profile)([
            'delivery_mode' => RecurringDeliveryMode::AutoSend,
            'email_recipients' => [
                ['email' => 'Accounts@acme.test', 'checked' => true],
                ['email' => 'old-cfo@acme.test', 'checked' => true],
                ['email' => 'unticked@acme.test', 'checked' => false],
            ],
        ]);

        $result = $this->issuer->issueDue($this->organization->id, $profile->id);

        expect($result->occurrence->fresh())
            ->reason->toBe(OccurrenceReason::RecipientsChanged)
            ->reason_detail->toBe(['dropped' => ['old-cfo@acme.test']]);
    });

    it('lets a person issue what auto-send held back, since a manual issue sends nothing', function (Closure $hold, OccurrenceReason $reason) {
        $profile = ($this->profile)(['delivery_mode' => RecurringDeliveryMode::AutoSend]);
        $hold->call($this, $profile);
        $held = $this->issuer->issueDue($this->organization->id, $profile->id);
        expect($held->occurrence->reason)->toBe($reason);

        $result = $this->issuer->issueOccurrence($this->organization->id, $held->occurrence->id, $this->user->id);

        expect($result->outcome)->toBe(RecurringIssueOutcome::Issued)
            ->and($result->occurrence->fresh()->status)->toBe(OccurrenceStatus::Issued);
    })->with([
        'recipient dropped' => [fn () => $this->customer->update([
            'emails' => new ContactCollection([['name' => 'New', 'email' => 'finance@acme.test']]),
        ]), OccurrenceReason::RecipientsChanged],
        'catalog rate withdrawn' => [function (RecurringInvoice $profile) {
            $profile->items()->update(['tax_rate' => 1200]);
            $profile->update(['context_snapshot' => [...$profile->context_snapshot->toArray(), 'catalog_rates' => [1200]]]);
        }, OccurrenceReason::RateChanged],
    ]);
});

describe('issuing twice', function () {
    it('issues a due cycle once however often the run asks', function () {
        Queue::fake([SendDocumentEmail::class]);
        $profile = ($this->profile)(['delivery_mode' => RecurringDeliveryMode::AutoSend]);

        $first = $this->issuer->issueDue($this->organization->id, $profile->id);
        $second = $this->issuer->issueDue($this->organization->id, $profile->id);

        expect($first->outcome)->toBe(RecurringIssueOutcome::Issued)
            ->and($second->outcome)->toBe(RecurringIssueOutcome::Unavailable)
            ->and(Invoice::withoutGlobalScopes()->count())->toBe(1)
            ->and($this->series->fresh()->current_number)->toBe(8)
            ->and(Queue::pushed(SendDocumentEmail::class))->toHaveCount(1);
    });

    it('issues a reviewed cycle once however often Issue is tapped', function () {
        $profile = ($this->profile)();
        $occurrence = RecurringInvoiceOccurrence::factory()->for($profile)->create();
        $profile->update(['next_occurrence_index' => 1, 'next_occurrence_on' => '2027-02-01']);

        $first = $this->issuer->issueOccurrence($this->organization->id, $occurrence->id, $this->user->id);
        $second = $this->issuer->issueOccurrence($this->organization->id, $occurrence->id, $this->user->id);

        expect($first->outcome)->toBe(RecurringIssueOutcome::Issued)
            ->and($second->outcome)->toBe(RecurringIssueOutcome::AlreadyRecorded)
            ->and($second->invoice)->toBeNull()
            ->and(Invoice::withoutGlobalScopes()->count())->toBe(1)
            ->and($this->series->fresh()->current_number)->toBe(8);
    });

    it('treats a second "Issue now" for the same cycle as the first', function () {
        $profile = ($this->profile)();

        $this->issuer->issueNow($this->organization->id, $profile->id, 0, $this->user->id);
        $second = $this->issuer->issueNow($this->organization->id, $profile->id, 0, $this->user->id);

        expect($second->outcome)->toBe(RecurringIssueOutcome::AlreadyRecorded)
            ->and($second->occurrence->occurrence_index)->toBe(0)
            ->and(Invoice::withoutGlobalScopes()->count())->toBe(1)
            ->and($profile->fresh()->next_occurrence_index)->toBe(1);
    });

    it('does not issue a date again on the run after "Issue now" took it', function () {
        Queue::fake([SendDocumentEmail::class]);
        $profile = ($this->profile)(['delivery_mode' => RecurringDeliveryMode::AutoSend]);

        $this->issuer->issueNow($this->organization->id, $profile->id, 0, $this->user->id);
        $run = $this->issuer->issueDue($this->organization->id, $profile->id);

        expect($run->outcome)->toBe(RecurringIssueOutcome::Unavailable)
            ->and(Invoice::withoutGlobalScopes()->count())->toBe(1);
        Queue::assertNothingPushed();
    });

    it('never issues over a cycle waiting for a person', function () {
        $profile = ($this->profile)(['delivery_mode' => RecurringDeliveryMode::AutoSend]);
        RecurringInvoiceOccurrence::factory()->for($profile)->create();

        $result = $this->issuer->issueDue($this->organization->id, $profile->id);

        expect($result->outcome)->toBe(RecurringIssueOutcome::AlreadyRecorded)
            ->and($profile->fresh()->next_occurrence_index)->toBe(1);
        ($this->assertNothingIssued)();
    });
});

it('rolls over to the new financial year\'s numbers and still names March in arrears on 1 April', function () {
    Queue::fake([SendDocumentEmail::class]);
    $this->travelTo(CarbonImmutable::parse('2027-04-01 02:30:00'));
    $this->series->update([
        'prefix' => 'INV',
        'format_pattern' => '{PREFIX}-{FY:2}{SEQUENCE:3}',
        'reset_frequency' => 'financial_year',
        'current_number' => 57,
        'last_reset_at' => '2026-04-01 00:00:00',
    ]);
    $profile = ($this->profile)([
        'delivery_mode' => RecurringDeliveryMode::AutoSend,
        'billing_timing' => 'arrears',
        'subject' => '{month} services, {quarter} {fy}',
        'next_occurrence_index' => 3,
        'next_occurrence_on' => '2027-04-01',
    ]);

    $result = $this->issuer->issueDue($this->organization->id, $profile->id);

    expect($result->invoice->fresh())
        ->invoice_number->toBe('INV-27001')
        ->issued_at->toDateString()->toBe('2027-04-01')
        ->subject->toBe('March services, Q4 FY 2026-27');
});

describe('organizations', function () {
    it('will not issue another organization\'s profile', function () {
        $theirs = RecurringInvoice::factory()->autoSend()->create([
            'organization_id' => $this->otherOrganization->id,
            'customer_id' => $this->otherCustomer->id,
        ]);

        $due = $this->issuer->issueDue($this->organization->id, $theirs->id);
        $now = $this->issuer->issueNow($this->organization->id, $theirs->id, 0, $this->user->id);

        expect($due->outcome)->toBe(RecurringIssueOutcome::Unavailable)
            ->and($now->outcome)->toBe(RecurringIssueOutcome::Unavailable)
            ->and($theirs->fresh()->next_occurrence_index)->toBe(0);
        ($this->assertNothingIssued)();
    });

    it('will not issue another organization\'s cycle', function () {
        $theirs = RecurringInvoice::factory()->create([
            'organization_id' => $this->otherOrganization->id,
            'customer_id' => $this->otherCustomer->id,
        ]);
        $occurrence = RecurringInvoiceOccurrence::factory()->for($theirs)->create();

        $result = $this->issuer->issueOccurrence($this->organization->id, $occurrence->id, $this->user->id);

        expect($result->outcome)->toBe(RecurringIssueOutcome::Unavailable)
            ->and($occurrence->fresh()->status)->toBe(OccurrenceStatus::NeedsReview);
        ($this->assertNothingIssued)();
    });

    it('never reaches another organization\'s customer, address or series through a profile', function (Closure $tamper, OccurrenceReason $reason) {
        $profile = ($this->profile)();
        $tamper->call($this, $profile);

        $result = $this->issuer->issueNow($this->organization->id, $profile->id, 0, $this->user->id);

        expect($result->occurrence->fresh()->reason)->toBe($reason);
        ($this->assertNothingIssued)();
    })->with([
        'their customer' => [fn (RecurringInvoice $profile) => $profile->update(['customer_id' => $this->otherCustomer->id]), OccurrenceReason::CustomerArchived],
        'their customer\'s address' => [fn (RecurringInvoice $profile) => $profile->update(['customer_location_id' => $this->otherCustomer->primary_location_id]), OccurrenceReason::CustomerLocationArchived],
        'their organization location' => [fn (RecurringInvoice $profile) => $profile->update(['organization_location_id' => $this->otherOrganization->primary_location_id]), OccurrenceReason::OrganizationLocationArchived],
        'their series' => [fn (RecurringInvoice $profile) => $profile->update(['invoice_numbering_series_id' => $this->otherSeries->id]), OccurrenceReason::NumberingUnavailable],
    ]);
});
