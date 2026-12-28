<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per decided cycle of a recurring profile: issued, skipped, waiting
 * for review, or pending a retry.
 *
 * The unique keys are the real guarantee against a duplicate invoice. Tests
 * run on SQLite with a sync queue and cannot reproduce two runs racing, so a
 * cycle can be written once per scheduled date, and an invoice can belong to
 * one cycle only. Index names are explicit because the generated ones pass
 * MySQL's 64-character limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_invoice_occurrences', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('recurring_invoice_id')->constrained('recurring_invoices')->cascadeOnDelete();

            $table->unsignedInteger('occurrence_index');
            $table->date('scheduled_on');
            $table->date('period_start');
            $table->date('period_end');

            $table->string('status', 20);
            $table->string('reason', 40)->nullable();
            $table->json('reason_detail')->nullable();

            // A deleted invoice leaves the cycle recorded, so it is never issued again.
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->foreignId('email_delivery_id')->nullable()->constrained('email_deliveries')->nullOnDelete();
            $table->timestamp('email_dispatched_at')->nullable();

            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('last_attempted_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notified_key')->nullable();

            $table->timestamps();

            $table->unique(['recurring_invoice_id', 'scheduled_on'], 'recurring_occurrences_profile_date_unique');
            $table->unique('invoice_id', 'recurring_occurrences_invoice_unique');
            $table->index(['recurring_invoice_id', 'occurrence_index'], 'recurring_occurrences_profile_index_index');
            $table->index(['organization_id', 'status'], 'recurring_occurrences_org_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_invoice_occurrences');
    }
};
