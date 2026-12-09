<?php

namespace Tests\Feature\Admin;

use App\Models\Schedule;
use App\Models\SchedulePeriod;
use App\Models\SecurityTeam;
use Tests\Feature\Scheduling\SchedulingTestCase;

class ScheduleAdjustmentAjaxTest extends SchedulingTestCase
{
    public function test_ajax_adjustment_returns_200_json_and_persists_change(): void
    {
        [$period, $admin, $target, $workShift, $post] = $this->prepareContext();

        $response = $this->actingAs($admin)->put(
            "/admin/schedule-period/{$period->id}/schedule/{$target->id}",
            [
                'shift_id' => $workShift->id,
                'security_post_id' => $post->id,
                'notes' => 'Penyesuaian operasional.',
            ],
            ['Accept' => 'application/json']
        );

        $response->assertOk();
        $response->assertJson(['message' => 'Jadwal berhasil disesuaikan secara manual.']);

        $target->refresh();
        $this->assertSame($workShift->id, $target->shift_id);
        $this->assertSame($post->id, $target->security_post_id);
        $this->assertSame(Schedule::SOURCE_ADJUSTMENT, $target->source);
        $this->assertSame('Penyesuaian operasional.', $target->notes);
    }

    public function test_non_ajax_adjustment_still_redirects(): void
    {
        [$period, $admin, $target, $workShift, $post] = $this->prepareContext();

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
        $this->assertSame($workShift->id, $target->fresh()->shift_id);
    }

    public function test_validation_failure_before_commit_returns_422_and_keeps_data(): void
    {
        [$period, $admin, $target, $workShift] = $this->prepareContext();

        $before = $target->fresh();

        $response = $this->actingAs($admin)->put(
            "/admin/schedule-period/{$period->id}/schedule/{$target->id}",
            [
                'shift_id' => $workShift->id,
                'security_post_id' => '',
                'notes' => 'Tanpa pos.',
            ],
            ['Accept' => 'application/json']
        );

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['security_post_id']);

        $target->refresh();
        $this->assertSame($before->shift_id, $target->shift_id);
        $this->assertSame($before->source, $target->source);
    }

    public function test_unchanged_values_return_422_not_500(): void
    {
        [$period, $admin, $target, $workShift, $post] = $this->prepareContext(initialWork: true);

        $response = $this->actingAs($admin)->put(
            "/admin/schedule-period/{$period->id}/schedule/{$target->id}",
            [
                'shift_id' => $workShift->id,
                'security_post_id' => $post->id,
                'notes' => 'Tidak berubah.',
            ],
            ['Accept' => 'application/json']
        );

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['shift_id']);
    }

    /**
     * @return array{0: SchedulePeriod, 1: \App\Models\User, 2: Schedule, 3: \App\Models\Shift, 4: \App\Models\SecurityPost}
     */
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

        return [$period, $admin, $target, $workShift, $post];
    }
}
