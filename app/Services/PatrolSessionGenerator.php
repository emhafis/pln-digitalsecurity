<?php

namespace App\Services;

use App\Models\PatrolPoint;
use App\Models\PatrolScan;
use App\Models\PatrolSession;
use App\Models\PatrolSessionMember;
use App\Models\PatrolSessionPoint;
use App\Models\Schedule;
use App\Models\SchedulePeriod;
use App\Models\Shift;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PatrolSessionGenerator
{
    /**
     * @return array<string, int>
     */
    /**
     * Sync patrol session membership for one adjusted schedule.
     * Only sessions with no patrol activity are reorganized.
     */
    public function syncScheduleAfterAdjustment(int $scheduleId): void
    {
        $schedule = Schedule::query()
            ->with(['security', 'shift', 'securityPost', 'schedulePeriod.securityTeam', 'schedulePeriod.securityPost', 'schedulePeriod.unit'])
            ->find($scheduleId);

        if ($schedule === null || $schedule->schedulePeriod === null) {
            return;
        }

        $period = $schedule->schedulePeriod;
        $members = PatrolSessionMember::query()
            ->where('schedule_id', $schedule->id)
            ->lockForUpdate()
            ->get();

        $activeLinkedMembers = [];
        $inactiveLinkedMembers = [];

        foreach ($members as $member) {
            $session = PatrolSession::query()
                ->whereKey($member->patrol_session_id)
                ->lockForUpdate()
                ->first();

            if ($session === null) {
                $member->delete();
                continue;
            }

            if ($this->sessionHasActivity($session)) {
                $activeLinkedMembers[] = $member;
            } else {
                $inactiveLinkedMembers[] = ['member' => $member, 'session' => $session];
            }
        }

        if ($activeLinkedMembers !== []) {
            return;
        }

        $issue = $this->eligibilityIssue($schedule, $period);
        if ($issue !== null) {
            foreach ($inactiveLinkedMembers as $entry) {
                $entry['member']->delete();
                $this->cleanupEmptySessionIfNoActivity($entry['session']);
            }

            return;
        }

        $postId = $schedule->security_post_id ?? $period->security_post_id;
        $postId = $postId !== null ? (int) $postId : null;
        if ($postId === null) {
            return;
        }

        $workDate = $schedule->date->toDateString();
        $shiftId = (int) $schedule->shift_id;

        $targetSession = PatrolSession::query()
            ->where('schedule_period_id', $period->id)
            ->where('work_date', $workDate)
            ->where('shift_id', $shiftId)
            ->where('security_post_id', $postId)
            ->lockForUpdate()
            ->first();

        if ($targetSession !== null && $this->sessionHasActivity($targetSession)) {
            return;
        }

        $points = PatrolPoint::query()
            ->where('security_post_id', $postId)
            ->orderBy('id')
            ->get();

        if ($points->isEmpty()) {
            return;
        }

        foreach ($inactiveLinkedMembers as $entry) {
            if ($targetSession !== null && (int) $entry['session']->id === (int) $targetSession->id) {
                continue;
            }

            $entry['member']->delete();
            $this->cleanupEmptySessionIfNoActivity($entry['session']);
        }

        $this->placeScheduleInSession($period, $schedule, $postId, $targetSession, $points);
    }

    public function generate(): array
    {
        $summary = [
            'active_periods' => 0,
            'eligible_groups' => 0,
            'sessions_created' => 0,
            'groups_skipped' => 0,
            'sessions_existing' => 0,
            'anomalies' => 0,
            'errors' => 0,
        ];

        $periods = SchedulePeriod::query()
            ->where('status', SchedulePeriod::STATUS_ACTIVE)
            ->with(['securityTeam', 'unit', 'securityPost'])
            ->get();

        $summary['active_periods'] = $periods->count();

        foreach ($periods as $period) {
            $this->generateForPeriod($period, $summary);
        }

        Log::info('patrol.sessions.generate.completed', $summary);

        return $summary;
    }

    /**
     * @param  array<string, int>  $summary
     */
    private function generateForPeriod(SchedulePeriod $period, array &$summary): void
    {
        try {
            $schedules = $period->schedules()
                ->with(['security', 'shift', 'securityPost', 'schedulePeriod.securityTeam', 'schedulePeriod.securityPost', 'schedulePeriod.unit'])
                ->whereBetween('date', [$period->start_date->toDateString(), $period->end_date->toDateString()])
                ->get();

            $linkedScheduleIds = PatrolSessionMember::query()
                ->whereIn('schedule_id', $schedules->pluck('id')->filter()->all())
                ->pluck('schedule_id')
                ->map(fn ($id) => (int) $id)
                ->flip()
                ->all();

            $groups = [];

            foreach ($schedules as $schedule) {
                if (isset($linkedScheduleIds[(int) $schedule->id])) {
                    continue;
                }

                $issue = $this->eligibilityIssue($schedule, $period);
                if ($issue !== null) {
                    $this->logAnomaly($schedule, $period, $issue);
                    $summary['anomalies']++;

                    continue;
                }

                $effectivePostId = $schedule->security_post_id ?? $period->security_post_id;
                $postKey = $effectivePostId !== null ? (string) $effectivePostId : 'null';
                $key = $schedule->date->toDateString().'|'.$schedule->shift_id.'|'.$postKey;
                $groups[$key][] = $schedule;
            }

            $pointsByPost = [];

            foreach ($groups as $group) {
                $summary['eligible_groups']++;
                $result = $this->processGroup($period, $group, $pointsByPost);
                if ($result === 'sessions_created') {
                    $summary['sessions_created']++;
                } elseif ($result === 'groups_skipped') {
                    $summary['groups_skipped']++;
                } elseif ($result === 'sessions_existing') {
                    $summary['sessions_existing']++;
                } elseif ($result === 'member_already_linked') {
                    $summary['sessions_existing']++;
                } else {
                    $summary['errors']++;
                }
            }
        } catch (\Throwable $e) {
            $summary['errors']++;
            Log::error('patrol.sessions.generate.period_failed', [
                'schedule_period_id' => $period->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<int, Schedule>  $group
     * @param  array<int, Collection<int, PatrolPoint>>  $pointsByPost
     */
    private function processGroup(SchedulePeriod $period, array $group, array &$pointsByPost): string
    {
        $first = $group[0];
        $workDate = $first->date->toDateString();
        $shiftId = (int) $first->shift_id;
        $postId = $first->security_post_id ?? $period->security_post_id;
        $postId = $postId !== null ? (int) $postId : null;

        $postCacheKey = $postId ?? 0;
        if (! array_key_exists($postCacheKey, $pointsByPost)) {
            $pointsByPost[$postCacheKey] = $postId === null
                ? collect()
                : PatrolPoint::query()
                    ->where('security_post_id', $postId)
                    ->orderBy('id')
                    ->get();
        }

        $points = $pointsByPost[$postCacheKey];
        if ($postId === null) {
            Log::warning('patrol.sessions.generate.no_security_post', [
                'schedule_period_id' => $period->id,
                'work_date' => $workDate,
                'shift_id' => $shiftId,
            ]);

            return 'groups_skipped';
        }
        if ($points->isEmpty()) {
            Log::warning('patrol.sessions.generate.no_patrol_points', [
                'schedule_period_id' => $period->id,
                'security_post_id' => $postId,
                'work_date' => $workDate,
                'shift_id' => $shiftId,
            ]);

            return 'groups_skipped';
        }

        try {
            return DB::transaction(function () use ($period, $group, $workDate, $shiftId, $points, $postId) {
                $existing = PatrolSession::query()
                    ->where('schedule_period_id', $period->id)
                    ->where('work_date', $workDate)
                    ->where('shift_id', $shiftId)
                    ->where('security_post_id', $postId)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    return 'sessions_existing';
                }

                $first = $group[0];
                $shift = $first->shift;
                $team = $period->securityTeam;
                $post = $first->securityPost ?? $period->securityPost;
                $unit = $period->unit;
                if ($post === null || (int) $post->id !== (int) $postId) {
                    $post = \App\Models\SecurityPost::query()->find($postId);
                }

                $session = PatrolSession::query()->create([
                    'schedule_period_id' => $period->id,
                    'security_team_id' => $period->security_team_id,
                    'security_post_id' => $postId,
                    'security_post_id_key' => (int) ($postId ?? 0),
                    'unit_id' => $period->unit_id,
                    'shift_id' => $shiftId,
                    'work_date' => $workDate,
                    'team_name' => (string) ($team?->name ?? $period->security_team_name ?? '-'),
                    'team_code' => (string) ($team?->code ?? $period->security_team_code ?? ''),
                    'post_name' => (string) ($post?->name ?? '-'),
                    'post_code' => $post?->post_code,
                    'unit_name' => (string) $unit->unit_name,
                    'unit_code' => (string) $unit->unit_code,
                    'shift_name' => (string) ($first->resolvedShiftName() ?? $shift?->name ?? '-'),
                    'shift_code' => (string) ($first->resolvedShiftCode() ?? $shift?->code ?? ''),
                    'shift_type' => (string) ($first->resolvedShiftType() ?? $shift?->type ?? ''),
                    'shift_start_time' => $first->resolvedShiftStartTime() ?? $shift?->start_time,
                    'shift_end_time' => $first->resolvedShiftEndTime() ?? $shift?->end_time,
                    'shift_end_day_offset' => (int) $first->resolvedShiftEndDayOffset(),
                    'status' => PatrolSession::STATUS_PENDING,
                    'started_at' => null,
                    'ended_at' => null,
                ]);

                $groupScheduleIds = collect($group)
                    ->pluck('id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->values()
                    ->all();

                $linkedScheduleIds = PatrolSessionMember::query()
                    ->whereIn('schedule_id', $groupScheduleIds)
                    ->lockForUpdate()
                    ->pluck('schedule_id')
                    ->map(fn ($id) => (int) $id)
                    ->flip()
                    ->all();

                foreach ($group as $schedule) {
                    if (isset($linkedScheduleIds[(int) $schedule->id])) {
                        Log::warning('patrol.sessions.generate.member_schedule_already_linked', [
                            'schedule_period_id' => $period->id,
                            'patrol_session_id' => $session->id,
                            'schedule_id' => $schedule->id,
                            'work_date' => $workDate,
                            'shift_id' => $shiftId,
                            'security_post_id' => $postId,
                        ]);

                        continue;
                    }

                    $security = $schedule->security;
                    PatrolSessionMember::query()->create([
                        'patrol_session_id' => $session->id,
                        'schedule_id' => $schedule->id,
                        'security_id' => $schedule->security_id,
                        'security_name' => (string) $security->full_name,
                        'security_registration_number' => $security->registration_number,
                    ]);
                }

                $sequence = 1;
                foreach ($points as $point) {
                    PatrolSessionPoint::query()->create([
                        'patrol_session_id' => $session->id,
                        'patrol_point_id' => $point->id,
                        'patrol_point_name' => (string) $point->name,
                        'patrol_point_qr_code' => (string) $point->qr_code,
                        'sequence' => $sequence++,
                    ]);
                }

                return 'sessions_created';
            });
        } catch (UniqueConstraintViolationException|QueryException $e) {
            if ($this->isDuplicateSessionKey($e)) {
                return 'sessions_existing';
            }

            Log::error('patrol.sessions.generate.group_failed', [
                'schedule_period_id' => $period->id,
                'work_date' => $workDate,
                'shift_id' => $shiftId,
                'security_post_id' => $postId,
                'error' => $e->getMessage(),
            ]);

            return 'errors';
        } catch (\Throwable $e) {
            Log::error('patrol.sessions.generate.group_failed', [
                'schedule_period_id' => $period->id,
                'work_date' => $workDate,
                'shift_id' => $shiftId,
                'error' => $e->getMessage(),
            ]);

            return 'errors';
        }
    }

    private function eligibilityIssue($schedule, SchedulePeriod $period): ?string
    {
        if ($schedule->date === null) {
            return 'work_date missing';
        }

        $workDate = $schedule->date->toDateString();
        if ($workDate < $period->start_date->toDateString() || $workDate > $period->end_date->toDateString()) {
            return 'work_date outside period range';
        }

        if ($schedule->shift_id === null) {
            return 'shift_id is null';
        }

        $shift = $schedule->shift;
        $shiftType = $schedule->resolvedShiftType() ?? $shift?->type;
        $shiftStart = $schedule->resolvedShiftStartTime() ?? $shift?->start_time;
        $shiftEnd = $schedule->resolvedShiftEndTime() ?? $shift?->end_time;

        if ($shift === null && $schedule->resolvedShiftName() === null) {
            return 'shift not found';
        }

        if ($shift !== null && ! $shift->is_active) {
            return 'shift inactive';
        }

        if ($shiftType === Shift::TYPE_DAY_OFF) {
            return 'shift is day_off';
        }

        if ($shiftType !== Shift::TYPE_WORKING) {
            return 'shift type not working';
        }

        if (empty($shiftStart) || empty($shiftEnd)) {
            return 'working shift missing start/end time';
        }

        $security = $schedule->security;
        if ($security === null) {
            return 'security not found';
        }

        $team = $period->securityTeam;
        $unit = $period->unit;
        $effectivePost = $schedule->securityPost ?? $period->securityPost;
        if (($schedule->security_post_id ?? $period->security_post_id) !== null && $effectivePost === null) {
            $effectivePostId = $schedule->security_post_id ?? $period->security_post_id;
            $effectivePost = \App\Models\SecurityPost::query()->find($effectivePostId);
        }

        if ($period->security_team_id === null || $team === null) {
            return 'team missing/deleted';
        }

        if ($unit === null) {
            return 'period relations missing';
        }

        if ($effectivePost === null) {
            return 'security post missing';
        }

        // Regu is unit-based; effective patrol post comes from the daily schedule (fallback: legacy period post).
        if ((int) $team->unit_id !== (int) $period->unit_id) {
            return 'team-unit inconsistent';
        }

        if ((int) $effectivePost->unit_id !== (int) $period->unit_id) {
            return 'post-unit inconsistent';
        }

        if ((int) $shift->unit_id !== (int) $period->unit_id) {
            return 'shift-unit inconsistent';
        }

        return null;
    }

    private function logAnomaly($schedule, SchedulePeriod $period, string $reason): void
    {
        Log::warning('patrol.sessions.generate.anomaly', [
            'schedule_period_id' => $period->id,
            'schedule_id' => $schedule->id,
            'work_date' => $schedule->date?->toDateString(),
            'shift_id' => $schedule->shift_id,
            'reason' => $reason,
        ]);
    }

    private function isDuplicateSessionKey(QueryException $e): bool
    {
        $message = $e->getMessage();

        $isUniqueViolation = str_contains($message, 'UNIQUE constraint failed')
            || str_contains($message, 'Duplicate entry')
            || str_contains($message, 'Integrity constraint violation: 1062');

        if (! $isUniqueViolation) {
            return false;
        }

        return str_contains($message, 'patrol_sessions_period_date_shift_post_unique')
            || str_contains($message, 'patrol_sessions_period_date_shift_unique')
            || (str_contains($message, 'patrol_sessions') && str_contains($message, 'schedule_period_id'));
    }

    private function sessionHasActivity(PatrolSession $session): bool
    {
        if ($session->started_at !== null || $session->ended_at !== null) {
            return true;
        }

        if (in_array($session->status, [
            PatrolSession::STATUS_ACTIVE,
            PatrolSession::STATUS_COMPLETED,
            PatrolSession::STATUS_INCOMPLETE,
        ], true)) {
            return true;
        }

        if ($session->scans()->exists()) {
            return true;
        }

        return PatrolScan::query()
            ->where('patrol_session_id', $session->id)
            ->whereHas('photos')
            ->exists();
    }

    private function cleanupEmptySessionIfNoActivity(PatrolSession $session): void
    {
        $locked = PatrolSession::query()
            ->whereKey($session->id)
            ->lockForUpdate()
            ->first();

        if ($locked === null || $this->sessionHasActivity($locked)) {
            return;
        }

        if ($locked->members()->exists()) {
            return;
        }

        $locked->points()->delete();
        $locked->delete();
    }

    /**
     * Place one eligible schedule into the correct no-activity session.
     */
    private function placeScheduleInSession(
        SchedulePeriod $period,
        Schedule $schedule,
        int $postId,
        ?PatrolSession $existing = null,
        ?Collection $points = null
    ): void
    {
        $workDate = $schedule->date->toDateString();
        $shiftId = (int) $schedule->shift_id;

        $existing ??= PatrolSession::query()
            ->where('schedule_period_id', $period->id)
            ->where('work_date', $workDate)
            ->where('shift_id', $shiftId)
            ->where('security_post_id', $postId)
            ->lockForUpdate()
            ->first();

        if ($existing !== null && $this->sessionHasActivity($existing)) {
            return;
        }

        $points ??= PatrolPoint::query()
            ->where('security_post_id', $postId)
            ->orderBy('id')
            ->get();

        if ($points->isEmpty()) {
            return;
        }

        $shift = $schedule->shift;
        $team = $period->securityTeam;
        $post = $schedule->securityPost ?? $period->securityPost;
        $unit = $period->unit;
        if ($post === null || (int) $post->id !== (int) $postId) {
            $post = \App\Models\SecurityPost::query()->find($postId);
        }

        $session = $existing;
        if ($session === null) {
            $session = PatrolSession::query()->create([
                'schedule_period_id' => $period->id,
                'security_team_id' => $period->security_team_id,
                'security_post_id' => $postId,
                'security_post_id_key' => (int) ($postId ?? 0),
                'unit_id' => $period->unit_id,
                'shift_id' => $shiftId,
                'work_date' => $workDate,
                'team_name' => (string) ($team?->name ?? $period->security_team_name ?? '-'),
                'team_code' => (string) ($team?->code ?? $period->security_team_code ?? ''),
                'post_name' => (string) ($post?->name ?? '-'),
                'post_code' => $post?->post_code,
                'unit_name' => (string) $unit->unit_name,
                'unit_code' => (string) $unit->unit_code,
                'shift_name' => (string) ($schedule->resolvedShiftName() ?? $shift?->name ?? '-'),
                'shift_code' => (string) ($schedule->resolvedShiftCode() ?? $shift?->code ?? ''),
                'shift_type' => (string) ($schedule->resolvedShiftType() ?? $shift?->type ?? ''),
                'shift_start_time' => $schedule->resolvedShiftStartTime() ?? $shift?->start_time,
                'shift_end_time' => $schedule->resolvedShiftEndTime() ?? $shift?->end_time,
                'shift_end_day_offset' => (int) $schedule->resolvedShiftEndDayOffset(),
                'status' => PatrolSession::STATUS_PENDING,
                'started_at' => null,
                'ended_at' => null,
            ]);
        } else {
            $session->forceFill([
                'security_team_id' => $period->security_team_id,
                'security_post_id' => $postId,
                'security_post_id_key' => (int) ($postId ?? 0),
                'unit_id' => $period->unit_id,
                'shift_id' => $shiftId,
                'work_date' => $workDate,
                'team_name' => (string) ($team?->name ?? $period->security_team_name ?? '-'),
                'team_code' => (string) ($team?->code ?? $period->security_team_code ?? ''),
                'post_name' => (string) ($post?->name ?? '-'),
                'post_code' => $post?->post_code,
                'unit_name' => (string) $unit->unit_name,
                'unit_code' => (string) $unit->unit_code,
                'shift_name' => (string) ($schedule->resolvedShiftName() ?? $shift?->name ?? '-'),
                'shift_code' => (string) ($schedule->resolvedShiftCode() ?? $shift?->code ?? ''),
                'shift_type' => (string) ($schedule->resolvedShiftType() ?? $shift?->type ?? ''),
                'shift_start_time' => $schedule->resolvedShiftStartTime() ?? $shift?->start_time,
                'shift_end_time' => $schedule->resolvedShiftEndTime() ?? $shift?->end_time,
                'shift_end_day_offset' => (int) $schedule->resolvedShiftEndDayOffset(),
            ])->save();
        }

        $alreadyLinked = PatrolSessionMember::query()
            ->where('schedule_id', $schedule->id)
            ->lockForUpdate()
            ->exists();
        if ($alreadyLinked) {
            return;
        }

        $security = $schedule->security;
        PatrolSessionMember::query()->create([
            'patrol_session_id' => $session->id,
            'schedule_id' => $schedule->id,
            'security_id' => $schedule->security_id,
            'security_name' => (string) $security->full_name,
            'security_registration_number' => $security->registration_number,
        ]);

        $this->syncSessionPoints($session, $points);
    }

    /**
     * @param  Collection<int, PatrolPoint>  $points
     */
    private function syncSessionPoints(PatrolSession $session, Collection $points): void
    {
        if ($this->sessionHasActivity($session)) {
            return;
        }

        $session->points()->delete();

        $sequence = 1;
        foreach ($points as $point) {
            PatrolSessionPoint::query()->create([
                'patrol_session_id' => $session->id,
                'patrol_point_id' => $point->id,
                'patrol_point_name' => (string) $point->name,
                'patrol_point_qr_code' => (string) $point->qr_code,
                'sequence' => $sequence++,
            ]);
        }
    }
}
