<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The profile an invoice was issued from, for the "From recurring" badge and
 * the profile's history. Deleting the profile keeps the invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('recurring_invoice_id')
                ->nullable()
                ->after('invoice_numbering_series_id')
                ->constrained('recurring_invoices')
                ->nullOnDelete();

            $table->index('recurring_invoice_id', 'invoices_recurring_invoice_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropForeign(['recurring_invoice_id']);
            $table->dropIndex('invoices_recurring_invoice_id_index');
            $table->dropColumn('recurring_invoice_id');
        });
    }
};
