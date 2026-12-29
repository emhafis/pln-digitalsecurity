<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            if (! Schema::hasColumn('schedules', 'shift_name')) {
                $table->string('shift_name')->nullable()->after('shift_id');
            }
            if (! Schema::hasColumn('schedules', 'shift_code')) {
                $table->string('shift_code')->nullable()->after('shift_name');
            }
            if (! Schema::hasColumn('schedules', 'shift_type')) {
                $table->string('shift_type', 20)->nullable()->after('shift_code');
            }
            if (! Schema::hasColumn('schedules', 'shift_start_time')) {
                $table->time('shift_start_time')->nullable()->after('shift_type');
            }
            if (! Schema::hasColumn('schedules', 'shift_end_time')) {
                $table->time('shift_end_time')->nullable()->after('shift_start_time');
            }
            if (! Schema::hasColumn('schedules', 'shift_end_day_offset')) {
                $table->unsignedTinyInteger('shift_end_day_offset')->default(0)->after('shift_end_time');
            }
        });

        // 1) Prefer attendance record snapshot (historical truth) when present.
        $this->backfillFromAttendanceRecords();

        // 2) Then patrol session snapshot for schedules without attendance record.
        $this->backfillFromPatrolSessions();

        // 3) Finally fall back to current master shift for remaining rows.
        $this->backfillFromShifts();
    }

    public function down(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $columns = [
                'shift_name',
                'shift_code',
                'shift_type',
                'shift_start_time',
                'shift_end_time',
                'shift_end_day_offset',
            ];

            foreach ($columns as $column) {
                if (Schema::hasColumn('schedules', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    private function backfillFromAttendanceRecords(): void
    {
        if (! Schema::hasTable('attendance_records')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement("
                UPDATE schedules s
                INNER JOIN attendance_records ar ON ar.schedule_id = s.id
                SET
                    s.shift_name = COALESCE(s.shift_name, ar.shift_name),
                    s.shift_code = COALESCE(s.shift_code, ar.shift_code),
                    s.shift_type = COALESCE(s.shift_type, ar.shift_type),
                    s.shift_start_time = COALESCE(s.shift_start_time, ar.shift_start_time),
                    s.shift_end_time = COALESCE(s.shift_end_time, ar.shift_end_time),
                    s.shift_end_day_offset = COALESCE(s.shift_end_day_offset, ar.shift_end_day_offset, 0)
                WHERE s.shift_id IS NOT NULL
                  AND s.shift_name IS NULL
            ");

            return;
        }

        // SQLite / others: row-by-row.
        DB::table('schedules')
            ->whereNotNull('shift_id')
            ->whereNull('shift_name')
            ->orderBy('id')
            ->chunkById(200, function ($schedules): void {
                $ids = $schedules->pluck('id')->all();
                $records = DB::table('attendance_records')
                    ->whereIn('schedule_id', $ids)
                    ->get(['schedule_id', 'shift_name', 'shift_code', 'shift_type', 'shift_start_time', 'shift_end_time', 'shift_end_day_offset'])
                    ->keyBy('schedule_id');

                foreach ($schedules as $schedule) {
                    $record = $records->get($schedule->id);
                    if ($record === null || $record->shift_name === null) {
                        continue;
                    }

                    DB::table('schedules')->where('id', $schedule->id)->update([
                        'shift_name' => $record->shift_name,
                        'shift_code' => $record->shift_code,
                        'shift_type' => $record->shift_type,
                        'shift_start_time' => $record->shift_start_time,
                        'shift_end_time' => $record->shift_end_time,
                        'shift_end_day_offset' => (int) ($record->shift_end_day_offset ?? 0),
                    ]);
                }
            });
    }

    private function backfillFromPatrolSessions(): void
    {
        if (! Schema::hasTable('patrol_sessions') || ! Schema::hasTable('patrol_session_members')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement("
                UPDATE schedules s
                INNER JOIN patrol_session_members psm ON psm.schedule_id = s.id
                INNER JOIN patrol_sessions ps ON ps.id = psm.patrol_session_id
                SET
                    s.shift_name = COALESCE(s.shift_name, ps.shift_name),
                    s.shift_code = COALESCE(s.shift_code, ps.shift_code),
                    s.shift_type = COALESCE(s.shift_type, ps.shift_type),
                    s.shift_start_time = COALESCE(s.shift_start_time, ps.shift_start_time),
                    s.shift_end_time = COALESCE(s.shift_end_time, ps.shift_end_time),
                    s.shift_end_day_offset = COALESCE(s.shift_end_day_offset, ps.shift_end_day_offset, 0)
                WHERE s.shift_id IS NOT NULL
                  AND s.shift_name IS NULL
            ");

            return;
        }

        DB::table('schedules')
            ->whereNotNull('shift_id')
            ->whereNull('shift_name')
            ->orderBy('id')
            ->chunkById(200, function ($schedules): void {
                $ids = $schedules->pluck('id')->all();
                $sessions = DB::table('patrol_session_members')
                    ->join('patrol_sessions', 'patrol_sessions.id', '=', 'patrol_session_members.patrol_session_id')
                    ->whereIn('patrol_session_members.schedule_id', $ids)
                    ->orderByDesc('patrol_sessions.id')
                    ->get([
                        'patrol_session_members.schedule_id',
                        'patrol_sessions.shift_name',
                        'patrol_sessions.shift_code',
                        'patrol_sessions.shift_type',
                        'patrol_sessions.shift_start_time',
                        'patrol_sessions.shift_end_time',
                        'patrol_sessions.shift_end_day_offset',
                    ])
                    ->unique('schedule_id')
                    ->keyBy('schedule_id');

                foreach ($schedules as $schedule) {
                    $session = $sessions->get($schedule->id);
                    if ($session === null || $session->shift_name === null) {
                        continue;
                    }

                    DB::table('schedules')->where('id', $schedule->id)->update([
                        'shift_name' => $session->shift_name,
                        'shift_code' => $session->shift_code,
                        'shift_type' => $session->shift_type,
                        'shift_start_time' => $session->shift_start_time,
                        'shift_end_time' => $session->shift_end_time,
                        'shift_end_day_offset' => (int) ($session->shift_end_day_offset ?? 0),
                    ]);
                }
            });
    }

    private function backfillFromShifts(): void
    {
        if (! Schema::hasTable('shifts')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement("
                UPDATE schedules s
                INNER JOIN shifts sh ON sh.id = s.shift_id
                SET
                    s.shift_name = COALESCE(s.shift_name, sh.name),
                    s.shift_code = COALESCE(s.shift_code, sh.code),
                    s.shift_type = COALESCE(s.shift_type, sh.type),
                    s.shift_start_time = COALESCE(s.shift_start_time, sh.start_time),
                    s.shift_end_time = COALESCE(s.shift_end_time, sh.end_time),
                    s.shift_end_day_offset = COALESCE(s.shift_end_day_offset, sh.end_day_offset, 0)
                WHERE s.shift_id IS NOT NULL
                  AND s.shift_name IS NULL
            ");

            return;
        }

        DB::table('schedules')
            ->whereNotNull('shift_id')
            ->whereNull('shift_name')
            ->orderBy('id')
            ->chunkById(200, function ($schedules): void {
                $shiftIds = $schedules->pluck('shift_id')->filter()->unique()->all();
                $shifts = DB::table('shifts')
                    ->whereIn('id', $shiftIds)
                    ->get(['id', 'name', 'code', 'type', 'start_time', 'end_time', 'end_day_offset'])
                    ->keyBy('id');

                foreach ($schedules as $schedule) {
                    $shift = $shifts->get($schedule->shift_id);
                    if ($shift === null) {
                        continue;
                    }

                    DB::table('schedules')->where('id', $schedule->id)->update([
                        'shift_name' => $shift->name,
                        'shift_code' => $shift->code,
                        'shift_type' => $shift->type,
                        'shift_start_time' => $shift->start_time,
                        'shift_end_time' => $shift->end_time,
                        'shift_end_day_offset' => (int) ($shift->end_day_offset ?? 0),
                    ]);
                }
            });
    }
};
