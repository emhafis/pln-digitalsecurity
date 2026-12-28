<?php

namespace Tests\Feature\Admin;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSetting;
use App\Models\Schedule;
use App\Models\SchedulePeriod;
use App\Models\SecurityTeam;
use App\Models\Shift;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Scheduling\SchedulingTestCase;

class ScheduleOffDayAdjustmentTest extends SchedulingTestCase
{
    use RefreshDatabase;

    public function test_day_off_schedule_can_be_changed_to_shift_even_when_attendance_snapshot_is_locked(): void
    {
        [$period, $admin, $target, $workShift, $post] = $this->prepareContext(initialWork: false);
        $this->seedAttendanceSetting();

        AttendanceRecord::create([
            'schedule_id' => $target->id,
            'schedule_period_id' => $period->id,
            'security_id' => $target->security_id,
            'security_post_id' => null,
            'shift_id' => $target->shift_id,
            'work_date' => $target->date->toDateString(),
            'security_name' => 'Aulia Syilmi Bakara',
            'unit_id' => $period->unit_id,
            'unit_name' => $period->unit?->unit_name ?? 'Unit',
            'security_post_name' => '-',
            'shift_name' => 'Lepas Dinas',
            'shift_code' => 'OFF',
            'shift_type' => Shift::TYPE_DAY_OFF,
            'status' => AttendanceRecord::STATUS_DAY_OFF,
            'snapshot_locked_at' => now(),
        ]);

        $response = $this->actingAs($admin)->putJson(
            "/admin/schedule-period/{$period->id}/schedule/{$target->id}",
            [
                'shift_id' => $workShift->id,
                'security_post_id' => $post->id,
                'notes' => 'Ganti libur jadi masuk.',
            ]
        );

        $response->assertOk();
        $response->assertJson(['message' => 'Jadwal berhasil disesuaikan secara manual.']);

        $target->refresh();
        $this->assertSame($workShift->id, $target->shift_id);
        $this->assertSame(Schedule::SOURCE_ADJUSTMENT, $target->source);

        $record = AttendanceRecord::query()->where('schedule_id', $target->id)->firstOrFail();
        $this->assertSame(Shift::TYPE_WORKING, $record->shift_type);
        $this->assertSame(AttendanceRecord::STATUS_SCHEDULED, $record->status);
        $this->assertNull($record->snapshot_locked_at);
        $this->assertNull($record->check_in_at);
    }

    public function test_shift_schedule_can_be_changed_to_day_off_and_only_target_record_changes(): void
    {
        [$period, $admin, $target, $workShift, $post, $dayOff] = $this->prepareContext(initialWork: true);
        $this->seedAttendanceSetting();
        $other = Schedule::query()->where('schedule_period_id', $period->id)->whereKeyNot($target->id)->firstOrFail();

        AttendanceRecord::create($this->attendancePayload($period, $target, $workShift, $post->id, Shift::TYPE_WORKING, AttendanceRecord::STATUS_SCHEDULED));
        AttendanceRecord::create($this->attendancePayload($period, $other, $workShift, $post->id, Shift::TYPE_WORKING, AttendanceRecord::STATUS_SCHEDULED));

        $response = $this->actingAs($admin)->putJson(
            "/admin/schedule-period/{$period->id}/schedule/{$target->id}",
            [
                'shift_id' => $dayOff->id,
                'security_post_id' => '',
                'notes' => 'Ubah jadi libur.',
            ]
        );

        $response->assertOk();
        $target->refresh();
        $this->assertSame($dayOff->id, $target->shift_id);
        $this->assertNull($target->security_post_id);

        $record = AttendanceRecord::query()->where('schedule_id', $target->id)->firstOrFail();
        $this->assertSame(Shift::TYPE_DAY_OFF, $record->shift_type);
        $this->assertSame(AttendanceRecord::STATUS_DAY_OFF, $record->status);
        $this->assertNotNull($record->snapshot_locked_at);

        $otherRecord = AttendanceRecord::query()->where('schedule_id', $other->id)->firstOrFail();
        $this->assertSame(Shift::TYPE_WORKING, $otherRecord->shift_type);
        $this->assertSame(AttendanceRecord::STATUS_SCHEDULED, $otherRecord->status);
        $this->assertNull($otherRecord->snapshot_locked_at);
    }

    public function test_schedule_with_real_attendance_history_still_cannot_be_changed(): void
    {
        [$period, $admin, $target, $workShift, $post] = $this->prepareContext(initialWork: false);
        $this->seedAttendanceSetting();

        AttendanceRecord::create(array_merge(
            $this->attendancePayload($period, $target, $target->shift, null, Shift::TYPE_DAY_OFF, AttendanceRecord::STATUS_DAY_OFF),
            [
                'snapshot_locked_at' => now(),
                'check_in_at' => now(),
            ]
        ));

        $response = $this->actingAs($admin)->putJson(
            "/admin/schedule-period/{$period->id}/schedule/{$target->id}",
            [
                'shift_id' => $workShift->id,
                'security_post_id' => $post->id,
                'notes' => 'Coba ubah.',
            ]
        );

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['schedule']);
        $this->assertSame($target->shift_id, $target->fresh()->shift_id);
    }

    private function prepareContext(bool $initialWork = false): array
    {
        $unit = $this->createUnit();
        $post = $this->createPost($unit);
        $admin = $this->createAdmin($unit);

        $team = SecurityTeam::create([
            'unit_id' => $unit->id,
            'name' => 'A',
            'code' => 'A',
            'is_active' => true,
        ]);

        $period = SchedulePeriod::create([
            'unit_id' => $unit->id,
            'security_post_id' => $post->id,
            'security_team_id' => $team->id,
            'name' => 'Periode Manual',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-03',
            'status' => SchedulePeriod::STATUS_DRAFT,
            'method' => SchedulePeriod::METHOD_MANUAL,
            'created_by' => $admin->id,
        ]);

        $dayOff = $this->createShift($unit, 'Lepas Dinas', 'OFF', ['type' => 'day_off']);
        $workShift = $this->createShift($unit, 'Malam', 'MALAM', [
            'start_time' => '00:00',
            'end_time' => '08:00',
        ]);

        $security = $this->createSecurity($unit, 'Aulia Syilmi Bakara');
        $member = $period->addMember($security, null);

        $initialShift = $initialWork ? $workShift : $dayOff;
        $initialPost = $initialWork ? $post->id : null;

        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $date) {
            Schedule::create([
                'schedule_period_id' => $period->id,
                'schedule_period_member_id' => $member->id,
                'security_id' => $security->id,
                'shift_id' => $initialShift->id,
                'security_post_id' => $initialPost,
                'date' => $date,
                'source' => Schedule::SOURCE_MANUAL,
                'created_by' => $admin->id,
            ]);
        }

        $target = Schedule::query()
            ->where('schedule_period_id', $period->id)
            ->orderBy('date')
            ->firstOrFail();

        return [$period, $admin, $target, $workShift, $post, $dayOff];
    }

    private function seedAttendanceSetting(): void
    {
        AttendanceSetting::query()->create([
            'gps_radius_meters' => 50,
            'check_in_open_minutes' => 15,
            'late_tolerance_minutes' => 5,
            'early_checkout_tolerance_minutes' => 0,
            'checkout_close_minutes' => 60,
            'max_gps_accuracy_meters' => 50,
        ]);
    }

    private function attendancePayload(SchedulePeriod $period, Schedule $schedule, $shift, $postId, string $shiftType, string $status): array
    {
        return [
            'schedule_id' => $schedule->id,
            'schedule_period_id' => $period->id,
            'security_id' => $schedule->security_id,
            'security_post_id' => $postId,
            'shift_id' => $shift->id,
            'work_date' => $schedule->date->toDateString(),
            'security_name' => 'Aulia Syilmi Bakara',
            'unit_id' => $period->unit_id,
            'unit_name' => 'Unit',
            'security_post_name' => $postId ? 'Pos' : '-',
            'shift_name' => $shift->name,
            'shift_code' => $shift->code,
            'shift_type' => $shiftType,
            'status' => $status,
            'snapshot_locked_at' => $shiftType === Shift::TYPE_DAY_OFF ? now() : null,
        ];
    }
}
