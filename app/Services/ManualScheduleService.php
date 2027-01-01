<?php

namespace App\Services;

use App\Models\Schedule;
use App\Models\SchedulePeriod;
use App\Models\SecurityPost;
use App\Models\SecurityTeam;
use App\Models\Shift;
use App\Models\User;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManualScheduleService
{
    /**
     * Create a draft manual schedule period and build preview rows (no schedules/attendance persisted).
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, int>|null  $scope
     * @return array{period: SchedulePeriod, rows: array<int, array<string, mixed>>}
     */
    public function prepare(array $data, User $actor, ?array $scope): array
    {
        $unitId = (int) $data['unit_id'];
        $teamId = (int) $data['security_team_id'];
        $month = (int) $data['month'];
        $year = (int) $data['year'];
        $name = trim((string) $data['name']);

        if ($scope !== null && ! in_array($unitId, $scope, true)) {
            abort(403);
        }

        $start = Carbon::create($year, $month, 1)->startOfDay();
        $end = $start->copy()->endOfMonth()->startOfDay();
        $daysCount = (int) $start->diffInDays($end) + 1;

        try {
            return DB::transaction(function () use ($data, $actor, $unitId, $teamId, $start, $end, $daysCount, $name) {
                $team = SecurityTeam::query()
                    ->whereKey($teamId)
                    ->lockForUpdate()
                    ->first();

                if ($team === null || (int) $team->unit_id !== $unitId) {
                    throw ValidationException::withMessages([
                        'security_team_id' => 'Regu harus berada pada unit yang sama dengan periode.',
                    ]);
                }

                if (! $team->is_active) {
                    throw ValidationException::withMessages([
                        'security_team_id' => 'Regu nonaktif tidak dapat digunakan untuk periode jadwal baru.',
                    ]);
                }

                if (SchedulePeriod::hasPeriodInMonthRange($teamId, $start, $end)) {
                    throw ValidationException::withMessages([
                        'start_date' => 'Regu ini sudah memiliki periode jadwal pada salah satu bulan dalam rentang tanggal tersebut.',
                    ]);
                }

                if (SchedulePeriod::query()
                    ->where('security_team_id', $teamId)
                    ->overlapping($start, $end)
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'start_date' => 'Periode jadwal untuk regu ini sudah ada pada rentang tanggal tersebut.',
                    ]);
                }

                $team->loadMissing('unit');

                $members = $team->members()
                    ->with([
                        'security:id,user_id,full_name,registration_number',
                        'security.user:id,unit_id',
                    ])
                    ->whereDate('joined_at', '<=', $start->toDateString())
                    ->where(function ($query) use ($start) {
                        $query->whereNull('left_at')
                            ->orWhereDate('left_at', '>=', $start->toDateString());
                    })
                    ->orderBy('security_id')
                    ->get()
                    ->filter(fn ($member) => $member->security !== null
                        && $team->acceptsSecurity($member->security))
                    ->unique('security_id')
                    ->values();

                if ($members->isEmpty()) {
                    throw ValidationException::withMessages([
                        'security_team_id' => 'Regu tidak memiliki anggota aktif pada tanggal mulai periode.',
                    ]);
                }

                $memberIds = $members->pluck('security_id')->map(fn ($id) => (int) $id)->all();
                $memberNames = $members->mapWithKeys(fn ($member) => [
                    (int) $member->security_id => $member->security?->full_name ?? 'Satpam #'.$member->security_id,
                ]);

                $shifts = Shift::query()
                    ->where('unit_id', $unitId)
                    ->where('is_active', true)
                    ->get()
                    ->keyBy('id');

                $posts = SecurityPost::query()
                    ->where('unit_id', $unitId)
                    ->get()
                    ->keyBy('id');

                $existing = Schedule::query()
                    ->whereIn('security_id', $memberIds)
                    ->whereDate('date', '>=', $start->toDateString())
                    ->whereDate('date', '<=', $end->toDateString())
                    ->get(['security_id', 'date'])
                    ->keyBy(fn (Schedule $schedule) => $schedule->security_id.'|'.$schedule->date->toDateString());

                $prepared = [];
                $seen = [];

                foreach (array_values((array) ($data['schedules'] ?? [])) as $index => $row) {
                    $securityId = (int) ($row['security_id'] ?? 0);
                    $rawDate = trim((string) ($row['date'] ?? ''));

                    if (! in_array($securityId, $memberIds, true)) {
                        throw ValidationException::withMessages([
                            "schedules.{$index}.security_id" => 'Satpam bukan anggota aktif regu pada periode ini.',
                        ]);
                    }

                    try {
                        $date = Carbon::createFromFormat('Y-m-d', $rawDate)->startOfDay();
                    } catch (\Throwable) {
                        throw ValidationException::withMessages([
                            "schedules.{$index}.date" => 'Tanggal jadwal tidak valid.',
                        ]);
                    }

                    if ($date->lt($start) || $date->gt($end)) {
                        throw ValidationException::withMessages([
                            "schedules.{$index}.date" => 'Tanggal jadwal harus berada di dalam bulan periode.',
                        ]);
                    }

                    $dateString = $date->toDateString();
                    $key = $securityId.'|'.$dateString;

                    if (isset($seen[$key])) {
                        throw ValidationException::withMessages([
                            'schedules' => 'Terdapat jadwal ganda untuk satpam dan tanggal yang sama.',
                        ]);
                    }

                    $seen[$key] = true;

                    if ($existing->has($key)) {
                        throw ValidationException::withMessages([
                            'schedules' => sprintf(
                                'Satpam %s sudah memiliki jadwal pada %s. Periksa jadwal yang sudah ada sebelum menyimpan.',
                                $memberNames->get($securityId, 'Satpam #'.$securityId),
                                $date->format('d M Y')
                            ),
                        ]);
                    }

                    $shiftId = (int) ($row['shift_id'] ?? 0);
                    $shift = $shifts->get($shiftId);

                    if ($shift === null) {
                        throw ValidationException::withMessages([
                            "schedules.{$index}.shift_id" => 'Shift tidak aktif atau bukan milik unit periode.',
                        ]);
                    }

                    $postId = $row['security_post_id'] ?? null;
                    $postId = $postId === null || $postId === '' ? null : (int) $postId;

                    if ($shift->isDayOff()) {
                        if ($postId !== null) {
                            throw ValidationException::withMessages([
                                "schedules.{$index}.security_post_id" => 'Shift Lepas Dinas tidak boleh memiliki pos jaga.',
                            ]);
                        }

                        $postId = null;
                    } else {
                        if ($postId === null || ! $posts->has($postId)) {
                            throw ValidationException::withMessages([
                                "schedules.{$index}.security_post_id" => 'Pos jaga wajib dipilih untuk shift kerja dan harus berasal dari unit periode.',
                            ]);
                        }
                    }

                    $post = $postId !== null ? $posts->get($postId) : null;
                    $prepared[] = [
                        'security_id' => $securityId,
                        'date' => $dateString,
                        'shift_id' => $shiftId,
                        'security_post_id' => $postId,
                        'shift_name' => $shift->name,
                        'shift_code' => $shift->code,
                        'shift_type' => $shift->type,
                        'shift_start_time' => $shift->start_time,
                        'shift_end_time' => $shift->end_time,
                        'shift_end_day_offset' => (int) ($shift->end_day_offset ?? 0),
                        'shift_color' => $shift->color,
                        'post_name' => $post?->name,
                    ];
                }

                $expectedCount = count($memberIds) * $daysCount;

                if (count($prepared) !== $expectedCount) {
                    throw ValidationException::withMessages([
                        'schedules' => sprintf(
                            'Jadwal belum lengkap. Diperlukan %d jadwal (anggota x hari), tetapi hanya %d yang dikirim.',
                            $expectedCount,
                            count($prepared)
                        ),
                    ]);
                }

                $period = SchedulePeriod::create([
                    'unit_id' => $unitId,
                    'security_post_id' => null,
                    'security_team_id' => $team->id,
                    'security_team_name' => $team->name,
                    'security_team_code' => $team->code,
                    'name' => $name !== '' ? $name : $start->locale('id')->translatedFormat('F Y'),
                    'start_date' => $start->toDateString(),
                    'end_date' => $end->toDateString(),
                    'status' => SchedulePeriod::STATUS_DRAFT,
                    'method' => SchedulePeriod::METHOD_MANUAL,
                    'created_by' => $actor->id,
                ]);

                $memberIdBySecurity = [];

                foreach ($members as $index => $member) {
                    $snapshot = $period->members()->create([
                        'security_id' => (int) $member->security_id,
                        'schedule_pattern_id' => null,
                        'start_offset' => 0,
                        'sort_order' => $index,
                    ]);

                    $memberIdBySecurity[(int) $member->security_id] = (int) $snapshot->id;
                }

                $rows = [];
                foreach ($prepared as $row) {
                    $date = Carbon::parse($row['date']);
                    $shiftTime = $row['shift_start_time'] && $row['shift_end_time']
                        ? substr((string) $row['shift_start_time'], 0, 5).'-'.substr((string) $row['shift_end_time'], 0, 5).((int) ($row['shift_end_day_offset'] ?? 0) ? ' (+1 hari)' : '')
                        : null;
                    $rows[] = [
                        'key' => $period->id.'|'.$row['security_id'].'|'.$row['date'],
                        'period_id' => (int) $period->id,
                        'period_name' => $period->name,
                        'team_name' => $period->security_team_name ?? $team->name,
                        'unit_id' => (int) $period->unit_id,
                        'unit_name' => $period->unit?->unit_name ?? '-',
                        'date' => $row['date'],
                        'date_label' => $date->locale('id')->translatedFormat('d F Y'),
                        'weekday' => $date->locale('id')->translatedFormat('l'),
                        'security_id' => (int) $row['security_id'],
                        'full_name' => $memberNames->get((int) $row['security_id'], 'Satpam #'.$row['security_id']),
                        'schedule_period_member_id' => (int) $memberIdBySecurity[$row['security_id']],
                        'schedule_pattern_id' => null,
                        'pattern_name' => null,
                        'pattern_day_order' => null,
                        'shift_id' => (int) $row['shift_id'],
                        'shift_name' => $row['shift_name'],
                        'shift_time' => $shiftTime,
                        'shift_color' => $row['shift_color'] ?? null,
                        'security_post_id' => $row['security_post_id'] !== null ? (int) $row['security_post_id'] : null,
                        'post_name' => $row['post_name'] ?? null,
                        'original_shift_id' => (int) $row['shift_id'],
                        'original_shift_name' => $row['shift_name'],
                        'original_security_post_id' => $row['security_post_id'] !== null ? (int) $row['security_post_id'] : null,
                        'original_post_name' => $row['post_name'] ?? null,
                        'action' => 'create',
                        'edited' => false,
                    ];
                }

                usort($rows, function (array $a, array $b) {
                    return [$a['date'], $a['full_name']] <=> [$b['date'], $b['full_name']];
                });

                return [
                    'period' => $period->loadMissing(['unit:id,unit_name', 'securityPost:id,post_code,name', 'securityTeam:id,code,name']),
                    'rows' => $rows,
                ];
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'schedules' => 'Jadwal bertentangan dengan data yang baru saja diubah oleh proses lain. Muat ulang data lalu coba lagi.',
            ]);
        }
    }
}
