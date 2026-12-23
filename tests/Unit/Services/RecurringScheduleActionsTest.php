<?php

use App\Enums\OccurrenceReason;
use App\Enums\OccurrenceStatus;
use App\Enums\RecurrenceEnd;
use App\Enums\RecurringInvoiceStatus;
use App\Enums\RecurringIssueOutcome;
use App\Exceptions\RecurringScheduleRefused;
use App\Models\Invoice;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceItem;
use App\Models\RecurringInvoiceOccurrence;
use App\Services\RecurringInvoiceGuard;
use App\Services\RecurringScheduleActions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/*
 * Signed out, like the issuer's tests: every action must find the profile by
 * the organization it is given, not by whoever is signed in.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 09:00:00'));

    $this->organization = createOrganizationWithLocation();
    $this->customer = createCustomerWithLocation([], [], $this->organization);
    createNumberingSeries(['prefix' => 'RET', 'is_default' => true], $this->organization);
    $this->user = $this->organization->owner;

    $this->actions = app(RecurringScheduleActions::class);

    // Monthly on the 1st from 1 Jan 2027, billing in advance.
    $this->profile = function (array $attributes = []): RecurringInvoice {
        $profile = RecurringInvoice::factory()->create(array_merge([
            'organization_id' => $this->organization->id,
            'customer_id' => $this->customer->id,
        ], $attributes));
        RecurringInvoiceItem::factory()->for($profile)->create();
        $profile->update(['context_snapshot' => app(RecurringInvoiceGuard::class)->captureContext($profile)]);

        return $profile->fresh();
    };

    // Record cycle $index as decided and move the schedule past it.
    $this->decide = function (RecurringInvoice $profile, int $index, OccurrenceStatus $status, ?OccurrenceReason $reason = null): RecurringInvoiceOccurrence {
        $occurrence = RecurringInvoiceOccurrence::factory()->for($profile)->create([
            'occurrence_index' => $index,
            'status' => $status,
            'reason' => $reason,
        ]);
        $profile->advancePast($index);

        return $occurrence;
    };
});

describe('pause and resume', function () {
    it('pauses an active profile', function () {
        $profile = ($this->profile)();

        $this->actions->pause($this->organization->id, $profile->id);

        expect($profile->fresh())
            ->status->toBe(RecurringInvoiceStatus::Paused)
            ->paused_at->not->toBeNull();
    });

    it('records the cycles that fell while paused as skipped and continues from the next date', function () {
        $profile = ($this->profile)();
        $this->actions->pause($this->organization->id, $profile->id);
        $this->travelTo(CarbonImmutable::parse('2027-03-15 09:00:00'));

        $this->actions->resume($this->organization->id, $profile->id);

        expect($profile->fresh())
            ->status->toBe(RecurringInvoiceStatus::Active)
            ->paused_at->toBeNull()
            ->next_occurrence_index->toBe(3)
            ->next_occurrence_on->toDateString()->toBe('2027-04-01');

        expect(RecurringInvoiceOccurrence::withoutGlobalScopes()->orderBy('occurrence_index')->get()->map(fn ($occurrence) => [
            $occurrence->scheduled_on->toDateString(), $occurrence->status, $occurrence->reason,
        ])->all())->toBe([
            ['2027-01-01', OccurrenceStatus::Skipped, OccurrenceReason::Paused],
            ['2027-02-01', OccurrenceStatus::Skipped, OccurrenceReason::Paused],
            ['2027-03-01', OccurrenceStatus::Skipped, OccurrenceReason::Paused],
        ])->and(Invoice::withoutGlobalScopes()->count())->toBe(0);
    });

    it('keeps today\'s cycle when resuming on its date', function () {
        $profile = ($this->profile)();
        $this->actions->pause($this->organization->id, $profile->id);
        $this->travelTo(CarbonImmutable::parse('2027-02-01 15:00:00'));

        $this->actions->resume($this->organization->id, $profile->id);

        expect($profile->fresh()->next_occurrence_on->toDateString())->toBe('2027-02-01')
            ->and(RecurringInvoiceOccurrence::withoutGlobalScopes()->pluck('occurrence_index')->all())->toBe([0]);
    });

    it('ends the profile when its schedule ran out while paused', function () {
        $profile = ($this->profile)(['end_type' => RecurrenceEnd::AfterCount, 'end_after_count' => 2]);
        $this->actions->pause($this->organization->id, $profile->id);
        $this->travelTo(CarbonImmutable::parse('2027-06-01 09:00:00'));

        $this->actions->resume($this->organization->id, $profile->id);

        expect($profile->fresh())
            ->status->toBe(RecurringInvoiceStatus::Ended)
            ->next_occurrence_on->toBeNull()
            ->and(RecurringInvoiceOccurrence::withoutGlobalScopes()->count())->toBe(2);
    });

    it('refuses to resume a profile that is not paused', function () {
        $profile = ($this->profile)();

        expect(fn () => $this->actions->resume($this->organization->id, $profile->id))
            ->toThrow(RecurringScheduleRefused::class, __('messages.recurring.refusals.not_paused'));
    });

    it('refuses to pause an ended profile', function () {
        $profile = ($this->profile)(['status' => RecurringInvoiceStatus::Ended, 'next_occurrence_on' => null]);

        expect(fn () => $this->actions->pause($this->organization->id, $profile->id))
            ->toThrow(RecurringScheduleRefused::class, __('messages.recurring.refusals.already_ended'));
    });
});

describe('skip next and undo', function () {
    it('skips the next cycle and moves to the one after', function () {
        $profile = ($this->profile)();

        $skipped = $this->actions->skipNext($this->organization->id, $profile->id, 0, $this->user->id);

        expect($skipped->fresh())
            ->status->toBe(OccurrenceStatus::Skipped)
            ->reason->toBe(OccurrenceReason::SkippedByUser)
            ->resolved_by->toBe($this->user->id)
            ->and($profile->fresh()->next_occurrence_on->toDateString())->toBe('2027-02-01');
    });

    it('skips one cycle when the same skip arrives twice', function () {
        $profile = ($this->profile)();

        $first = $this->actions->skipNext($this->organization->id, $profile->id, 0, $this->user->id);
        $second = $this->actions->skipNext($this->organization->id, $profile->id, 0, $this->user->id);

        expect($second->id)->toBe($first->id)
            ->and(RecurringInvoiceOccurrence::withoutGlobalScopes()->count())->toBe(1)
            ->and($profile->fresh()->next_occurrence_index)->toBe(1);
    });

    it('refuses to skip on a paused profile', function () {
        $profile = ($this->profile)(['status' => RecurringInvoiceStatus::Paused]);

        expect(fn () => $this->actions->skipNext($this->organization->id, $profile->id, 0, $this->user->id))
            ->toThrow(RecurringScheduleRefused::class, __('messages.recurring.refusals.not_active'));
    });

    it('takes back the last skip, so that cycle is next again', function () {
        $profile = ($this->profile)();
        $this->actions->skipNext($this->organization->id, $profile->id, 0, $this->user->id);

        $this->actions->undoSkip($this->organization->id, $profile->id);

        expect($profile->fresh())
            ->next_occurrence_index->toBe(0)
            ->next_occurrence_on->toDateString()->toBe('2027-01-01')
            ->and(RecurringInvoiceOccurrence::withoutGlobalScopes()->count())->toBe(0);
    });

    it('reopens a profile its last skip had ended', function () {
        $profile = ($this->profile)(['end_type' => RecurrenceEnd::AfterCount, 'end_after_count' => 1]);
        $this->actions->skipNext($this->organization->id, $profile->id, 0, $this->user->id);
        expect($profile->fresh()->status)->toBe(RecurringInvoiceStatus::Ended);

        $this->actions->undoSkip($this->organization->id, $profile->id);

        expect($profile->fresh())
            ->status->toBe(RecurringInvoiceStatus::Active)
            ->ended_at->toBeNull()
            ->next_occurrence_on->toDateString()->toBe('2027-01-01');
    });

    it('refuses to undo anything but a person\'s most recent skip', function (Closure $arrange) {
        $profile = ($this->profile)();
        $arrange->call($this, $profile);

        expect(fn () => $this->actions->undoSkip($this->organization->id, $profile->id))
            ->toThrow(RecurringScheduleRefused::class, __('messages.recurring.refusals.nothing_to_undo'));
    })->with([
        'nothing recorded' => [fn () => null],
        'the last cycle was issued' => [fn (RecurringInvoice $profile) => ($this->decide)($profile, 0, OccurrenceStatus::Issued)],
        'skipped while paused' => [fn (RecurringInvoice $profile) => ($this->decide)($profile, 0, OccurrenceStatus::Skipped, OccurrenceReason::Paused)],
        'an older skip' => [function (RecurringInvoice $profile) {
            ($this->decide)($profile, 0, OccurrenceStatus::Skipped, OccurrenceReason::SkippedByUser);
            ($this->decide)($profile, 1, OccurrenceStatus::Issued);
        }],
        'ended by hand after the skip' => [function (RecurringInvoice $profile) {
            ($this->decide)($profile, 0, OccurrenceStatus::Skipped, OccurrenceReason::SkippedByUser);
            $this->actions->end($this->organization->id, $profile->id);
        }],
    ]);
});

it('issues the next cycle now and moves the schedule past it', function () {
    $profile = ($this->profile)();

    $result = $this->actions->issueNow($this->organization->id, $profile->id, 0, $this->user->id);

    expect($result->outcome)->toBe(RecurringIssueOutcome::Issued)
        ->and($result->invoice->recurring_invoice_id)->toBe($profile->id)
        ->and($result->occurrence->scheduled_on->toDateString())->toBe('2027-01-01')
        ->and($profile->fresh()->next_occurrence_on->toDateString())->toBe('2027-02-01');
});

describe('end', function () {
    it('ends the schedule and keeps a cycle waiting for review', function () {
        $profile = ($this->profile)();
        $waiting = ($this->decide)($profile, 0, OccurrenceStatus::NeedsReview, OccurrenceReason::AwaitingApproval);

        $this->actions->end($this->organization->id, $profile->id);

        expect($profile->fresh())
            ->status->toBe(RecurringInvoiceStatus::Ended)
            ->ended_at->not->toBeNull()
            ->next_occurrence_on->toBeNull()
            ->and($waiting->fresh()->status)->toBe(OccurrenceStatus::NeedsReview);
    });

    it('changes nothing when ending an ended profile', function () {
        $profile = ($this->profile)();
        $this->actions->end($this->organization->id, $profile->id);
        $endedAt = $profile->fresh()->ended_at;
        $this->travel(1)->day();

        $this->actions->end($this->organization->id, $profile->id);

        expect($profile->fresh()->ended_at->toDateTimeString())->toBe($endedAt->toDateTimeString());
    });
});

describe('re-anchor', function () {
    it('moves the next cycle and counts the later ones from it', function () {
        $profile = ($this->profile)();
        ($this->decide)($profile, 0, OccurrenceStatus::Issued);
        $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00'));

        $this->actions->reanchor($this->organization->id, $profile->id, CarbonImmutable::parse('2027-02-15'));

        $profile->refresh();
        expect($profile)
            ->anchor_offset->toBe(1)
            ->next_occurrence_index->toBe(1)
            ->next_occurrence_on->toDateString()->toBe('2027-02-15')
            ->and($profile->rule()->dateFor(2)->toDateString())->toBe('2027-03-15');
    });

    it('needs confirmation to bill a period that was already billed', function () {
        $profile = ($this->profile)();
        $issued = ($this->decide)($profile, 0, OccurrenceStatus::Issued);
        $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00'));

        try {
            $this->actions->reanchor($this->organization->id, $profile->id, CarbonImmutable::parse('2027-01-20'));
            $this->fail('Expected the overlap to be refused.');
        } catch (RecurringScheduleRefused $e) {
            expect($e->reason)->toBe('overlap')
                ->and($e->detail)->toBe([
                    'period' => ['start' => '2027-01-20', 'end' => '2027-02-19'],
                    'overlaps' => [['occurrence_id' => $issued->id, 'status' => 'issued', 'start' => '2027-01-01', 'end' => '2027-01-31']],
                ]);
        }

        expect($profile->fresh()->next_occurrence_on->toDateString())->toBe('2027-02-01');

        $this->actions->reanchor($this->organization->id, $profile->id, CarbonImmutable::parse('2027-01-20'), confirmOverlap: true);

        expect($profile->fresh()->next_occurrence_on->toDateString())->toBe('2027-01-20');
    });

    it('does not count a skipped cycle as billed', function () {
        $profile = ($this->profile)();
        ($this->decide)($profile, 0, OccurrenceStatus::Skipped, OccurrenceReason::SkippedByUser);
        $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00'));

        $this->actions->reanchor($this->organization->id, $profile->id, CarbonImmutable::parse('2027-01-20'));

        expect($profile->fresh()->next_occurrence_on->toDateString())->toBe('2027-01-20');
    });

    it('refuses a next date that would bill wrongly', function (Closure $arrange, string $nextOn, string $reason) {
        $profile = ($this->profile)();
        $arrange->call($this, $profile);

        expect(fn () => $this->actions->reanchor($this->organization->id, $profile->id, CarbonImmutable::parse($nextOn)))
            ->toThrow(RecurringScheduleRefused::class, __("messages.recurring.refusals.{$reason}"));
        expect($profile->fresh()->anchor_on->toDateString())->toBe('2027-01-01');
    })->with([
        'in the past' => [fn () => null, '2026-12-19', 'before_today'],
        'not after the last recorded cycle' => [
            fn (RecurringInvoice $profile) => ($this->decide)($profile, 0, OccurrenceStatus::Skipped, OccurrenceReason::SkippedByUser),
            '2026-12-28',
            'not_after_last_cycle',
        ],
        'a cycle is waiting on a retry' => [
            fn (RecurringInvoice $profile) => RecurringInvoiceOccurrence::factory()->for($profile)->pending()->create(),
            '2027-01-15',
            'cycle_pending',
        ],
        'after the schedule ends' => [
            fn (RecurringInvoice $profile) => $profile->update(['end_type' => RecurrenceEnd::OnDate, 'end_on' => '2027-06-30']),
            '2027-07-01',
            'after_end',
        ],
        'the profile has ended' => [fn (RecurringInvoice $profile) => $this->actions->end($this->organization->id, $profile->id), '2027-01-15', 'already_ended'],
    ]);
});

it('acts only on the organization\'s own profiles', function (Closure $act) {
    $other = createOrganizationWithLocation();
    $theirs = RecurringInvoice::factory()->create([
        'organization_id' => $other->id,
        'customer_id' => createCustomerWithLocation([], [], $other)->id,
    ]);

    expect(fn () => $act->call($this, $theirs))->toThrow(ModelNotFoundException::class);
    expect($theirs->fresh())
        ->status->toBe(RecurringInvoiceStatus::Active)
        ->next_occurrence_index->toBe(0);
})->with([
    'pause' => [fn (RecurringInvoice $theirs) => $this->actions->pause($this->organization->id, $theirs->id)],
    'resume' => [fn (RecurringInvoice $theirs) => $this->actions->resume($this->organization->id, $theirs->id)],
    'skip next' => [fn (RecurringInvoice $theirs) => $this->actions->skipNext($this->organization->id, $theirs->id, 0, $this->user->id)],
    'undo skip' => [fn (RecurringInvoice $theirs) => $this->actions->undoSkip($this->organization->id, $theirs->id)],
    'end' => [fn (RecurringInvoice $theirs) => $this->actions->end($this->organization->id, $theirs->id)],
    're-anchor' => [fn (RecurringInvoice $theirs) => $this->actions->reanchor($this->organization->id, $theirs->id, CarbonImmutable::parse('2027-03-01'))],
]);
