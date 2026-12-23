<?php

use App\Enums\RecurrenceEnd;
use App\Enums\RecurringInvoiceStatus;
use App\Models\RecurringInvoice;

it('moves the schedule to the cycle after the one decided', function () {
    $profile = RecurringInvoice::factory()->startingOn('2027-01-31')->create();

    $profile->advancePast(0);

    expect($profile->fresh())
        ->next_occurrence_index->toBe(1)
        ->next_occurrence_on->toDateString()->toBe('2027-02-28')
        ->status->toBe(RecurringInvoiceStatus::Active);
});

it('never moves the schedule backwards for a cycle already behind it', function () {
    $profile = RecurringInvoice::factory()->create([
        'next_occurrence_index' => 3,
        'next_occurrence_on' => '2027-04-01',
    ]);

    $profile->advancePast(1);

    expect($profile->fresh())
        ->next_occurrence_index->toBe(3)
        ->next_occurrence_on->toDateString()->toBe('2027-04-01');
});

it('ends the profile once the last cycle is decided', function () {
    $this->freezeTime();
    $profile = RecurringInvoice::factory()->create([
        'end_type' => RecurrenceEnd::AfterCount,
        'end_after_count' => 2,
        'next_occurrence_index' => 1,
        'next_occurrence_on' => '2027-02-01',
    ]);

    $profile->advancePast(1);

    expect($profile->fresh())
        ->next_occurrence_index->toBe(2)
        ->next_occurrence_on->toBeNull()
        ->status->toBe(RecurringInvoiceStatus::Ended)
        ->ended_at->toDateTimeString()->toBe(now()->toDateTimeString());
});

it('finds a profile to lock only within the given organization', function () {
    $profile = RecurringInvoice::factory()->create();
    $other = RecurringInvoice::factory()->create();

    expect(auth()->check())->toBeFalse()
        ->and(RecurringInvoice::lockedForOrganization($profile->organization_id, $profile->id)?->id)->toBe($profile->id)
        ->and(RecurringInvoice::lockedForOrganization($profile->organization_id, $other->id))->toBeNull();
});

it('does not lock an archived profile', function () {
    $profile = RecurringInvoice::factory()->create();
    $profile->delete();

    expect(RecurringInvoice::lockedForOrganization($profile->organization_id, $profile->id))->toBeNull();
});
