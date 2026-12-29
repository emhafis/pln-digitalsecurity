<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('schedule_period_members', 'sort_order')) {
            Schema::table('schedule_period_members', function (Blueprint $table) {
                $table->unsignedInteger('sort_order')->default(0)->after('start_offset');
            });
        }

        if (Schema::hasTable('schedule_period_members') && Schema::hasTable('securities')) {
            $driver = Schema::getConnection()->getDriverName();

            if ($driver === 'mysql') {
                DB::statement("
                    UPDATE schedule_period_members spm
                    INNER JOIN (
                        SELECT spm2.id,
                               ROW_NUMBER() OVER (
                                   PARTITION BY spm2.schedule_period_id
                                   ORDER BY s2.full_name, spm2.id
                               ) - 1 AS rn
                        FROM schedule_period_members spm2
                        INNER JOIN securities s2 ON s2.id = spm2.security_id
                    ) ranked ON ranked.id = spm.id
                    SET spm.sort_order = ranked.rn
                ");
            } else {
                $periodIds = DB::table('schedule_period_members')->distinct()->pluck('schedule_period_id');
                foreach ($periodIds as $periodId) {
                    $rows = DB::table('schedule_period_members')
                        ->join('securities', 'securities.id', '=', 'schedule_period_members.security_id')
                        ->where('schedule_period_members.schedule_period_id', $periodId)
                        ->orderBy('securities.full_name')
                        ->orderBy('schedule_period_members.id')
                        ->get(['schedule_period_members.id']);
                    $i = 0;
                    foreach ($rows as $row) {
                        DB::table('schedule_period_members')->where('id', $row->id)->update(['sort_order' => $i++]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('schedule_period_members', 'sort_order')) {
            Schema::table('schedule_period_members', function (Blueprint $table) {
                $table->dropColumn('sort_order');
            });
        }
    }
};
