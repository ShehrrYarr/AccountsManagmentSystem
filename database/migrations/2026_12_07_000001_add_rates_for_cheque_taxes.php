<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Taxes on govt cheques: after a cheque is deposited, the taxes paid to the govt on it are taken
 * from it (out of the cheque's bank) and charged to the department, so the department ledger shows
 * the cheque in full and each tax out. They are worked out as a percentage of the cheque amount:
 * each tax gets a default rate, and each cheque keeps the rate it was charged at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('taxes', function (Blueprint $table) {
            $table->decimal('rate', 5, 2)->nullable()->after('name'); // default %, filled in on cheques
        });

        Schema::table('payment_taxes', function (Blueprint $table) {
            $table->decimal('rate', 5, 2)->nullable()->after('tax_id'); // % of the cheque (cheques only)
        });
    }

    public function down(): void
    {
        Schema::table('payment_taxes', fn (Blueprint $table) => $table->dropColumn('rate'));
        Schema::table('taxes', fn (Blueprint $table) => $table->dropColumn('rate'));
    }
};
