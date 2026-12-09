<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\PatrolScan;
use App\Models\PatrolSession;
use App\Models\Schedule;
use App\Models\SchedulePeriod;
use App\Models\Security;
use App\Models\SecurityTeam;
use App\Models\SecurityTeamMember;
use App\Models\Shift;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SecurityTeamDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_without_members_can_be_deleted(): void
    {
        [$admin, $team] = $this->makeTeamContext();

        $this->actingAs($admin)->delete(route('admin.security-team.destroy', $team->id))
            ->assertRedirect(route('admin.security-team.index'));

        $this->assertDatabaseMissing('security_teams', ['id' => $team->id]);
    }

    public function test_team_with_active_and_history_members_can_be_deleted_and_security_can_join_other_team(): void
    {
        [$admin, $team, $security, $unit, $post] = $this->makeTeamContext();

        SecurityTeamMember::create([
            'security_team_id' => $team->id,
            'security_id' => $security->id,
            'joined_at' => '2026-01-01',
            'left_at' => null,
            'team_name' => $team->name,
            'team_code' => $team->code,
        ]);
        SecurityTeamMember::create([
            'security_team_id' => $team->id,
            'security_id' => $security->id,
            'joined_at' => '2025-01-01',
            'left_at' => '2025-12-31',
            'team_name' => $team->name,
            'team_code' => $team->code,
        ]);

        $this->actingAs($admin)->delete(route('admin.security-team.destroy', $team->id))
            ->assertRedirect(route('admin.security-team.index'));

        $this->assertDatabaseMissing('security_teams', ['id' => $team->id]);
        $this->assertDatabaseMissing('security_team_members', ['security_team_id' => $team->id]);
        $this->assertDatabaseCount('security_team_members', 0);

        // Security can join another team after deletion.
        $team2 = SecurityTeam::create([
            'security_post_id' => $post->id,
            'name' => 'Regu B',
            'code' => 'B',
            'is_active' => true,
        ]);
        $response = $this->actingAs($admin)->post(route('admin.security-team.member.store', $team2->id), [
            'security_id' => $security->id,
            'joined_at' => '2026-12-10',
        ]);
        $response->assertRedirect();
        $this->assertDatabaseHas('security_team_members', [
            'security_team_id' => $team2->id,
            'security_id' => $security->id,
            'left_at' => null,
        ]);
    }

    public function test_team_with_period_schedule_attendance_patrol_history_can_be_deleted_and_history_kept(): void
    {
        [$admin, $team, $security, $unit, $post] = $this->makeTeamContext();

        $shift = Shift::create([
            'unit_id' => $unit->id,
            'name' => 'Pagi',
            'code' => 'PAGI',
            'start_time' => '07:00:00',
            'end_time' => '15:00:00',
            'end_day_offset' => 0,
            'type' => Shift::TYPE_WORKING,
            'is_active' => true,
        ]);

        $period = SchedulePeriod::create([
            'unit_id' => $unit->id,
            'security_post_id' => $post->id,
            'security_team_id' => $team->id,
            'security_team_name' => $team->name,
            'security_team_code' => $team->code,
            'name' => 'Periode 1',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'status' => SchedulePeriod::STATUS_ACTIVE,
            'created_by' => $admin->id,
        ]);
        $member = $period->members()->create(['security_id' => $security->id, 'schedule_pattern_id' => null, 'start_offset' => 0]);
        $schedule = Schedule::create([
            'schedule_period_id' => $period->id,
            'schedule_period_member_id' => $member->id,
            'security_id' => $security->id,
            'shift_id' => $shift->id,
            'security_post_id' => $post->id,
            'date' => '2026-12-07',
            'source' => Schedule::SOURCE_SYSTEM_GENERATED,
            'created_by' => $admin->id,
        ]);

        $attendance = AttendanceRecord::create([
            'schedule_id' => $schedule->id,
            'schedule_period_id' => $period->id,
            'security_id' => $security->id,
            'security_post_id' => $post->id,
            'shift_id' => $shift->id,
            'work_date' => '2026-12-07',
            'security_name' => $security->full_name,
            'unit_id' => $unit->id,
            'unit_name' => $unit->unit_name,
            'security_team_id' => $team->id,
            'security_team_name' => $team->name,
            'security_post_name' => $post->name,
            'shift_name' => $shift->name,
            'shift_code' => $shift->code,
            'shift_type' => $shift->type,
            'shift_start_time' => $shift->start_time,
            'shift_end_time' => $shift->end_time,
            'shift_end_day_offset' => 0,
            'scheduled_start_at' => Carbon::parse('2026-12-07 00:00:00', 'UTC'),
            'scheduled_end_at' => Carbon::parse('2026-12-07 08:00:00', 'UTC'),
            'status' => AttendanceRecord::STATUS_CHECKED_IN,
            'check_in_at' => Carbon::parse('2026-12-07 00:05:00', 'UTC'),
        ]);

        $session = PatrolSession::create([
            'schedule_period_id' => $period->id,
            'security_team_id' => $team->id,
            'security_post_id' => $post->id,
            'security_post_id_key' => $post->id,
            'unit_id' => $unit->id,
            'shift_id' => $shift->id,
            'work_date' => '2026-12-07',
            'team_name' => $team->name,
            'team_code' => $team->code,
            'post_name' => $post->name,
            'post_code' => $post->post_code,
            'unit_name' => $unit->unit_name,
            'unit_code' => $unit->unit_code,
            'shift_name' => $shift->name,
            'shift_code' => $shift->code,
            'shift_type' => $shift->type,
            'shift_start_time' => $shift->start_time,
            'shift_end_time' => $shift->end_time,
            'shift_end_day_offset' => 0,
            'status' => PatrolSession::STATUS_COMPLETED,
        ]);
        $session->members()->create([
            'schedule_id' => $schedule->id,
            'security_id' => $security->id,
            'security_name' => $security->full_name,
            'security_registration_number' => $security->registration_number,
        ]);
        $scan = PatrolScan::create([
            'patrol_session_id' => $session->id,
            'patrol_point_id' => 999999, // no FK in this minimal setup
            'security_id' => $security->id,
            'patrol_point_name' => 'Titik A',
            'patrol_point_qr_code' => 'qr-a',
            'security_name' => $security->full_name,
            'scanned_at' => Carbon::parse('2026-12-07 01:00:00', 'UTC'),
        ]);

        $this->actingAs($admin)->delete(route('admin.security-team.destroy', $team->id))
            ->assertRedirect(route('admin.security-team.index'));

        $this->assertDatabaseMissing('security_teams', ['id' => $team->id]);
        $this->assertDatabaseMissing('schedule_periods', ['id' => $period->id]);
        $this->assertDatabaseMissing('schedule_period_members', ['id' => $member->id]);
        $this->assertDatabaseMissing('schedules', ['id' => $schedule->id]);

        $this->assertDatabaseHas('attendance_records', [
            'id' => $attendance->id,
            'schedule_id' => null,
            'schedule_period_id' => null,
            'security_team_id' => null,
            'security_team_name' => $team->name,
            'security_name' => $security->full_name,
            'check_in_at' => '2026-12-07 00:05:00',
        ]);
        $this->assertDatabaseHas('patrol_sessions', [
            'id' => $session->id,
            'schedule_period_id' => null,
            'security_team_id' => null,
            'team_name' => $team->name,
            'team_code' => $team->code,
            'status' => PatrolSession::STATUS_COMPLETED,
        ]);
        $this->assertDatabaseHas('patrol_session_members', [
            'patrol_session_id' => $session->id,
            'security_id' => $security->id,
            'schedule_id' => null,
            'security_name' => $security->full_name,
        ]);
        $this->assertDatabaseHas('patrol_scans', ['id' => $scan->id, 'patrol_session_id' => $session->id]);
    }

    private function makeTeamContext(): array
    {
        $unit = Unit::create(['unit_name' => 'Unit A', 'unit_code' => 'UA']);
        $post = \App\Models\SecurityPost::create([
            'unit_id' => $unit->id,
            'name' => 'Pos 1',
            'post_code' => 'P1',
            'address' => 'Alamat',
        ]);
        $admin = User::factory()->create(['role' => 'superadmin', 'unit_id' => null]);
        $secUser = User::factory()->create(['role' => 'security', 'unit_id' => $unit->id]);
        $security = Security::create([
            'user_id' => $secUser->id,
            'full_name' => 'Satpam 1',
            'registration_number' => 'REG1',
        ]);
        $team = SecurityTeam::create([
            'security_post_id' => $post->id,
            'name' => 'Regu A',
            'code' => 'A',
            'is_active' => true,
        ]);

        return [$admin, $team, $security, $unit, $post];
    }
}
