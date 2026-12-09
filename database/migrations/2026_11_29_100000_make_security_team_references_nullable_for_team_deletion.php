<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_periods', function (Blueprint $table) {
            if (!Schema::hasColumn('schedule_periods', 'security_team_name')) {
                $table->string('security_team_name')->nullable()->after('security_team_id');
            }
            if (!Schema::hasColumn('schedule_periods', 'security_team_code')) {
                $table->string('security_team_code')->nullable()->after('security_team_name');
            }
        });

        Schema::table('security_team_members', function (Blueprint $table) {
            if (!Schema::hasColumn('security_team_members', 'team_name')) {
                $table->string('team_name')->nullable()->after('security_team_id');
            }
            if (!Schema::hasColumn('security_team_members', 'team_code')) {
                $table->string('team_code')->nullable()->after('team_name');
            }
        });

        // Backfill snapshots (portable).
        DB::statement("UPDATE schedule_periods SET security_team_name = (SELECT name FROM security_teams WHERE security_teams.id = schedule_periods.security_team_id) WHERE security_team_id IS NOT NULL AND security_team_name IS NULL");
        DB::statement("UPDATE schedule_periods SET security_team_code = (SELECT code FROM security_teams WHERE security_teams.id = schedule_periods.security_team_id) WHERE security_team_id IS NOT NULL AND security_team_code IS NULL");
        DB::statement("UPDATE security_team_members SET team_name = (SELECT name FROM security_teams WHERE security_teams.id = security_team_members.security_team_id) WHERE security_team_id IS NOT NULL AND team_name IS NULL");
        DB::statement("UPDATE security_team_members SET team_code = (SELECT code FROM security_teams WHERE security_teams.id = security_team_members.security_team_id) WHERE security_team_id IS NOT NULL AND team_code IS NULL");

        $this->makeNullableWithNullOnDelete('security_team_members', 'security_team_members_security_team_id_foreign', 'security_team_id');
        $this->makeNullableWithNullOnDelete('schedule_periods', 'schedule_periods_security_team_id_foreign', 'security_team_id');
        $this->makeNullableWithNullOnDelete('attendance_records', 'attendance_records_security_team_id_foreign', 'security_team_id');
        $this->makeNullableWithNullOnDelete('patrol_sessions', 'patrol_sessions_security_team_id_foreign', 'security_team_id');
    }

    public function down(): void
    {
        // Irreversible safely: restoring NOT NULL/restrict would fail when nulls exist.
    }

    private function makeNullableWithNullOnDelete(string $table, string $foreignName, string $column): void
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
                // ignore
            }
        }

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE `{$table}` MODIFY `{$column}` BIGINT UNSIGNED NULL");
        } elseif ($driver === 'sqlite') {
            // SQLite cannot alter column nullability easily; tests using sqlite
            // should run with this migration's effect handled by schema rebuild/fresh.
            // For safety in sqlite test environments, skip modify.
        } else {
            DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} DROP NOT NULL");
        }

        // Re-add FK as nullOnDelete when supported.
        try {
            Schema::table($table, function (Blueprint $blueprint) use ($column) {
                $blueprint->foreign($column)
                    ->references('id')
                    ->on('security_teams')
                    ->nullOnDelete();
            });
        } catch (\Throwable $e) {
            // ignore (e.g. sqlite limitations in some contexts)
        }
    }
};
