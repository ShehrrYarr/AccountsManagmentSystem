<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which taxes are columns on the Govt Cheques table: picked from the Taxes list with "+ Tax" and
 * taken off with × (only while no cheque has an amount in it). The taxes shown until now
 * (every tax turned on) stay as columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('taxes', function (Blueprint $table) {
            $table->boolean('on_cheques')->default(false)->after('is_active');
        });

        DB::table('taxes')->where('is_active', true)->update(['on_cheques' => true]);
        DB::table('taxes')->whereIn('id', DB::table('cheque_taxes')->select('tax_id'))->update(['on_cheques' => true]);
    }

    public function down(): void
    {
        Schema::table('taxes', fn (Blueprint $table) => $table->dropColumn('on_cheques'));
    }
};
