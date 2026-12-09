<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('schedule_periods', 'method')) {
            Schema::table('schedule_periods', function (Blueprint $table) {
                $table->string('method', 16)->default('rotation')->after('status');
            });
        }

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `schedules` MODIFY `source` ENUM('system_generated', 'adjustment', 'manual') NOT NULL DEFAULT 'system_generated'");
        } else {
            Schema::table('schedules', function (Blueprint $table) {
                $table->string('source', 20)->default('system_generated')->change();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('schedule_periods', 'method')) {
            Schema::table('schedule_periods', function (Blueprint $table) {
                $table->dropColumn('method');
            });
        }

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            $hasManual = DB::table('schedules')->where('source', 'manual')->exists();

            if (! $hasManual) {
                DB::statement("ALTER TABLE `schedules` MODIFY `source` ENUM('system_generated', 'adjustment') NOT NULL DEFAULT 'system_generated'");
            }
        }
    }
};
