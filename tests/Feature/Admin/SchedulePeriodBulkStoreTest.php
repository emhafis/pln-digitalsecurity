<?php

namespace Tests\Feature\Admin;

use App\Models\Schedule;
use App\Models\SchedulePattern;
use App\Models\SchedulePeriod;
use App\Models\Shift;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Scheduling\SchedulingTestCase;

class SchedulePeriodBulkStoreTest extends SchedulingTestCase
{
    public function test_bulk_store_one_team(): void
    {
        $unit = $this->createUnit();
        $post = $this->createPost($unit);
        $team = $this->createTeam($post);
        $admin = $this->createAdmin($unit);
        $security = $this->createSecurity($unit);
        $pattern = $this->createPattern($unit);

        $response = $this->actingAs($admin)->post('/admin/schedule-period/bulk', [
            'unit_id' => $unit->id,
            'security_post_id' => $post->id,
            'name' => 'Bulk Period',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => SchedulePeriod::STATUS_DRAFT,
            'teams' => [
                [
                    'security_team_id' => $team->id,
                    'members' => [
                        [
                            'security_id' => $security->id,
                            'schedule_pattern_id' => $pattern->id,
                            'rotation_day' => 3,
                        ],
                    ],
                ],
            ],
        ]);

        $response->assertRedirectContains('/admin/schedule-period/preview/');
        $response->assertSessionHasNoErrors();

        $this->assertSame(1, SchedulePeriod::query()->count());
        $period = SchedulePeriod::query()->firstOrFail();
        $this->assertSame($team->id, (int) $period->security_team_id);
        $this->assertSame(2, (int) $period->members()->firstOrFail()->start_offset);
    }

    public function test_bulk_store_multiple_teams_creates_distinct_periods(): void
    {
        $unit = $this->createUnit();
        $post = $this->createPost($unit);
        $alpha = $this->createTeam($post, 'A');
        $bravo = $this->createTeam($post, 'B');
        $admin = $this->createAdmin($unit);
        $securityA = $this->createSecurity($unit, 'Satpam A');
        $securityB = $this->createSecurity($unit, 'Satpam B');
        $pattern = $this->createPattern($unit);

        $response = $this->actingAs($admin)->post('/admin/schedule-period/bulk', [
            'unit_id' => $unit->id,
            'security_post_id' => $post->id,
            'name' => 'Bulk Period',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => SchedulePeriod::STATUS_DRAFT,
            'teams' => [
                [
                    'security_team_id' => $alpha->id,
                    'members' => [
                        ['security_id' => $securityA->id, 'schedule_pattern_id' => $pattern->id, 'start_offset' => 0],
                    ],
                ],
                [
                    'security_team_id' => $bravo->id,
                    'members' => [
                        ['security_id' => $securityB->id, 'schedule_pattern_id' => $pattern->id, 'start_offset' => 4],
                    ],
                ],
            ],
        ]);

        $response->assertRedirectContains('/admin/schedule-period/preview/');
        $response->assertSessionHasNoErrors();

        $periods = SchedulePeriod::query()->orderBy('id')->get();
        $this->assertCount(2, $periods);
        $this->assertNotSame($periods[0]->id, $periods[1]->id);
        $this->assertSame(4, (int) $periods[1]->members()->firstOrFail()->start_offset);
    }

    public function test_bulk_store_rolls_back_on_overlap(): void
    {
        $unit = $this->createUnit();
        $post = $this->createPost($unit);
        $alpha = $this->createTeam($post, 'A');
        $bravo = $this->createTeam($post, 'B');
        $admin = $this->createAdmin($unit);

        $existingPeriod = $this->createPeriod($unit, $post, $alpha, $admin, '2026-11-01', '2026-11-30');

        $response = $this->actingAs($admin)->post('/admin/schedule-period/bulk', [
            'unit_id' => $unit->id,
            'security_post_id' => $post->id,
            'name' => 'Bulk Period',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => SchedulePeriod::STATUS_DRAFT,
            'teams' => [
                [
                    'security_team_id' => $alpha->id,
                    'members' => [],
                ],
                [
                    'security_team_id' => $bravo->id,
                    'members' => [],
                ],
            ],
        ]);

        $response->assertSessionHasErrors();
        $this->assertSame(1, SchedulePeriod::query()->count());
        $this->assertSame($existingPeriod->id, (int) SchedulePeriod::query()->firstOrFail()->id);
    }

    public function test_bulk_store_rejects_team_from_another_post(): void
    {
        $unit = $this->createUnit();
        $post = $this->createPost($unit);
        $otherPost = $this->createPost($unit);
        $team = $this->createTeam($otherPost);
        $admin = $this->createAdmin($unit);

        $response = $this->actingAs($admin)->post('/admin/schedule-period/bulk', [
            'unit_id' => $unit->id,
            'security_post_id' => $post->id,
            'name' => 'Bulk Period',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => SchedulePeriod::STATUS_DRAFT,
            'teams' => [
                [
                    'security_team_id' => $team->id,
                    'members' => [],
                ],
            ],
        ]);

        $response->assertSessionHasErrors();
        $this->assertSame(0, SchedulePeriod::query()->count());
    }

    public function test_bulk_store_rejects_inactive_team(): void
    {
        $unit = $this->createUnit();
        $post = $this->createPost($unit);
        $team = $this->createTeam($post);
        $team->update(['is_active' => false]);
        $admin = $this->createAdmin($unit);

        $response = $this->actingAs($admin)->post('/admin/schedule-period/bulk', [
            'unit_id' => $unit->id,
            'security_post_id' => $post->id,
            'name' => 'Bulk Period',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => SchedulePeriod::STATUS_DRAFT,
            'teams' => [
                [
                    'security_team_id' => $team->id,
                    'members' => [],
                ],
            ],
        ]);

        $response->assertSessionHasErrors();
        $this->assertSame(0, SchedulePeriod::query()->count());
    }

    public function test_bulk_store_rejects_invalid_member(): void
    {
        $unit = $this->createUnit();
        $post = $this->createPost($unit);
        $team = $this->createTeam($post);
        $admin = $this->createAdmin($unit);
        $otherUnit = $this->createUnit();
        $outsider = $this->createSecurity($otherUnit);
        $pattern = $this->createPattern($unit);

        $response = $this->actingAs($admin)->post('/admin/schedule-period/bulk', [
            'unit_id' => $unit->id,
            'security_post_id' => $post->id,
            'name' => 'Bulk Period',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => SchedulePeriod::STATUS_DRAFT,
            'teams' => [
                [
                    'security_team_id' => $team->id,
                    'members' => [
                        [
                            'security_id' => $outsider->id,
                            'schedule_pattern_id' => $pattern->id,
                            'start_offset' => 0,
                        ],
                    ],
                ],
            ],
        ]);

        $response->assertSessionHasErrors();
        $this->assertSame(0, SchedulePeriod::query()->count());
    }

    public function test_bulk_store_rejects_unit_out_of_scope(): void
    {
        $unitA = $this->createUnit();
        $unitB = $this->createUnit();
        $postB = $this->createPost($unitB);
        $teamB = $this->createTeam($postB);
        $admin = $this->createAdmin($unitA);

        $response = $this->actingAs($admin)->post('/admin/schedule-period/bulk', [
            'unit_id' => $unitB->id,
            'security_post_id' => $postB->id,
            'name' => 'Bulk Period',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => SchedulePeriod::STATUS_DRAFT,
            'teams' => [
                [
                    'security_team_id' => $teamB->id,
                    'members' => [],
                ],
            ],
        ]);

        $response->assertSessionHasErrors('unit_id');
        $this->assertSame(0, SchedulePeriod::query()->count());
    }

    public function test_bulk_store_redirects_to_preview_and_creates_draft_periods(): void
    {
        $unit = $this->createUnit();
        $post = $this->createPost($unit);
        $alpha = $this->createTeam($post, 'A');
        $bravo = $this->createTeam($post, 'B');
        $admin = $this->createAdmin($unit);

        $response = $this->actingAs($admin)->post('/admin/schedule-period/bulk', [
            'unit_id' => $unit->id,
            'security_post_id' => $post->id,
            'name' => 'Periode Bulk November',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => SchedulePeriod::STATUS_ACTIVE,
            'teams' => [
                ['security_team_id' => $alpha->id, 'members' => []],
                ['security_team_id' => $bravo->id, 'members' => []],
            ],
        ]);

        $response->assertRedirectContains('/admin/schedule-period/preview/');
        $response->assertSessionHasNoErrors();

        $token = $this->previewToken($response);
        $preview = session('schedule_preview.'.$token);

        $this->assertIsArray($preview);
        $this->assertCount(2, $preview['periods']);
        $this->assertSame('bulk', $preview['mode']);
        $this->assertSame(2, SchedulePeriod::query()->count());
        $this->assertSame(0, SchedulePeriod::query()->where('status', SchedulePeriod::STATUS_ACTIVE)->count());
        $this->assertSame(0, Schedule::query()->count());

        foreach ($preview['periods'] as $period) {
            $this->assertSame(SchedulePeriod::STATUS_ACTIVE, $period['intended_status']);
        }
    }

    public function test_preview_page_renders_owner_preview(): void
    {
        $unit = $this->createUnit();
        $post = $this->createPost($unit);
        $alpha = $this->createTeam($post, 'A');
        $bravo = $this->createTeam($post, 'B');
        $admin = $this->createAdmin($unit);

        $response = $this->actingAs($admin)->post('/admin/schedule-period/bulk', [
            'unit_id' => $unit->id,
            'security_post_id' => $post->id,
            'name' => 'Periode Bulk Desember',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'status' => SchedulePeriod::STATUS_DRAFT,
            'teams' => [
                ['security_team_id' => $alpha->id, 'members' => []],
                ['security_team_id' => $bravo->id, 'members' => []],
            ],
        ]);

        $response->assertRedirectContains('/admin/schedule-period/preview/');

        $token = $this->previewToken($response);

        $this->actingAs($admin)
            ->get('/admin/schedule-period/preview/'.$token)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/SchedulePeriod/Preview')
                ->where('token', $token)
                ->where('preview.mode', 'bulk')
                ->has('preview.periods', 2)
            );
    }

    public function test_preview_edit_and_confirm_create_schedules(): void
    {
        $unit = $this->createUnit();
        $post = $this->createPost($unit);
        $team = $this->createTeam($post);
        $admin = $this->createAdmin($unit);
        $security = $this->createSecurity($unit, 'Satpam A');

        $pagi = $this->createShift($unit, 'Pagi', 'PAGI', [
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
        ]);
        $siang = $this->createShift($unit, 'Siang', 'SIANG', [
            'start_time' => '16:00:00',
            'end_time' => '00:00:00',
        ]);
        $libur = $this->createShift($unit, 'Lepas Dinas', 'L', [
            'type' => Shift::TYPE_DAY_OFF,
        ]);

        $pattern = SchedulePattern::factory()->create([
            'unit_id' => $unit->id,
            'name' => 'Pola 2 Hari',
            'cycle_length' => 2,
            'is_active' => true,
        ]);
        $pattern->addDetail($pagi, 1);
        $pattern->addDetail($libur, 2);

        $response = $this->actingAs($admin)->post('/admin/schedule-period', [
            'unit_id' => $unit->id,
            'security_post_id' => $post->id,
            'security_team_id' => $team->id,
            'name' => 'Preview Workflow',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-04',
            'status' => SchedulePeriod::STATUS_DRAFT,
            'members' => [
                ['security_id' => $security->id, 'schedule_pattern_id' => $pattern->id, 'start_offset' => 0],
            ],
        ]);

        $response->assertRedirectContains('/admin/schedule-period/preview/');
        $response->assertSessionHasNoErrors();

        $token = $this->previewToken($response);
        $preview = session('schedule_preview.'.$token);

        $this->assertCount(4, $preview['rows']);
        $this->assertSame(0, Schedule::query()->count());

        $first = $preview['rows'][0];

        $this->actingAs($admin)
            ->patchJson("/admin/schedule-period/preview/{$token}/row", [
                'key' => $first['key'],
                'shift_id' => $siang->id,
                'security_post_id' => $post->id,
            ])
            ->assertOk()
            ->assertJsonPath('row.shift_id', $siang->id)
            ->assertJsonPath('row.edited', true);

        $this->assertSame(0, Schedule::query()->count());

        $period = SchedulePeriod::query()->firstOrFail();

        $this->actingAs($admin)
            ->post("/admin/schedule-period/preview/{$token}/confirm")
            ->assertRedirect(route('admin.schedule-period.show', $period->id));

        $schedules = Schedule::query()->orderBy('date')->get();

        $this->assertCount(4, $schedules);
        $this->assertSame($siang->id, $schedules[0]->shift_id);
        $this->assertSame($post->id, $schedules[0]->security_post_id);
        $this->assertSame($libur->id, $schedules[1]->shift_id);
        $this->assertNull($schedules[1]->security_post_id);
        $this->assertSame($pagi->id, $schedules[2]->shift_id);
        $this->assertSame(Schedule::SOURCE_SYSTEM_GENERATED, $schedules[0]->source);
        $this->assertSame(SchedulePeriod::STATUS_ACTIVE, $period->fresh()->status);
        $this->assertSame(4, \App\Models\AttendanceRecord::query()->count());
        $this->assertFalse(session()->has('schedule_preview.'.$token));
    }

    public function test_preview_discard_removes_untouched_draft_periods(): void
    {
        $unit = $this->createUnit();
        $post = $this->createPost($unit);
        $team = $this->createTeam($post);
        $admin = $this->createAdmin($unit);

        $response = $this->actingAs($admin)->post('/admin/schedule-period', [
            'unit_id' => $unit->id,
            'security_post_id' => $post->id,
            'security_team_id' => $team->id,
            'name' => 'Preview Discard',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => SchedulePeriod::STATUS_DRAFT,
            'members' => [],
        ]);

        $response->assertRedirectContains('/admin/schedule-period/preview/');

        $token = $this->previewToken($response);

        $this->actingAs($admin)
            ->delete("/admin/schedule-period/preview/{$token}")
            ->assertRedirect(route('admin.schedule-period.index'));

        $this->assertSame(0, SchedulePeriod::query()->count());
        $this->assertFalse(session()->has('schedule_preview.'.$token));
    }

    public function test_single_create_still_works(): void
    {
        $unit = $this->createUnit();
        $post = $this->createPost($unit);
        $team = $this->createTeam($post);
        $admin = $this->createAdmin($unit);

        $response = $this->actingAs($admin)->post('/admin/schedule-period', [
            'unit_id' => $unit->id,
            'security_post_id' => $post->id,
            'security_team_id' => $team->id,
            'name' => 'Single Period',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => SchedulePeriod::STATUS_DRAFT,
            'members' => [],
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        $this->assertSame(1, SchedulePeriod::query()->count());
    }

    private function previewToken($response): string
    {
        $path = parse_url((string) $response->headers->get('Location'), PHP_URL_PATH) ?? '';

        return basename($path);
    }
}
