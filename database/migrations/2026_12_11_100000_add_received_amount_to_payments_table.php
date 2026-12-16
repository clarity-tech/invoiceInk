<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the bank actually credited for this payment, in the ORGANIZATION's
     * currency, in minor units. Only a payment on an invoice in another
     * currency has one: a USD invoice paid into an INR account is credited as
     * rupees, at whatever rate the bank used.
     *
     * Null means it was not recorded, which is every payment that existed
     * before this column and any a user left blank. It is not zero: nothing
     * credited is not a thing a payment can be. The rate actually realised is
     * received_amount / amount, so it is not stored a second time to drift.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedBigInteger('received_amount')->nullable()->after('tds_section');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('received_amount');
        });
    }
};
