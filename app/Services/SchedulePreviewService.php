<?php

namespace App\Services;

use App\Models\Schedule;
use App\Models\SchedulePeriod;
use App\Models\SecurityPost;
use App\Models\Shift;
use App\Models\User;
use App\Services\AttendanceGenerator;
use App\Services\AttendanceReadinessChecker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SchedulePreviewService
{
    private const SESSION_PREFIX = 'schedule_preview.';

    private const TTL_MINUTES = 60;

    public function __construct(private ScheduleGenerationService $generator)
    {
    }

    /**
     * Build a temporary, editable preview for a manually composed draft period.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public function makeManual(SchedulePeriod $period, array $rows, int $userId): array
    {
        $period->loadMissing(['unit:id,unit_name', 'securityPost:id,post_code,name', 'securityTeam:id,code,name']);
        $teamName = $period->securityTeam?->name ?? $period->security_team_name ?? '-';

        $preview = [
            'token' => Str::random(40),
            'user_id' => $userId,
            'mode' => 'manual',
            'periods' => [[
                'id' => (int) $period->id,
                'name' => $period->name,
                'team_name' => $teamName,
                'team_code' => $period->security_team_code ?? $period->securityTeam?->code,
                'unit_id' => (int) $period->unit_id,
                'unit_name' => $period->unit?->unit_name ?? '-',
                'post_name' => $period->securityPost?->name ?? '-',
                'start_date' => $period->start_date?->toDateString(),
                'start_date_label' => $period->start_date?->locale('id')->translatedFormat('d F Y'),
                'end_date' => $period->end_date?->toDateString(),
                'end_date_label' => $period->end_date?->locale('id')->translatedFormat('d F Y'),
                'days_count' => $period->start_date && $period->end_date ? ((int) $period->start_date->diffInDays($period->end_date) + 1) : 0,
                'members_count' => (int) $period->members()->count(),
            ]],
            'rows' => array_values($rows),
            'errors' => [],
            'created_at' => now()->timestamp,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES)->timestamp,
        ];

        $this->save($preview);

        return $preview;
    }

    /**
     * Build a temporary, editable preview for one or more freshly created draft periods.
     *
     * @param  array<int, SchedulePeriod>  $periods
     * @return array<string, mixed>
     */
    public function make(array $periods, int $userId, string $mode = 'single'): array
    {
        $previewPeriods = [];
        $rows = [];
        $errors = [];
        $isBulk = count($periods) > 1;

        foreach ($periods as $period) {
            $period->loadMissing([
                'unit:id,unit_name',
                'securityPost:id,post_code,name',
                'securityTeam:id,code,name',
                'members.security:id,user_id,full_name,registration_number',
                'members.schedulePattern.details.shift',
                'members.schedulePattern.details.securityPost:id,unit_id,post_code,name',
            ]);

            $inner = $this->generator->preview($period, ScheduleGenerationService::MODE_FILL);
            $teamName = $period->securityTeam?->name ?? $period->security_team_name ?? '-';

            foreach ($inner['errors'] as $error) {
                $errors[] = $isBulk ? $teamName.': '.$error : $error;
            }

            $previewPeriods[] = [
                'id' => (int) $period->id,
                'name' => $period->name,
                'team_name' => $teamName,
                'team_code' => $period->security_team_code ?? $period->securityTeam?->code,
                'unit_id' => (int) $period->unit_id,
                'unit_name' => $period->unit?->unit_name ?? '-',
                'post_name' => $period->securityPost?->name ?? '-',
                'start_date' => $period->start_date?->toDateString(),
                'start_date_label' => $period->start_date?->locale('id')->translatedFormat('d F Y'),
                'end_date' => $period->end_date?->toDateString(),
                'end_date_label' => $period->end_date?->locale('id')->translatedFormat('d F Y'),
                'days_count' => (int) ($inner['summary']['days_count'] ?? 0),
                'members_count' => (int) ($inner['summary']['members_count'] ?? 0),
            ];

            foreach ($inner['rows'] as $row) {
                if (! in_array($row['action'] ?? null, ['create', 'conflict'], true)) {
                    continue;
                }

                $date = Carbon::parse($row['date']);
                $key = $period->id.'|'.$row['security_id'].'|'.$row['date'];

                if (isset($rows[$key])) {
                    continue;
                }

                $rows[$key] = [
                    'key' => $key,
                    'period_id' => (int) $period->id,
                    'period_name' => $period->name,
                    'team_name' => $teamName,
                    'unit_id' => (int) $period->unit_id,
                    'unit_name' => $period->unit?->unit_name ?? '-',
                    'date' => $row['date'],
                    'date_label' => $date->locale('id')->translatedFormat('d F Y'),
                    'weekday' => $date->locale('id')->translatedFormat('l'),
                    'security_id' => (int) $row['security_id'],
                    'full_name' => $row['full_name'],
                    'schedule_period_member_id' => (int) $row['schedule_period_member_id'],
                    'schedule_pattern_id' => $row['schedule_pattern_id'],
                    'pattern_name' => $row['pattern_name'],
                    'pattern_day_order' => $row['pattern_day_order'],
                    'shift_id' => $row['shift_id'] !== null ? (int) $row['shift_id'] : null,
                    'shift_name' => $row['shift_name'],
                    'shift_time' => $row['shift_time'],
                    'shift_color' => $row['shift_color'],
                    'security_post_id' => $row['security_post_id'] !== null ? (int) $row['security_post_id'] : null,
                    'post_name' => $row['post_name'],
                    'original_shift_id' => $row['shift_id'] !== null ? (int) $row['shift_id'] : null,
                    'original_shift_name' => $row['shift_name'],
                    'original_security_post_id' => $row['security_post_id'] !== null ? (int) $row['security_post_id'] : null,
                    'original_post_name' => $row['post_name'],
                    'action' => $row['action'],
                    'edited' => false,
                ];
            }
        }

        $rows = array_values($rows);

        usort($rows, function (array $a, array $b) {
            return [$a['date'], $a['team_name'], $a['full_name']] <=> [$b['date'], $b['team_name'], $b['full_name']];
        });

        $preview = [
            'token' => Str::random(40),
            'user_id' => $userId,
            'mode' => $mode,
            'periods' => $previewPeriods,
            'rows' => $rows,
            'errors' => array_values(array_unique($errors)),
            'created_at' => now()->timestamp,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES)->timestamp,
        ];

        $this->save($preview);

        return $preview;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $token, int $userId): ?array
    {
        $preview = session()->get(self::SESSION_PREFIX.$token);

        if (! is_array($preview) || (int) ($preview['user_id'] ?? 0) !== $userId) {
            return null;
        }

        if ((int) ($preview['expires_at'] ?? 0) < now()->timestamp) {
            $this->forget($token);

            return null;
        }

        return $preview;
    }

    public function forget(string $token): void
    {
        session()->forget(self::SESSION_PREFIX.$token);
    }

    /**
     * @param  array<string, mixed>  $preview
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateRow(array $preview, string $key, array $data): array
    {
        $index = null;

        foreach ($preview['rows'] as $rowIndex => $row) {
            if ($row['key'] === $key) {
                $index = $rowIndex;

                break;
            }
        }

        if ($index === null) {
            throw ValidationException::withMessages([
                'row' => 'Baris preview tidak ditemukan.',
            ]);
        }

        $row = $preview['rows'][$index];
        $period = collect($preview['periods'])->firstWhere('id', (int) $row['period_id']);

        if ($period === null) {
            throw ValidationException::withMessages([
                'row' => 'Periode pada baris preview tidak ditemukan.',
            ]);
        }

        $shift = Shift::query()
            ->where('unit_id', $period['unit_id'])
            ->where('is_active', true)
            ->find((int) $data['shift_id']);

        if ($shift === null) {
            throw ValidationException::withMessages([
                'shift_id' => 'Shift harus aktif dan berasal dari unit periode.',
            ]);
        }

        $postId = $shift->isDayOff() ? null : ($data['security_post_id'] ?? null);
        $postId = $postId === '' ? null : $postId;
        $post = null;

        if ($postId !== null) {
            $post = SecurityPost::query()
                ->where('unit_id', $period['unit_id'])
                ->find((int) $postId);

            if ($post === null) {
                throw ValidationException::withMessages([
                    'security_post_id' => 'Pos jaga harus berasal dari unit periode.',
                ]);
            }
        }

        $row['shift_id'] = (int) $shift->id;
        $row['shift_name'] = $shift->name;
        $row['shift_time'] = $this->shiftTime($shift);
        $row['shift_color'] = $shift->color;
        $row['security_post_id'] = $post?->id;
        $row['post_name'] = $post?->name;
        $row['edited'] = (int) $row['shift_id'] !== (int) $row['original_shift_id']
            || (int) ($row['security_post_id'] ?? 0) !== (int) ($row['original_security_post_id'] ?? 0);

        $preview['rows'][$index] = $row;
        $this->save($preview);

        return $row;
    }

    /**
     * @param  array<string, mixed>  $preview
     * @return array<string, int|array<int, int>>
     */
    public function confirm(array $preview, User $actor): array
    {
        if (($preview['errors'] ?? []) !== []) {
            throw ValidationException::withMessages([
                'preview' => 'Preview masih memiliki kesalahan konfigurasi. Perbaiki terlebih dahulu.',
            ]);
        }

        if (collect($preview['rows'])->contains(fn (array $row) => $row['action'] === 'conflict')) {
            throw ValidationException::withMessages([
                'preview' => 'Sebagian jadwal bertentangan dengan periode lain. Perbaiki konfigurasi terlebih dahulu.',
            ]);
        }

        if (($preview['rows'] ?? []) === []) {
            throw ValidationException::withMessages([
                'preview' => 'Tidak ada jadwal pada preview yang dapat disimpan.',
            ]);
        }

        $periodIds = collect($preview['periods'])->pluck('id')->map(fn ($id) => (int) $id)->all();
        $result = DB::transaction(function () use ($preview, $periodIds, $actor) {
            $periods = SchedulePeriod::query()
                ->whereIn('id', $periodIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($periods->count() !== count($periodIds)) {
                throw ValidationException::withMessages([
                    'preview' => 'Sebagian periode pada preview sudah tidak tersedia.',
                ]);
            }



            $securityIds = collect($preview['rows'])->pluck('security_id')->unique()->values()->all();
            $dates = collect($preview['rows'])->pluck('date')->unique()->values()->all();

            $existing = Schedule::query()
                ->whereIn('security_id', $securityIds)
                ->whereDate('date', '>=', min($dates))
                ->whereDate('date', '<=', max($dates))
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (Schedule $schedule) => $schedule->security_id.'|'.$schedule->date->toDateString());

            $shiftIds = collect($preview['rows'])->pluck('shift_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            $shiftsByUnit = Shift::query()
                ->whereIn('id', $shiftIds)
                ->where('is_active', true)
                ->get()
                ->groupBy('unit_id')
                ->map(fn ($items) => $items->keyBy('id'));

            $postIds = collect($preview['rows'])->pluck('security_post_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            $postsByUnit = $postIds === []
                ? collect()
                : SecurityPost::query()
                    ->whereIn('id', $postIds)
                    ->get()
                    ->groupBy('unit_id')
                    ->map(fn ($items) => $items->keyBy('id'));

            $seen = [];
            $created = 0;
            $updated = 0;
            $manualPreserved = 0;

            foreach ($preview['rows'] as $row) {
                $period = $periods->get((int) $row['period_id']);
                $dateLabel = Carbon::parse($row['date'])->locale('id')->translatedFormat('d F Y');
                $name = $row['full_name'] ?: 'Satpam #'.$row['security_id'];

                if ($period === null) {
                    throw ValidationException::withMessages([
                        'preview' => 'Periode pada baris preview tidak ditemukan.',
                    ]);
                }

                $duplicateKey = $row['security_id'].'|'.$row['date'];

                if (isset($seen[$duplicateKey])) {
                    throw ValidationException::withMessages([
                        'preview' => sprintf(
                            '%s memiliki lebih dari satu jadwal pada %s. Periksa pengaturan regu.',
                            $name,
                            $dateLabel
                        ),
                    ]);
                }

                $seen[$duplicateKey] = true;

                $shift = $shiftsByUnit->get((int) $period->unit_id)?->get((int) $row['shift_id']);

                if ($shift === null) {
                    throw ValidationException::withMessages([
                        'preview' => sprintf('%s: shift pada %s tidak valid atau nonaktif.', $name, $dateLabel),
                    ]);
                }

                $postId = $shift->isDayOff() ? null : $row['security_post_id'];

                if ($postId !== null) {
                    $post = $postsByUnit->get((int) $period->unit_id)?->get((int) $postId);

                    if ($post === null) {
                        throw ValidationException::withMessages([
                            'preview' => sprintf('%s: pos jaga pada %s tidak valid.', $name, $dateLabel),
                        ]);
                    }
                }

                $existingSchedule = $existing->get($duplicateKey);

                if ($existingSchedule !== null) {
                    if ((int) $existingSchedule->schedule_period_id !== (int) $period->id) {
                        throw ValidationException::withMessages([
                            'preview' => sprintf(
                                '%s (%s) sudah memiliki jadwal pada periode lain.',
                                $name,
                                $dateLabel
                            ),
                        ]);
                    }

                    if (in_array($existingSchedule->source, [Schedule::SOURCE_ADJUSTMENT, Schedule::SOURCE_MANUAL], true)) {
                        $manualPreserved++;

                        continue;
                    }

                    $existingSchedule->update(array_merge([
                        'schedule_period_member_id' => (int) $row['schedule_period_member_id'],
                        'security_id' => (int) $row['security_id'],
                        'shift_id' => (int) $shift->id,
                        'security_post_id' => $postId,
                        'schedule_pattern_id' => $row['schedule_pattern_id'] !== null ? (int) $row['schedule_pattern_id'] : null,
                        'pattern_day_order' => $row['pattern_day_order'] !== null ? (int) $row['pattern_day_order'] : null,
                        'date' => $row['date'],
                        'updated_by' => $actor->id,
                    ], Schedule::snapshotFromShift($shift)));

                    $updated++;

                    continue;
                }

                $source = ($preview['mode'] ?? null) === 'manual' || $period->isManual()
                    ? Schedule::SOURCE_MANUAL
                    : Schedule::SOURCE_SYSTEM_GENERATED;

                Schedule::create(array_merge([
                    'schedule_period_id' => (int) $period->id,
                    'schedule_period_member_id' => (int) $row['schedule_period_member_id'],
                    'security_id' => (int) $row['security_id'],
                    'shift_id' => (int) $shift->id,
                    'security_post_id' => $postId,
                    'schedule_pattern_id' => $row['schedule_pattern_id'] !== null ? (int) $row['schedule_pattern_id'] : null,
                    'pattern_day_order' => $row['pattern_day_order'] !== null ? (int) $row['pattern_day_order'] : null,
                    'date' => $row['date'],
                    'source' => $source,
                    'created_by' => $actor->id,
                ], Schedule::snapshotFromShift($shift)));

                $created++;
            }

            $readiness = app(AttendanceReadinessChecker::class);
            $generator = app(AttendanceGenerator::class);
            $attendanceCreated = 0;
            $attendanceSynced = 0;

            foreach ($periods as $period) {
                $check = $readiness->checkPeriod($period);

                if (! $check['ready']) {
                    $messages = collect($check['issues'] ?? [])->pluck('message')->filter()->unique()->values()->all();
                    $summary = $messages !== [] ? implode(' ', array_slice($messages, 0, 5)) : 'Data jadwal belum siap untuk dibuatkan absensi.';
                    throw ValidationException::withMessages([
                        'preview' => 'Jadwal tidak dapat disimpan karena data belum siap untuk absensi otomatis. '.$summary,
                    ]);
                }

                $generated = $generator->generateForLockedPeriod($period, $actor);

                if (! ($generated['ready'] ?? false)) {
                    $messages = collect($generated['errors'] ?? [])->filter()->unique()->values()->all();
                    $summary = $messages !== [] ? implode(' ', $messages) : 'Terjadi masalah saat membuat absensi otomatis.';
                    throw ValidationException::withMessages([
                        'preview' => 'Jadwal tidak dapat disimpan karena absensi otomatis gagal dibuat. '.$summary,
                    ]);
                }

                $attendanceCreated += (int) ($generated['created'] ?? 0);
                $attendanceSynced += (int) ($generated['synced'] ?? 0);

                $period->update(['status' => SchedulePeriod::STATUS_ACTIVE]);
            }

            return [
                'created' => $created,
                'updated' => $updated,
                'manual_preserved' => $manualPreserved,
                'attendance_created' => $attendanceCreated,
                'attendance_synced' => $attendanceSynced,
                'period_ids' => $periodIds,
            ];
        });

        $this->forget($preview['token']);

        return $result;
    }

    /**
     * Discard a preview and remove its untouched draft periods.
     *
     * @param  array<string, mixed>  $preview
     */
    public function discard(array $preview): void
    {
        $periodIds = collect($preview['periods'])->pluck('id')->map(fn ($id) => (int) $id)->all();

        try {
            DB::transaction(function () use ($periodIds) {
                $periods = SchedulePeriod::query()
                    ->whereIn('id', $periodIds)
                    ->lockForUpdate()
                    ->get();

                foreach ($periods as $period) {
                    if ($period->schedules()->exists()) {
                        continue;
                    }

                    $period->members()->delete();
                    $period->delete();
                }
            });
        } finally {
            $this->forget($preview['token']);
        }
    }

    /**
     * @param  array<string, mixed>  $preview
     * @return array{shifts: array<int, array<int, array<string, mixed>>>, posts: array<int, array<int, array<string, mixed>>>}
     */
    public function options(array $preview): array
    {
        $unitIds = collect($preview['periods'])->pluck('unit_id')->unique()->values()->all();

        $shifts = Shift::query()
            ->whereIn('unit_id', $unitIds)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'unit_id', 'name', 'start_time', 'end_time', 'end_day_offset', 'type'])
            ->groupBy('unit_id')
            ->map(fn ($items) => $items->map(fn (Shift $shift) => [
                'value' => (string) $shift->id,
                'label' => $shift->name.($this->shiftTime($shift) ? ' ('.$this->shiftTime($shift).')' : ''),
                'is_day_off' => $shift->isDayOff(),
            ])->values()->all())
            ->all();

        $posts = SecurityPost::query()
            ->whereIn('unit_id', $unitIds)
            ->orderBy('name')
            ->get(['id', 'unit_id', 'name'])
            ->groupBy('unit_id')
            ->map(fn ($items) => $items->map(fn (SecurityPost $post) => [
                'value' => (string) $post->id,
                'label' => $post->name,
            ])->values()->all())
            ->all();

        return [
            'shifts' => $shifts,
            'posts' => $posts,
        ];
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function save(array $preview): void
    {
        session()->put(self::SESSION_PREFIX.$preview['token'], $preview);
    }

    private function shiftTime(?Shift $shift): ?string
    {
        if ($shift === null || $shift->start_time === null || $shift->end_time === null) {
            return null;
        }

        return substr($shift->start_time, 0, 5).' - '.substr($shift->end_time, 0, 5)
            .($shift->end_day_offset ? ' (+1 hari)' : '');
    }
}
