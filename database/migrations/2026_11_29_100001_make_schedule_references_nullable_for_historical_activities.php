<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Attendance/patrol historical records must survive deletion of schedules/periods.
        $this->makeNullableWithNullOnDelete('attendance_records', 'attendance_records_schedule_id_foreign', 'schedule_id', 'schedules');
        $this->makeNullableWithNullOnDelete('attendance_records', 'attendance_records_schedule_period_id_foreign', 'schedule_period_id', 'schedule_periods');
        $this->makeNullableWithNullOnDelete('patrol_sessions', 'patrol_sessions_schedule_period_id_foreign', 'schedule_period_id', 'schedule_periods');
        $this->makeNullableWithNullOnDelete('patrol_session_members', 'patrol_session_members_schedule_id_foreign', 'schedule_id', 'schedules');
    }

    public function down(): void
    {
        // Irreversible safely.
    }

    private function makeNullableWithNullOnDelete(string $table, string $foreignName, string $column, string $referencesTable): void
    {
        $driver = Schema::getConnection()->getDriverName();

        try {
            Schema::table($table, function (Blueprint $blueprint) use ($foreignName) {
                $blueprint->dropForeign($foreignName);
            });
        } catch (\Throwable $e) {
            try {
                Schema::table($table, function (Blueprint $blueprint) use ($column) {
                    $blueprint->dropForeign([$column]);
                });
            } catch (\Throwable $e2) {
            }
        }

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE `{$table}` MODIFY `{$column}` BIGINT UNSIGNED NULL");
        } elseif ($driver === 'sqlite') {
            // no-op for sqlite test environments
        } else {
            DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} DROP NOT NULL");
        }

        try {
            Schema::table($table, function (Blueprint $blueprint) use ($column, $referencesTable) {
                $blueprint->foreign($column)
                    ->references('id')
                    ->on($referencesTable)
                    ->nullOnDelete();
            });
        } catch (\Throwable $e) {
        }
    }
};
