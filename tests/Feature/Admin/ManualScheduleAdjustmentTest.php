<?php

namespace Tests\Feature\Admin;

use App\Models\Schedule;
use App\Models\SchedulePeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Scheduling\SchedulingTestCase;

class ManualScheduleAdjustmentTest extends SchedulingTestCase
{
    use RefreshDatabase;

    public function test_day_off_can_be_changed_to_work_shift_with_valid_post(): void
    {
        [$period, $admin, $schedules, $workShift, $post] = $this->prepareManualContext();
        $target = $schedules->first();

        $response = $this->actingAs($admin)->put(
            "/admin/schedule-period/{$period->id}/schedule/{$target->id}",
            [
                'shift_id' => $workShift->id,
                'security_post_id' => $post->id,
                'notes' => 'Penyesuaian operasional.',
            ]
        );

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $target->refresh();
        $this->assertSame($workShift->id, $target->shift_id);
        $this->assertSame($post->id, $target->security_post_id);
        $this->assertSame(Schedule::SOURCE_ADJUSTMENT, $target->source);
    }

    public function test_valid_post_in_same_unit_can_be_saved_when_period_post_is_null(): void
    {
        [$period, $admin, $schedules, $workShift, $post] = $this->prepareManualContext(periodPost: null);
        $target = $schedules->first();

        $this->assertNull($period->fresh()->security_post_id);

        $response = $this->actingAs($admin)->put(
            "/admin/schedule-period/{$period->id}/schedule/{$target->id}",
            [
                'shift_id' => $workShift->id,
                'security_post_id' => $post->id,
                'notes' => 'Penyesuaian operasional.',
            ]
        );

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        $this->assertSame($post->id, $target->fresh()->security_post_id);
    }

    public function test_post_from_other_unit_is_rejected(): void
    {
        [$period, $admin, $schedules, $workShift] = $this->prepareManualContext();
        $otherUnit = $this->createUnit();
        $otherPost = $this->createPost($otherUnit);
        $target = $schedules->first();

        $response = $this->actingAs($admin)->put(
            "/admin/schedule-period/{$period->id}/schedule/{$target->id}",
            [
                'shift_id' => $workShift->id,
                'security_post_id' => $otherPost->id,
                'notes' => 'Penyesuaian operasional.',
            ]
        );

        $response->assertSessionHasErrors('security_post_id');
        $target->refresh();
        $this->assertNull($target->security_post_id);
        $this->assertSame(Schedule::SOURCE_SYSTEM_GENERATED, $target->source);
    }

    public function test_work_shift_without_post_is_rejected_for_manual_schedule(): void
    {
        [$period, $admin, $schedules, $workShift] = $this->prepareManualContext();
        $target = $schedules->first();

        $response = $this->actingAs($admin)->put(
            "/admin/schedule-period/{$period->id}/schedule/{$target->id}",
            [
                'shift_id' => $workShift->id,
                'security_post_id' => '',
                'notes' => 'Penyesuaian operasional.',
            ]
        );

        $response->assertSessionHasErrors('security_post_id');
        $this->assertNull($target->fresh()->security_post_id);
    }

    public function test_day_off_shift_without_post_can_be_saved_for_manual_schedule(): void
    {
        [$period, $admin, $schedules, $workShift, $post, $dayOff] = $this->prepareManualContext(withWorkSchedule: true);
        $target = $schedules->first();

        $response = $this->actingAs($admin)->put(
            "/admin/schedule-period/{$period->id}/schedule/{$target->id}",
            [
                'shift_id' => $dayOff->id,
                'security_post_id' => '',
                'notes' => 'Cuti/dinas lepas.',
            ]
        );

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $target->refresh();
        $this->assertSame($dayOff->id, $target->shift_id);
        $this->assertNull($target->security_post_id);
    }

    public function test_selected_post_is_persisted_on_schedule_row(): void
    {
        [$period, $admin, $schedules, $workShift, $post] = $this->prepareManualContext();
        $target = $schedules->first();

        $this->actingAs($admin)->put(
            "/admin/schedule-period/{$period->id}/schedule/{$target->id}",
            [
                'shift_id' => $workShift->id,
                'security_post_id' => $post->id,
                'notes' => 'Pindah pos.',
            ]
        )->assertSessionHasNoErrors();

        $this->assertDatabaseHas('schedules', [
            'id' => $target->id,
            'shift_id' => $workShift->id,
            'security_post_id' => $post->id,
        ]);
    }

    private function prepareManualContext(bool $withWorkSchedule = false, bool $periodPost = true): array
    {
        $unit = $this->createUnit();
        $post = $this->createPost($unit);
        $team = $this->createTeam($post);
        $admin = $this->createAdmin($unit);

        $period = SchedulePeriod::create([
            'unit_id' => $unit->id,
            'security_post_id' => $periodPost ? $post->id : null,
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

        $initialShift = $withWorkSchedule ? $workShift : $dayOff;
        $initialPost = $withWorkSchedule ? $post->id : null;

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

        $schedules = Schedule::query()->where('schedule_period_id', $period->id)->orderBy('date')->get();

        return [$period, $admin, $schedules, $workShift, $post, $dayOff];
    }
}
