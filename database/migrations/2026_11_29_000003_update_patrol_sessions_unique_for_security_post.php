<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('patrol_sessions', 'security_post_id_key')) {
            Schema::table('patrol_sessions', function (Blueprint $table) {
                $table->unsignedBigInteger('security_post_id_key')->nullable()->after('security_post_id');
            });
        }

        DB::statement("UPDATE patrol_sessions SET security_post_id_key = COALESCE(security_post_id, 0)");

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE patrol_sessions MODIFY security_post_id_key BIGINT UNSIGNED NOT NULL DEFAULT 0");
        }

        // Drop old unique first (conflicts with same-date/shift different post)
        try {
            Schema::table('patrol_sessions', function (Blueprint $table) {
                $table->dropUnique('patrol_sessions_period_date_shift_unique');
            });
        } catch (\Throwable $e) {
            // ignore
        }

        // Add new unique if missing
        $hasNew = false;
        try {
            $indexes = DB::select("SHOW INDEX FROM patrol_sessions WHERE Key_name = 'patrol_sessions_period_date_shift_post_unique'");
            $hasNew = !empty($indexes);
        } catch (\Throwable $e) {
            $hasNew = false;
        }
        if (!$hasNew) {
            Schema::table('patrol_sessions', function (Blueprint $table) {
                $table->unique(
                    ['schedule_period_id', 'work_date', 'shift_id', 'security_post_id_key'],
                    'patrol_sessions_period_date_shift_post_unique'
                );
            });
        }
    }

    public function down(): void
    {
        try {
            Schema::table('patrol_sessions', function (Blueprint $table) {
                $table->dropUnique('patrol_sessions_period_date_shift_post_unique');
            });
        } catch (\Throwable $e) {}

        try {
            Schema::table('patrol_sessions', function (Blueprint $table) {
                $table->unique(['schedule_period_id', 'work_date', 'shift_id'], 'patrol_sessions_period_date_shift_unique');
            });
        } catch (\Throwable $e) {}

        if (Schema::hasColumn('patrol_sessions', 'security_post_id_key')) {
            Schema::table('patrol_sessions', function (Blueprint $table) {
                $table->dropColumn('security_post_id_key');
            });
        }
    }
};
