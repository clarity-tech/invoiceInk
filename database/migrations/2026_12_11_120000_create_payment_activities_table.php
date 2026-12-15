<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The audit trail of payments: one row each time one is recorded, edited or
 * deleted, saying who did it, when, and what changed.
 *
 * Three choices decide what survives, and they are deliberate:
 *
 * - `payment_id` is a plain number, not a foreign key. A deleted payment is
 *   exactly what the trail must still be able to talk about.
 * - `user_id` is set null when the user goes, but `user_name` keeps their name
 *   as it was, so an old entry still reads "Priya edited a payment".
 * - `invoice_id` cascades. Moving an invoice to Trash touches nothing here, so
 *   restoring it brings its history back. Deleting it permanently is the
 *   explicit "erase this document" action, which already takes its payments
 *   with it; the trail has no page left to be read on and would otherwise keep
 *   the amounts and references of a document someone asked to destroy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_activities', function (Blueprint $table) {
            $table->id();

            // Explicit rather than reached through the invoice, so the trail
            // can be scoped to an organization without a join.
            $table->foreignId('organization_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('payment_id');

            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Null for the console, a queued job or a seeder: nobody was signed in.
            $table->string('user_name')->nullable();

            $table->string('event', 20);
            // The currency the amounts were in, so a line still formats right
            // if the invoice's currency changes later.
            $table->char('currency', 3);
            // Recorded: no `old_values`, the whole payment in `new_values`.
            // Deleted: the whole payment in `old_values`, no `new_values`.
            // Edited: only the fields that changed, in both. (Not `before` and
            // `after`: BEFORE is a reserved word in MySQL.)
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();

            // Immutable, so there is no updated_at.
            $table->timestamp('created_at')->nullable();

            // Drives the list on the invoice page: the newest entries for one invoice.
            $table->index(['invoice_id', 'created_at']);
            // And any read scoped to an organization, which never leans on the global scope.
            $table->index(['organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_activities');
    }
};
