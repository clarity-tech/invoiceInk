<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * "Accepted" is an estimate's status, but the invoice form offered it
     * too, so some invoices were saved with it. Such an invoice counts as
     * overdue yet can never be reminded about, because reminders go out only
     * for Sent and Partially Paid invoices.
     *
     * Each one gets the status its payments give it, the rule
     * Invoice::recalculatePaymentStatus() applies after every payment:
     * amount_paid already holds the cash plus any TDS withheld, against the
     * total after TDS and TCS. Written out here rather than calling the model,
     * so the migration keeps meaning the same thing if that code changes.
     *
     * Soft-deleted invoices are included, so restoring one does not bring the
     * old status back. Estimates are left alone, and updated_at is too: no one
     * edited these invoices. Running it again finds nothing left to change.
     */
    public function up(): void
    {
        DB::table('invoices')
            ->where('type', 'invoice')
            ->where('status', 'accepted')
            ->update([
                'status' => DB::raw("case
                    when amount_paid >= total then 'paid'
                    when amount_paid > 0 then 'partially_paid'
                    else 'sent'
                end"),
            ]);
    }

    /**
     * Not reversible. Afterwards nothing tells a fixed invoice from one that
     * was always Sent, Partially Paid or Paid, so the only way to "restore"
     * Accepted would be to put it back on invoices that never had it, and
     * Accepted is not a status an invoice should have anyway.
     */
    public function down(): void
    {
        //
    }
};
