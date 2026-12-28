<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A recurring invoice profile: the template an invoice is issued from on each
 * cycle of its schedule.
 *
 * The references mirror an invoice's, so the same rules apply when the profile
 * is issued. Locations are restricted like an invoice's (the customer delete
 * guards refuse first). A deleted numbering series only nulls the pin, and the
 * tax-context snapshot then sends the next cycle to review instead of silently
 * numbering from the default series.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_invoices', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('organization_location_id')->constrained('locations');
            $table->foreignId('customer_location_id')->constrained('locations');
            $table->foreignId('customer_shipping_location_id')->constrained('locations');
            $table->foreignId('invoice_numbering_series_id')->nullable()->constrained('invoice_numbering_series')->nullOnDelete();

            $table->string('name');
            // Always the customer's, set by the server; an invoice takes its
            // currency from the customer, so a mismatch at issue is a review.
            $table->char('currency', 3);
            $table->string('place_of_supply', 2)->nullable();
            // Template text: placeholders are rendered once, at issue.
            $table->string('subject')->nullable();
            $table->string('order_number')->nullable();
            $table->text('notes')->nullable();
            $table->text('terms')->nullable();
            $table->json('email_recipients')->nullable();
            $table->unsignedInteger('tds_rate')->nullable();
            $table->string('tds_section')->nullable();
            $table->unsignedInteger('tcs_rate')->nullable();
            $table->string('tcs_section')->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->default(0);

            // Schedule: occurrence i falls on anchor_on + (i - anchor_offset)
            // intervals, so a re-anchor keeps the index counting upwards.
            $table->date('anchor_on');
            $table->string('interval_unit', 10);
            $table->unsignedSmallInteger('interval_count')->default(1);
            $table->string('month_day_rule', 10)->default('same_day');
            $table->string('end_type', 20)->default('never');
            $table->unsignedInteger('end_after_count')->nullable();
            $table->date('end_on')->nullable();
            $table->string('billing_timing', 10)->default('advance');
            $table->unsignedInteger('anchor_offset')->default(0);

            $table->string('delivery_mode', 20)->default('review');
            $table->string('status', 20)->default('active');
            $table->unsignedInteger('next_occurrence_index')->default(0);
            // Null once the schedule has run out (the profile is then ended).
            $table->date('next_occurrence_on')->nullable();
            $table->json('context_snapshot')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            // The organization's list, and the runner's walk over due profiles.
            $table->index(['organization_id', 'status'], 'recurring_invoices_org_status_index');
            $table->index(['status', 'next_occurrence_on'], 'recurring_invoices_status_next_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_invoices');
    }
};
