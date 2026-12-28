<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The lines a recurring profile issues on every cycle, in the units an
 * invoice item stores: money in integer cents, GST in basis points.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recurring_invoice_id')->constrained('recurring_invoices')->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            // Template text. Capped below the invoice line's 2000 so the
            // placeholders have room to expand when rendered.
            $table->string('description', 1900);
            $table->string('sac_code', 20)->nullable();
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_price');
            $table->unsignedInteger('tax_rate')->nullable();
            $table->timestamps();

            $table->index(['recurring_invoice_id', 'position'], 'recurring_invoice_items_profile_position_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_invoice_items');
    }
};
