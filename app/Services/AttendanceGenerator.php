<?php

namespace App\Services;

use App\Models\AttendanceGenerationAnomaly;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSetting;
use App\Models\Schedule;
use App\Models\SchedulePeriod;
use App\Models\Shift;
use App\Models\User;
use App\Support\AttendanceClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Creates and synchronises attendance records from schedules.
 *
 * The generator is idempotent (one record per schedule) and never changes a
 * snapshot that has been locked by attendance activity, an approved correction
 * or an absent marking.
 */
class AttendanceGenerator
{
    public function __construct(
        private readonly AttendanceReadinessChecker $readiness
    ) {}


    /**
     * Generate attendance records for a single period (all-or-nothing).
     *
     * @return array<string, mixed>
     */
    public function generatePeriod(SchedulePeriod $period, ?User $actor = null): array
    {
        return DB::transaction(function () use ($period, $actor) {
            $lockedPeriod = SchedulePeriod::query()
                ->whereKey($period->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            return $this->generateForLockedPeriod($lockedPeriod, $actor);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function generateForLockedPeriod(SchedulePeriod $lockedPeriod, ?User $actor = null): array
    {
        $check = $this->readiness->checkPeriod($lockedPeriod);
        $now = AttendanceClock::nowUtc();

        if (! $check['ready']) {
            $anomalies = $this->syncAnomalies($lockedPeriod, $check['issues'], $actor, $now);

            return [
                'period_id' => $lockedPeriod->id,
                'name' => $lockedPeriod->name,
                'ready' => false,
                'created' => 0,
                'synced' => 0,
                'unchanged' => 0,
                'locked' => 0,
                'anomalies' => $anomalies,
                'errors' => collect($check['issues'])
                    ->pluck('message')
                    ->unique()
                    ->values()
                    ->all(),
            ];
        }

        $settings = AttendanceSetting::currentOrDefault();

        if (! $settings->isValid()) {
            return [
                'period_id' => $lockedPeriod->id,
                'name' => $lockedPeriod->name,
                'ready' => false,
                'created' => 0,
                'synced' => 0,
                'unchanged' => 0,
                'locked' => 0,
                'anomalies' => 0,
                'errors' => ['Pengaturan absensi tidak valid.'],
            ];
        }

        $resolved = $this->syncAnomalies($lockedPeriod, [], $actor, $now);

        $schedules = Schedule::query()
            ->with([
                'security.user:id,unit_id,is_active',
                'shift',
                'securityPost:id,name,latitude,longitude,unit_id',
                'schedulePeriod.securityPost:id,name,latitude,longitude,unit_id',
                'schedulePeriod.securityTeam:id,name,code,unit_id',
                'schedulePeriod.unit:id,unit_name',
            ])
            ->where('schedule_period_id', $lockedPeriod->id)
            ->orderBy('date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $counts = [
            'created' => 0,
            'synced' => 0,
            'unchanged' => 0,
            'locked' => 0,
        ];

        foreach ($schedules as $schedule) {
            $action = $this->upsertRecord($schedule, $lockedPeriod, $settings, $now);
            $counts[$action]++;
        }

        return [
            'period_id' => $lockedPeriod->id,
            'name' => $lockedPeriod->name,
            'ready' => true,
            'created' => $counts['created'],
            'synced' => $counts['synced'],
            'unchanged' => $counts['unchanged'],
            'locked' => $counts['locked'],
            'anomalies' => $resolved,
            'errors' => [],
        ];
    }

    /**
     * Sync a single schedule's attendance record after an intentional schedule change.
     * Only mutates records without real attendance history.
     */
    public function syncRecordForSchedule(Schedule $schedule, SchedulePeriod $period, ?User $actor = null): string
    {
        return DB::transaction(function () use ($schedule, $period) {
            $settings = AttendanceSetting::currentOrDefault();

            if (! $settings->isValid()) {
                return 'skipped';
            }

            $lockedSchedule = Schedule::query()
                ->with([
                    'security.user:id,unit_id,is_active',
                    'shift',
                    'securityPost:id,name,latitude,longitude,unit_id',
                    'schedulePeriod.securityPost:id,name,latitude,longitude,unit_id',
                    'schedulePeriod.securityTeam:id,name,code,unit_id',
                    'schedulePeriod.unit:id,unit_name',
                ])
                ->whereKey($schedule->id)
                ->lockForUpdate()
                ->first();

            if ($lockedSchedule === null) {
                return 'skipped';
            }

            $effectivePeriod = $lockedSchedule->schedulePeriod ?? $period;

            $existing = AttendanceRecord::query()
                ->where('schedule_id', $lockedSchedule->id)
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                $now = AttendanceClock::nowUtc();
                $this->upsertRecord($lockedSchedule, $effectivePeriod, $settings, $now);

                return 'created';
            }

            if ($existing->hasRealAttendanceHistory()) {
                return 'locked';
            }

            $now = AttendanceClock::nowUtc();
            $snapshot = $this->buildSnapshot($lockedSchedule, $effectivePeriod, $settings);
            $existing->forceFill($snapshot);

            if ($snapshot['shift_type'] === Shift::TYPE_DAY_OFF) {
                $existing->forceFill([
                    'status' => AttendanceRecord::STATUS_DAY_OFF,
                    'absent_marked_at' => null,
                    'snapshot_locked_at' => $now,
                    'last_synced_at' => $now,
                ]);
            } else {
                $existing->forceFill([
                    'status' => AttendanceRecord::STATUS_SCHEDULED,
                    'absent_marked_at' => null,
                    'snapshot_locked_at' => null,
                    'last_synced_at' => $now,
                ]);
            }

            $existing->save();

            return 'synced';
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function upsertRecord(
        Schedule $schedule,
        SchedulePeriod $period,
        AttendanceSetting $settings,
        Carbon $now
    ): string {
        $snapshot = $this->buildSnapshot($schedule, $period, $settings);

        $existing = AttendanceRecord::query()
            ->where('schedule_id', $schedule->id)
            ->lockForUpdate()
            ->first();

        if ($existing === null) {
            if ($snapshot['shift_type'] === Shift::TYPE_DAY_OFF) {
                $snapshot['status'] = AttendanceRecord::STATUS_DAY_OFF;
                $snapshot['snapshot_locked_at'] = $now;
            } else {
                $snapshot['status'] = AttendanceRecord::STATUS_SCHEDULED;
            }

            $snapshot['last_synced_at'] = $now;

            AttendanceRecord::query()->create($snapshot);

            return 'created';
        }

        if (! $existing->canSyncSnapshot()) {
            return 'locked';
        }

        $existing->forceFill($snapshot);

        if ($snapshot['shift_type'] === Shift::TYPE_DAY_OFF) {
            $existing->forceFill([
                'status' => AttendanceRecord::STATUS_DAY_OFF,
                'snapshot_locked_at' => $existing->snapshot_locked_at ?? $now,
            ]);
        }

        if (! $existing->isDirty()) {
            return 'unchanged';
        }

        $existing->forceFill(['last_synced_at' => $now])->save();

        return 'synced';
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSnapshot(
        Schedule $schedule,
        SchedulePeriod $period,
        AttendanceSetting $settings
    ): array {
        $shift = $schedule->shift;
        $security = $schedule->security;
        $post = $schedule->securityPost ?? $period->securityPost;
        $team = $period->securityTeam;
        $unit = $period->unit;
        $effectivePostId = $schedule->security_post_id ?? $period->security_post_id;
        $workDate = $schedule->date->toDateString();

        $shiftType = $schedule->resolvedShiftType() ?? $shift?->type;
        $shiftStart = $schedule->resolvedShiftStartTime() ?? $shift?->start_time;
        $shiftEnd = $schedule->resolvedShiftEndTime() ?? $shift?->end_time;
        $shiftEndDayOffset = $schedule->resolvedShiftEndDayOffset();
        $isWorking = $shiftType === Shift::TYPE_WORKING;

        $scheduledStart = $isWorking && $shiftStart
            ? AttendanceClock::scheduledStart($workDate, (string) $shiftStart)
            : null;

        $scheduledEnd = $isWorking && $shiftEnd
            ? AttendanceClock::scheduledEnd(
                $workDate,
                (string) $shiftEnd,
                (int) $shiftEndDayOffset
            )
            : null;

        return [
            'schedule_id' => $schedule->id,
            'schedule_period_id' => $period->id,
            'security_id' => $schedule->security_id,
            'security_post_id' => $effectivePostId,
            'shift_id' => $schedule->shift_id,
            'work_date' => $workDate,
            'security_name' => $security?->full_name ?? '-',
            'security_registration_number' => $security?->registration_number,
            'unit_id' => $period->unit_id,
            'unit_name' => $unit?->unit_name ?? '-',
            'security_team_id' => $period->security_team_id,
            'security_team_name' => $team?->name ?? $period->security_team_name ?? '-',
            'security_post_name' => $post?->name ?? '-',
            'shift_name' => $schedule->resolvedShiftName() ?? $shift?->name,
            'shift_code' => $schedule->resolvedShiftCode() ?? $shift?->code,
            'shift_type' => $shiftType,
            'shift_start_time' => $shiftStart,
            'shift_end_time' => $shiftEnd,
            'shift_end_day_offset' => (int) $shiftEndDayOffset,
            'scheduled_start_at' => $scheduledStart,
            'scheduled_end_at' => $scheduledEnd,
            'post_latitude' => $post?->latitude,
            'post_longitude' => $post?->longitude,
            'setting_gps_radius_meters' => $settings->gps_radius_meters,
            'setting_check_in_open_minutes' => $settings->check_in_open_minutes,
            'setting_late_tolerance_minutes' => $settings->late_tolerance_minutes,
            'setting_check_in_tolerance_minutes' => $settings->late_tolerance_minutes,
            'setting_early_checkout_tolerance_minutes' => $settings->early_checkout_tolerance_minutes,
            'setting_checkout_close_minutes' => $settings->checkout_close_minutes,
            'setting_max_gps_accuracy_meters' => $settings->max_gps_accuracy_meters,
        ];
    }

    /**
     * Create/update active anomalies for the period and resolve those that no
     * longer apply. Returns the number of active anomalies touched.
     *
     * @param  array<int, array<string, mixed>>  $issues
     */
    private function syncAnomalies(
        SchedulePeriod $period,
        array $issues,
        ?User $actor,
        Carbon $now
    ): int {
        $activeKeys = [];
        $touched = 0;

        foreach ($issues as $issue) {
            if (empty($issue['schedule_id']) || empty($issue['type'])) {
                continue;
            }

            $key = $issue['schedule_id'].'|'.$issue['type'];
            $activeKeys[$key] = true;

            AttendanceGenerationAnomaly::query()->updateOrCreate(
                [
                    'schedule_id' => $issue['schedule_id'],
                    'anomaly_type' => $issue['type'],
                ],
                [
                    'schedule_period_id' => $issue['schedule_period_id'] ?? $period->id,
                    'security_id' => $issue['security_id'] ?? null,
                    'work_date' => $issue['work_date'] ?? null,
                    'details' => $issue['message'] ?? null,
                    'detected_at' => $now,
                    'resolved_at' => null,
                    'resolved_by' => null,
                    'resolution_note' => null,
                ]
            );

            $touched++;
        }

        $activeAnomalies = AttendanceGenerationAnomaly::query()
            ->where('schedule_period_id', $period->id)
            ->whereNull('resolved_at')
            ->get();

        foreach ($activeAnomalies as $anomaly) {
            $key = $anomaly->schedule_id.'|'.$anomaly->anomaly_type;

            if (isset($activeKeys[$key])) {
                continue;
            }

            $anomaly->forceFill([
                'resolved_at' => $now,
                'resolved_by' => $actor?->id,
                'resolution_note' => 'Data telah diperbaiki dan tidak lagi terdeteksi sebagai masalah.',
            ])->save();
        }

        return $touched;
    }
}
