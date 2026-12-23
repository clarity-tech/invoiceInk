<?php

namespace App\Services;

use App\Enums\EmailDeliveryStatus;
use App\Enums\EmailTemplateType;
use App\Enums\InvoiceStatus;
use App\Enums\NumberingMode;
use App\Enums\OccurrenceReason;
use App\Enums\OccurrenceStatus;
use App\Exceptions\ExchangeRateUnavailable;
use App\Exceptions\InvoiceNumberUnavailable;
use App\Exceptions\RecurringIssueRefused;
use App\Jobs\SendDocumentEmail;
use App\Mail\DocumentMailer;
use App\Mail\Templates\EmailTemplateService;
use App\Models\Customer;
use App\Models\EmailDelivery;
use App\Models\Invoice;
use App\Models\InvoiceNumberingSeries;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceItem;
use App\Models\RecurringInvoiceOccurrence;
use App\Models\Scopes\OrganizationScope;
use App\ValueObjects\BillingPeriod;
use App\ValueObjects\ContactCollection;
use App\ValueObjects\InvoiceInput;
use App\ValueObjects\InvoiceLineInput;
use App\ValueObjects\RecurringGuardFailure;
use App\ValueObjects\RecurringIssueResult;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns one cycle of a recurring profile into an invoice, or into a cycle
 * waiting for review, without ever leaving a duplicate, a gap in the series
 * or a half-built invoice behind.
 *
 * Each call runs in one transaction that starts by locking the profile row,
 * so a scheduled run, a job retry, a double click and an "Issue now" queue
 * behind each other. Under the lock it re-reads the profile and the cycle, and
 * a cycle already issued or skipped is left alone. Then, in order:
 *
 * 1. Every check that can fail runs before a number exists: the guard, and
 *    the placeholders rendered for the cycle's billing period.
 * 2. {@see InvoiceCreator} creates the invoice in strict numbering from the
 *    series resolved by id. The returned series and currency are verified;
 *    any mismatch rolls the invoice and its number back.
 * 3. The cycle is linked to the invoice and the invoice to the profile, and
 *    the schedule moves on, in the same transaction, which commits at once.
 *
 * A refusal records the cycle as needing review, with its reason, and no
 * invoice. A retryable failure (no exchange rate yet, a numbering lock
 * timeout, any database error) rolls everything back, writes nothing and is
 * rethrown, so the caller can retry later.
 *
 * Only the scheduled run of an auto-send profile emails. It creates the
 * delivery record inside the transaction and dispatches the email after the
 * commit, so a rollback never emails a customer about an invoice that does
 * not exist. A person issuing by hand never emails.
 *
 * On numbering races: the numbering service re-reads the series counter with
 * a row lock that lasts until this transaction commits, so a concurrent save
 * from the same series waits for it instead of reading a stale counter. The
 * invoices table's unique (organization, number, type) index is the backstop;
 * a violation surfaces here as a QueryException, which is retryable. Keeping
 * the span between the mint and the commit short keeps that wait brief.
 */
class RecurringInvoiceIssuer
{
    public function __construct(
        private readonly InvoiceCreator $creator,
        private readonly RecurringInvoiceGuard $guard,
        private readonly RecurringPlaceholderRenderer $renderer,
        private readonly EmailTemplateService $emailTemplates,
    ) {}

    /**
     * The scheduled run: issue an auto-send profile's next cycle once it is
     * due, and email it. Grace windows and ask-me-first profiles are the
     * runner's business; this refuses anything that is not auto-send.
     *
     * @throws ExchangeRateUnavailable|LockTimeoutException|QueryException retryable; nothing was written
     */
    public function issueDue(int $organizationId, int $recurringInvoiceId, ?CarbonImmutable $today = null): RecurringIssueResult
    {
        return $this->issueNextCycle($organizationId, $recurringInvoiceId, deliver: true, resolvedBy: null, dueBy: $today ?? self::today(), expectedIndex: null);
    }

    /**
     * "Issue now": a person issues the next cycle early. The cycle keeps its
     * scheduled date and the schedule moves past it, so the scheduled run
     * never issues that date again. Never emails.
     *
     * $occurrenceIndex is the cycle the person was shown. If the schedule has
     * moved past it (a double click, or a run got there first), that cycle is
     * reported instead of the next one being issued too.
     *
     * @throws ExchangeRateUnavailable|LockTimeoutException|QueryException retryable; nothing was written
     */
    public function issueNow(int $organizationId, int $recurringInvoiceId, int $occurrenceIndex, int $userId): RecurringIssueResult
    {
        return $this->issueNextCycle($organizationId, $recurringInvoiceId, deliver: false, resolvedBy: $userId, dueBy: null, expectedIndex: $occurrenceIndex);
    }

    /**
     * A person taps Issue on a cycle waiting for review or a retry. Works on
     * a paused or ended profile too, since the cycle was due before. Never
     * emails.
     *
     * @throws ExchangeRateUnavailable|LockTimeoutException|QueryException retryable; nothing was written
     */
    public function issueOccurrence(int $organizationId, int $occurrenceId, int $userId): RecurringIssueResult
    {
        $profileId = RecurringInvoiceOccurrence::withoutGlobalScope(OrganizationScope::class)
            ->forOrganization($organizationId)
            ->whereKey($occurrenceId)
            ->value('recurring_invoice_id');

        if ($profileId === null) {
            return RecurringIssueResult::unavailable();
        }

        $this->warmExchangeRate($organizationId, $profileId);

        return DB::transaction(function () use ($organizationId, $occurrenceId, $profileId, $userId) {
            $profile = RecurringInvoice::lockedForOrganization($organizationId, $profileId);

            // Re-read under the lock: another request may have decided it meanwhile.
            $occurrence = $profile ? RecurringInvoiceOccurrence::withoutGlobalScope(OrganizationScope::class)
                ->forOrganization($organizationId)
                ->whereKey($occurrenceId)
                ->lockForUpdate()
                ->first() : null;

            if ($profile === null || $occurrence === null) {
                return RecurringIssueResult::unavailable();
            }

            if (! $occurrence->status->isOpen()) {
                return RecurringIssueResult::alreadyRecorded($occurrence);
            }

            return $this->decide($profile, $occurrence, deliver: false, resolvedBy: $userId);
        });
    }

    /**
     * Queue the email for an issued auto-send cycle whose delivery exists but
     * was never dispatched, then mark it dispatched. Runs after the issuing
     * transaction commits; the runner can call it again for a dispatch that
     * never happened. Returns whether a job was queued.
     */
    public function dispatchEmail(RecurringInvoiceOccurrence $occurrence): bool
    {
        $delivery = EmailDelivery::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $occurrence->organization_id)
            ->find($occurrence->email_delivery_id);

        $invoice = Invoice::withoutGlobalScope(OrganizationScope::class)
            ->forOrganization($occurrence->organization_id)
            ->find($occurrence->invoice_id);

        if ($delivery === null || $invoice === null || $delivery->status !== EmailDeliveryStatus::QUEUED) {
            return false;
        }

        $mailable = new DocumentMailer(
            invoice: $invoice,
            recipients: new ContactCollection($delivery->recipients),
            customSubject: $this->emailTemplates->render($invoice, EmailTemplateType::InvoiceInitial)['subject'],
            attachPdf: (bool) config('app.invoice_email.attach_pdf'),
            includeViewOnlineButton: (bool) config('app.invoice_email.include_view_online_button'),
        );

        SendDocumentEmail::dispatch($delivery, $mailable)->afterCommit();

        $occurrence->forceFill(['email_dispatched_at' => now()])->save();

        return true;
    }

    /**
     * Issue dates are the UTC date the invoice is created, at midnight, as
     * the invoice form stores them. Numbering also reads today, so the number
     * and the date agree, including across 1 April.
     */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfDay();
    }

    private function issueNextCycle(int $organizationId, int $recurringInvoiceId, bool $deliver, ?int $resolvedBy, ?CarbonImmutable $dueBy, ?int $expectedIndex): RecurringIssueResult
    {
        $this->warmExchangeRate($organizationId, $recurringInvoiceId);

        return DB::transaction(function () use ($organizationId, $recurringInvoiceId, $deliver, $resolvedBy, $dueBy, $expectedIndex) {
            $profile = RecurringInvoice::lockedForOrganization($organizationId, $recurringInvoiceId);

            if ($profile !== null && $expectedIndex !== null && $expectedIndex !== $profile->next_occurrence_index) {
                $shown = $profile->occurrenceAt($expectedIndex);

                return $shown ? RecurringIssueResult::alreadyRecorded($shown) : RecurringIssueResult::unavailable();
            }

            if ($profile === null || ! $profile->isActive() || $profile->next_occurrence_on === null) {
                return RecurringIssueResult::unavailable();
            }

            if ($deliver && ! $profile->autoSends()) {
                return RecurringIssueResult::unavailable();
            }

            if ($dueBy !== null && $profile->next_occurrence_on->gt($dueBy)) {
                return RecurringIssueResult::unavailable();
            }

            $index = $profile->next_occurrence_index;
            $occurrence = $profile->occurrenceAt($index);

            // Issued or skipped already: nothing to do but make sure the
            // schedule is past it. A cycle waiting for a person is theirs; the
            // run never issues over it. A pending retry is picked up again.
            if ($occurrence !== null) {
                $waitsForPerson = $occurrence->status === OccurrenceStatus::NeedsReview;

                if (! $occurrence->status->isOpen() || ($waitsForPerson && $deliver)) {
                    $profile->advancePast($index);

                    return RecurringIssueResult::alreadyRecorded($occurrence);
                }
            }

            return $this->decide($profile, $occurrence ?? $profile->newOccurrenceFor($index), $deliver, $resolvedBy);
        });
    }

    /**
     * Look up today's exchange rate before taking the profile lock. A missing
     * rate is fetched over HTTP, which should neither hold the lock nor sit
     * between this transaction's first read and its mint: a number committed
     * by someone else meanwhile is invisible to that read, and the insert then
     * fails on the unique index. The creator reads the stored rate again under
     * the lock; if there is still none it throws there, before any number.
     */
    private function warmExchangeRate(int $organizationId, int $recurringInvoiceId): void
    {
        // The profile's currency: if the customer's has moved, the guard
        // refuses the cycle and no rate is needed.
        $from = RecurringInvoice::withoutGlobalScope(OrganizationScope::class)
            ->forOrganization($organizationId)
            ->whereKey($recurringInvoiceId)
            ->value('currency')?->value;
        $to = Organization::whereKey($organizationId)->value('currency')?->value;

        try {
            $this->creator->resolveExchangeRate($from, $to, self::today());
        } catch (ExchangeRateUnavailable) {
            // Thrown again, and reported by the caller, from inside the transaction.
        }
    }

    /**
     * Under the profile lock: guard, then create, verify and link, or record
     * why not.
     */
    private function decide(RecurringInvoice $profile, RecurringInvoiceOccurrence $occurrence, bool $deliver, ?int $resolvedBy): RecurringIssueResult
    {
        $period = $occurrence->period();

        if ($failure = $this->guard->inspect($profile, $period, $deliver)) {
            return $this->sendToReview($profile, $occurrence, $failure);
        }

        $seriesId = $this->guard->resolveSeries($profile)->id;
        $input = $this->inputFor($profile, $period, $seriesId);

        try {
            // A savepoint: a refusal after the mint rolls back the invoice and
            // the counter, and the outer transaction records the review.
            $invoice = DB::transaction(function () use ($profile, $input, $seriesId) {
                $invoice = $this->creator->create($input, NumberingMode::Strict);

                $this->verify($invoice, $profile, $seriesId);

                $invoice->forceFill(['recurring_invoice_id' => $profile->id])->save();

                return $invoice;
            });
        } catch (RecurringIssueRefused $e) {
            return $this->sendToReview($profile, $occurrence, $e->failure);
        } catch (InvoiceNumberUnavailable $e) {
            return $this->sendToReview($profile, $occurrence, new RecurringGuardFailure(OccurrenceReason::NumberingUnavailable, [
                'series_id' => $e->seriesId,
                'problem' => 'refused',
                'message' => $e->getMessage(),
            ]));
        } catch (ModelNotFoundException $e) {
            return $this->sendToReview($profile, $occurrence, $this->missingReference($profile, $e));
        }

        $occurrence->fill([
            'status' => OccurrenceStatus::Issued,
            'reason' => null,
            'reason_detail' => null,
            'invoice_id' => $invoice->id,
            'attempts' => $occurrence->attempts + 1,
            'last_attempted_at' => now(),
            'resolved_by' => $resolvedBy,
        ])->save();

        $profile->advancePast($occurrence->occurrence_index);

        if ($deliver) {
            $this->queueEmail($profile, $occurrence, $invoice);
        }

        return RecurringIssueResult::issued($occurrence, $invoice);
    }

    private function sendToReview(RecurringInvoice $profile, RecurringInvoiceOccurrence $occurrence, RecurringGuardFailure $failure): RecurringIssueResult
    {
        $occurrence->fill([
            'status' => OccurrenceStatus::NeedsReview,
            'reason' => $failure->reason,
            'reason_detail' => $failure->detail ?: null,
            'attempts' => $occurrence->attempts + 1,
            'last_attempted_at' => now(),
        ])->save();

        $profile->advancePast($occurrence->occurrence_index);

        return RecurringIssueResult::needsReview($occurrence, $failure);
    }

    /**
     * @throws RecurringIssueRefused
     */
    private function verify(Invoice $invoice, RecurringInvoice $profile, int $seriesId): void
    {
        if ($invoice->invoice_numbering_series_id !== $seriesId) {
            throw new RecurringIssueRefused(new RecurringGuardFailure(OccurrenceReason::NumberingUnavailable, [
                'series_id' => $seriesId,
                'problem' => 'numbered_from_another_series',
                'actual_series_id' => $invoice->invoice_numbering_series_id,
            ]));
        }

        if ($invoice->currency?->value !== $profile->currency?->value) {
            throw new RecurringIssueRefused(new RecurringGuardFailure(OccurrenceReason::TaxContextChanged, [
                'changes' => ['currency' => ['before' => $profile->currency?->value, 'after' => $invoice->currency?->value]],
            ]));
        }
    }

    /**
     * The delivery row is written with the invoice; the email goes only once
     * both are committed. The queue connections are not after_commit, so
     * this is explicit, and the fake queue in tests only sees the job if
     * the commit really happened.
     */
    private function queueEmail(RecurringInvoice $profile, RecurringInvoiceOccurrence $occurrence, Invoice $invoice): void
    {
        $delivery = EmailDelivery::create([
            'organization_id' => $invoice->organization_id,
            'invoice_id' => $invoice->id,
            'mailable_type' => DocumentMailer::class,
            'mode' => 'platform',
            'template_type' => EmailTemplateType::InvoiceInitial,
            'status' => EmailDeliveryStatus::QUEUED,
            'recipients' => $this->guard->sendList($profile),
            'queued_at' => now(),
        ]);

        $occurrence->forceFill(['email_delivery_id' => $delivery->id])->save();

        DB::afterCommit(function () use ($occurrence) {
            try {
                $this->dispatchEmail($occurrence);
            } catch (Throwable $e) {
                // The invoice is committed; failing here would read as a
                // failed issue. email_dispatched_at stays empty, so the
                // runner dispatches it again.
                report($e);
            }
        });
    }

    private function inputFor(RecurringInvoice $profile, BillingPeriod $period, int $seriesId): InvoiceInput
    {
        $financialYear = Organization::findOrFail($profile->organization_id)->financial_year_type;
        $render = fn (?string $text): ?string => $this->renderer->render($text, $period, $financialYear);
        $issuedAt = self::today();

        return new InvoiceInput(
            type: 'invoice',
            organizationId: $profile->organization_id,
            organizationLocationId: $profile->organization_location_id,
            customerId: $profile->customer_id,
            customerLocationId: $profile->customer_location_id,
            customerShippingLocationId: $profile->customer_shipping_location_id,
            numberingSeriesId: $seriesId,
            status: InvoiceStatus::DRAFT,
            issuedAt: $issuedAt,
            dueAt: $issuedAt->addDays($profile->payment_terms_days),
            lines: $profile->items->map(fn (RecurringInvoiceItem $item) => new InvoiceLineInput(
                description: (string) $render($item->description),
                sacCode: $item->sac_code,
                quantity: $item->quantity,
                unitPrice: $item->unit_price,
                taxRate: (int) $item->tax_rate,
            ))->values()->all(),
            placeOfSupply: $profile->place_of_supply,
            tdsRate: $profile->tds_rate,
            tdsSection: $profile->tds_section,
            tcsRate: $profile->tcs_rate,
            tcsSection: $profile->tcs_section,
            subject: $render($profile->subject),
            orderNumber: $render($profile->order_number),
            notes: $render($profile->notes),
            terms: $render($profile->terms),
            emailRecipients: $profile->email_recipients ?? [],
        );
    }

    /**
     * The creator found a reference the guard passed missing, which only a
     * concurrent change can cause. Name it the way the guard would have.
     */
    private function missingReference(RecurringInvoice $profile, ModelNotFoundException $e): RecurringGuardFailure
    {
        $reason = match ($e->getModel()) {
            Customer::class => OccurrenceReason::CustomerArchived,
            Organization::class => OccurrenceReason::OrganizationIncomplete,
            // Deleted between the by-id lookup and the numbering service's locked re-read.
            InvoiceNumberingSeries::class => OccurrenceReason::NumberingUnavailable,
            default => in_array($profile->organization_location_id, $e->getIds())
                ? OccurrenceReason::OrganizationLocationArchived
                : OccurrenceReason::CustomerLocationArchived,
        };

        return new RecurringGuardFailure($reason, ['ids' => $e->getIds()]);
    }
}
