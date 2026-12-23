<?php

namespace App\Services;

use App\Enums\OccurrenceReason;
use App\Enums\OccurrenceStatus;
use App\Enums\RecurringInvoiceStatus;
use App\Exceptions\RecurringScheduleRefused;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceOccurrence;
use App\Models\Scopes\OrganizationScope;
use App\ValueObjects\RecurringIssueResult;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Everything a person does to a recurring schedule. Each action takes the
 * same profile row lock as the issuer, in one transaction, so it cannot
 * interleave with a scheduled run deciding a cycle.
 *
 * Every action looks the profile up by organization explicitly and throws
 * {@see ModelNotFoundException} for another organization's or an archived
 * profile. One that would bill wrongly throws {@see RecurringScheduleRefused}
 * with nothing written.
 */
class RecurringScheduleActions
{
    public function __construct(private readonly RecurringInvoiceIssuer $issuer) {}

    /**
     * Stop issuing until resumed. Pausing a paused profile changes nothing.
     */
    public function pause(int $organizationId, int $recurringInvoiceId): RecurringInvoice
    {
        return DB::transaction(function () use ($organizationId, $recurringInvoiceId) {
            $profile = $this->lock($organizationId, $recurringInvoiceId);

            if ($profile->status === RecurringInvoiceStatus::Ended) {
                throw new RecurringScheduleRefused('already_ended');
            }

            if ($profile->status === RecurringInvoiceStatus::Active) {
                $profile->update(['status' => RecurringInvoiceStatus::Paused, 'paused_at' => now()]);
            }

            return $profile;
        });
    }

    /**
     * Continue from the next date on or after today. Every cycle that fell
     * while paused is recorded as skipped, never issued late. If the schedule
     * ran out meanwhile, the profile ends.
     */
    public function resume(int $organizationId, int $recurringInvoiceId, ?CarbonImmutable $today = null): RecurringInvoice
    {
        return DB::transaction(function () use ($organizationId, $recurringInvoiceId, $today) {
            $profile = $this->lock($organizationId, $recurringInvoiceId);

            if ($profile->status !== RecurringInvoiceStatus::Paused) {
                throw new RecurringScheduleRefused('not_paused');
            }

            $rule = $profile->rule();
            $resumeAt = $rule->firstIndexOnOrAfter($today ?? RecurringInvoiceIssuer::today(), $profile->next_occurrence_index);

            for ($index = $profile->next_occurrence_index; $rule->includes($index) && ($resumeAt === null || $index < $resumeAt); $index++) {
                $occurrence = $profile->occurrenceAt($index);

                if ($occurrence === null || $occurrence->status === OccurrenceStatus::Pending) {
                    ($occurrence ?? $profile->newOccurrenceFor($index))
                        ->fill(['status' => OccurrenceStatus::Skipped, 'reason' => OccurrenceReason::Paused, 'reason_detail' => null])
                        ->save();
                }
            }

            $profile->status = RecurringInvoiceStatus::Active;
            $profile->paused_at = null;
            $profile->moveTo($resumeAt ?? $index);

            return $profile;
        });
    }

    /**
     * Skip the next cycle: it is recorded as skipped and never issued.
     *
     * $occurrenceIndex is the cycle the person was shown. Once the schedule
     * has moved past it, its recorded row is returned rather than the next
     * cycle being skipped as well, so a double click skips one cycle.
     */
    public function skipNext(int $organizationId, int $recurringInvoiceId, int $occurrenceIndex, int $userId): RecurringInvoiceOccurrence
    {
        return DB::transaction(function () use ($organizationId, $recurringInvoiceId, $occurrenceIndex, $userId) {
            $profile = $this->lock($organizationId, $recurringInvoiceId);

            if ($occurrenceIndex !== $profile->next_occurrence_index) {
                return $profile->occurrenceAt($occurrenceIndex) ?? throw new RecurringScheduleRefused('not_next_cycle');
            }

            $this->requireActiveSchedule($profile);

            $index = $profile->next_occurrence_index;
            $occurrence = $profile->occurrenceAt($index);

            if ($occurrence !== null && ! $occurrence->status->isOpen()) {
                $profile->advancePast($index);

                return $occurrence;
            }

            $occurrence ??= $profile->newOccurrenceFor($index);
            $occurrence->fill([
                'status' => OccurrenceStatus::Skipped,
                'reason' => OccurrenceReason::SkippedByUser,
                'reason_detail' => null,
                'resolved_by' => $userId,
            ])->save();

            $profile->advancePast($index);

            return $occurrence;
        });
    }

    /**
     * Take back the most recent skip, so that cycle is due again on its date.
     * Only the last decided cycle can be taken back, only a skip a person
     * made, and not once the schedule has been re-anchored past it. A profile
     * the skip ended reopens.
     */
    public function undoSkip(int $organizationId, int $recurringInvoiceId): RecurringInvoice
    {
        return DB::transaction(function () use ($organizationId, $recurringInvoiceId) {
            $profile = $this->lock($organizationId, $recurringInvoiceId);
            $latest = $profile->latestOccurrence();
            $endedBySchedule = $profile->status === RecurringInvoiceStatus::Ended
                && ! $profile->rule()->includes($profile->next_occurrence_index);

            $undoable = $latest !== null
                && $latest->status === OccurrenceStatus::Skipped
                && $latest->reason === OccurrenceReason::SkippedByUser
                && $latest->occurrence_index === $profile->next_occurrence_index - 1
                && $latest->occurrence_index >= $profile->anchor_offset
                && ($profile->status !== RecurringInvoiceStatus::Ended || $endedBySchedule);

            if (! $undoable) {
                throw new RecurringScheduleRefused('nothing_to_undo');
            }

            $latest->delete();

            if ($endedBySchedule) {
                $profile->status = RecurringInvoiceStatus::Active;
                $profile->ended_at = null;
            }

            $profile->moveTo($latest->occurrence_index);

            return $profile;
        });
    }

    /**
     * Issue the next cycle now, by hand, without emailing. The schedule
     * moves past it, so the scheduled run does not issue that date again.
     * See {@see RecurringInvoiceIssuer::issueNow()} for $occurrenceIndex.
     */
    public function issueNow(int $organizationId, int $recurringInvoiceId, int $occurrenceIndex, int $userId): RecurringIssueResult
    {
        return $this->issuer->issueNow($organizationId, $recurringInvoiceId, $occurrenceIndex, $userId);
    }

    /**
     * Stop the schedule for good. Cycles already waiting for review stay
     * there to be issued or skipped. Ending an ended profile changes nothing.
     */
    public function end(int $organizationId, int $recurringInvoiceId): RecurringInvoice
    {
        return DB::transaction(function () use ($organizationId, $recurringInvoiceId) {
            $profile = $this->lock($organizationId, $recurringInvoiceId);

            if ($profile->status !== RecurringInvoiceStatus::Ended) {
                $profile->update([
                    'status' => RecurringInvoiceStatus::Ended,
                    'ended_at' => now(),
                    'next_occurrence_on' => null,
                ]);
            }

            return $profile;
        });
    }

    /**
     * Move the next cycle to $nextOn and count every later one from there.
     *
     * The new date must come after every recorded cycle, so the schedule
     * never revisits a decided date. If the period it bills overlaps one
     * already issued (or still waiting to be), it bills those days twice, and
     * needs $confirmOverlap.
     */
    public function reanchor(int $organizationId, int $recurringInvoiceId, CarbonImmutable $nextOn, bool $confirmOverlap = false, ?CarbonImmutable $today = null): RecurringInvoice
    {
        return DB::transaction(function () use ($organizationId, $recurringInvoiceId, $nextOn, $confirmOverlap, $today) {
            $profile = $this->lock($organizationId, $recurringInvoiceId);

            if ($profile->status === RecurringInvoiceStatus::Ended) {
                throw new RecurringScheduleRefused('already_ended');
            }

            $index = $profile->next_occurrence_index;

            if ($profile->occurrenceAt($index)?->status->isOpen()) {
                throw new RecurringScheduleRefused('cycle_pending');
            }

            $rule = $profile->rule()->reanchored($nextOn, $index);
            $firstDate = $rule->dateFor($index);

            if ($firstDate->lt($today ?? RecurringInvoiceIssuer::today())) {
                throw new RecurringScheduleRefused('before_today');
            }

            $latest = $profile->latestOccurrence();

            if ($latest !== null && $firstDate->lte($latest->scheduled_on)) {
                throw new RecurringScheduleRefused('not_after_last_cycle', [
                    'last_scheduled_on' => $latest->scheduled_on->toDateString(),
                ]);
            }

            if (! $rule->includes($index)) {
                throw new RecurringScheduleRefused('after_end');
            }

            $period = $rule->periodFor($index, $profile->billing_timing);
            $overlapping = RecurringInvoiceOccurrence::withoutGlobalScope(OrganizationScope::class)
                ->forOrganization($organizationId)
                ->where('recurring_invoice_id', $profile->id)
                ->where('status', '!=', OccurrenceStatus::Skipped)
                ->where('period_start', '<=', $period->end)
                ->where('period_end', '>=', $period->start)
                ->orderBy('occurrence_index')
                ->get();

            if ($overlapping->isNotEmpty() && ! $confirmOverlap) {
                throw new RecurringScheduleRefused('overlap', [
                    'period' => $period->toArray(),
                    'overlaps' => $overlapping->map(fn (RecurringInvoiceOccurrence $occurrence) => [
                        'occurrence_id' => $occurrence->id,
                        'status' => $occurrence->status->value,
                        ...$occurrence->period()->toArray(),
                    ])->all(),
                ]);
            }

            $profile->anchor_on = $rule->anchorOn;
            $profile->anchor_offset = $index;
            $profile->moveTo($index);

            return $profile;
        });
    }

    private function lock(int $organizationId, int $recurringInvoiceId): RecurringInvoice
    {
        return RecurringInvoice::lockedForOrganization($organizationId, $recurringInvoiceId)
            ?? throw (new ModelNotFoundException)->setModel(RecurringInvoice::class, [$recurringInvoiceId]);
    }

    private function requireActiveSchedule(RecurringInvoice $profile): void
    {
        if (! $profile->isActive()) {
            throw new RecurringScheduleRefused('not_active');
        }

        if ($profile->next_occurrence_on === null) {
            throw new RecurringScheduleRefused('schedule_finished');
        }
    }
}
