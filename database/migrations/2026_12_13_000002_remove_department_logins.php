<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Department logins are no longer used: any left are removed (with their app tokens and
 * sessions) and users lose their department link. Only admins and agents sign in.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('users')->where('role', 'department')->pluck('id');
        if ($ids->isNotEmpty()) {
            if (Schema::hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')->where('tokenable_type', 'user')->whereIn('tokenable_id', $ids)->delete();
            }
            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->whereIn('user_id', $ids)->delete();
            }
            DB::table('users')->whereIn('id', $ids)->delete();
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('department_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('department_id')->nullable()->after('role')->unique()->constrained()->restrictOnDelete();
        });
    }
};
