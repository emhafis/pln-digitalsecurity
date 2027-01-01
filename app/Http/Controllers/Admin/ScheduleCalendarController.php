<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PatrolSession;
use App\Models\PatrolSessionMember;
use App\Models\Schedule;
use App\Models\SchedulePeriod;
use App\Models\Security;
use App\Models\SecurityPost;
use App\Models\SecurityTeam;
use App\Models\Shift;
use App\Models\Unit;
use App\Support\AttendanceClock;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ScheduleCalendarController extends Controller
{
    /**
     * Monthly calendar and monitoring view for stored schedules.
     */
    public function index(Request $request): Response
    {
        $scope = $this->unitScope($request);
        $isSuperadmin = $request->user()?->role === 'superadmin';

        $month = $this->queryMonth($request);
        $monthStart = Carbon::createFromFormat(
            'Y-m',
            $month,
            AttendanceClock::OPERATIONAL_TIMEZONE
        )->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();

        $status = (string) $request->query('status', '');
        if (! in_array($status, $this->statuses(), true)) {
            $status = '';
        }

        $view = in_array($request->query('view'), ['list', 'table'], true)
            ? (string) $request->query('view')
            : 'calendar';

        $requiresUnitSelection = false;

        if ($isSuperadmin) {
            $rawUnitId = trim((string) $request->query('unit_id', ''));

            if ($rawUnitId === '' || ! is_numeric($rawUnitId)) {
                $requiresUnitSelection = true;
                $filterUnitId = null;
            } else {
                $candidate = (int) $rawUnitId;
                $exists = Unit::query()->whereKey($candidate)->exists();

                if (! $exists) {
                    $requiresUnitSelection = true;
                    $filterUnitId = null;
                } else {
                    $filterUnitId = $candidate;
                }
            }
        } else {
            $filterUnitId = $this->resolveFilterUnitId($request, $scope);
        }

        $filterPostId = $this->resolvePostId($request, $scope);
        $filterTeamId = $this->resolveTeamId($request, $scope, $filterPostId);
        $filterSecurityId = $this->resolveSecurityId($request, $scope);

        if ($requiresUnitSelection) {
            return Inertia::render('Admin/ScheduleCalendar/Index', [
                'month' => $month,
                'month_label' => $this->monthLabel($monthStart),
                'prev_month' => $monthStart->copy()->subMonthNoOverflow()->format('Y-m'),
                'next_month' => $monthStart->copy()->addMonthNoOverflow()->format('Y-m'),
                'days' => $this->days($monthStart, $monthEnd),
                'leading_blanks' => $monthStart->dayOfWeekIso - 1,
                'rows' => [],
                'legend' => [],
                'units' => $this->units($scope),
                'posts' => [],
                'teams' => [],
                'securities' => [],
                'shiftOptions' => [],
                'postOptions' => [],
                'filters' => [
                    'month' => $month,
                    'unit_id' => '',
                    'security_post_id' => '',
                    'security_team_id' => '',
                    'security_id' => '',
                    'status' => $status,
                    'view' => $view,
                ],
                'statusOptions' => [
                    ['value' => '', 'label' => 'Semua Status'],
                    ['value' => SchedulePeriod::STATUS_DRAFT, 'label' => 'Draft'],
                    ['value' => SchedulePeriod::STATUS_ACTIVE, 'label' => 'Aktif'],
                    ['value' => SchedulePeriod::STATUS_COMPLETED, 'label' => 'Selesai'],
                ],
                'requires_unit_selection' => true,
            ]);
        }

        $query = Schedule::query()
            ->with([
                'security:id,user_id,full_name,registration_number',
                'shift:id,unit_id,name,code,type,start_time,end_time,end_day_offset,color,is_active',
                'securityPost:id,unit_id,post_code,name',
                'schedulePeriod:id,unit_id,security_post_id,security_team_id,name,status,method',
                'schedulePeriod.unit:id,unit_name',
                'schedulePeriod.securityPost:id,unit_id,post_code,name',
                'schedulePeriod.securityTeam:id,code,name',
                'schedulePeriodMember:id,schedule_period_id,security_id,sort_order',
                'schedulePattern.details:id,schedule_pattern_id,day_order,code',
                'updater:id,name',
            ])
            ->leftJoin('schedule_period_members as spm', 'spm.id', '=', 'schedules.schedule_period_member_id')
            ->select('schedules.*')
            ->whereDate('schedules.date', '>=', $monthStart->toDateString())
            ->whereDate('schedules.date', '<=', $monthEnd->toDateString());

        $query->whereHas('schedulePeriod', function ($periodQuery) use ($scope, $filterUnitId, $filterTeamId, $status) {
            if ($scope !== null) {
                $periodQuery->whereIn('unit_id', $scope);
            }

            if ($filterUnitId !== null) {
                $periodQuery->where('unit_id', $filterUnitId);
            }

            if ($filterTeamId !== null) {
                $periodQuery->where('security_team_id', $filterTeamId);
            }

            if ($status !== '') {
                $periodQuery->where('status', $status);
            }
        });

        if ($filterPostId !== null) {
            $query->where(function ($postQuery) use ($filterPostId) {
                $postQuery->where('schedules.security_post_id', $filterPostId)
                    ->orWhere(function ($legacy) use ($filterPostId) {
                        $legacy->whereNull('schedules.security_post_id')
                            ->whereHas('schedulePeriod', fn ($periodQuery) => $periodQuery->where('security_post_id', $filterPostId));
                    });
            });
        }

        if ($filterSecurityId !== null) {
            $query->where('schedules.security_id', $filterSecurityId);
        }

        $schedules = $query
            ->orderBy('schedules.date')
            ->orderByRaw('CASE WHEN spm.sort_order IS NULL THEN 1 ELSE 0 END')
            ->orderBy('spm.sort_order')
            ->orderBy('schedules.security_id')
            ->get();

        $patrolActivityScheduleIds = PatrolSessionMember::query()
            ->whereIn('schedule_id', $schedules->pluck('id')->filter()->all())
            ->whereHas('patrolSession', function ($sessionQuery) {
                $sessionQuery->whereNotNull('started_at')
                    ->orWhereNotNull('ended_at')
                    ->orWhereIn('status', [
                        PatrolSession::STATUS_ACTIVE,
                        PatrolSession::STATUS_COMPLETED,
                        PatrolSession::STATUS_INCOMPLETE,
                    ])
                    ->orWhereHas('scans')
                    ->orWhereHas('scans.photos');
            })
            ->pluck('schedule_id')
            ->map(fn ($id) => (int) $id)
            ->flip()
            ->all();

        $rows = $schedules
            ->map(fn (Schedule $schedule) => $this->row($schedule, isset($patrolActivityScheduleIds[(int) $schedule->id])))
            ->values()
            ->all();

        return Inertia::render('Admin/ScheduleCalendar/Index', [
            'month' => $month,
            'month_label' => $this->monthLabel($monthStart),
            'prev_month' => $monthStart->copy()->subMonthNoOverflow()->format('Y-m'),
            'next_month' => $monthStart->copy()->addMonthNoOverflow()->format('Y-m'),
            'days' => $this->days($monthStart, $monthEnd),
            'leading_blanks' => $monthStart->dayOfWeekIso - 1,
            'rows' => $rows,
            'legend' => $this->legend($schedules),
            'units' => $this->units($scope),
            'posts' => $this->posts($scope, $filterUnitId),
            'teams' => $this->teams($scope, $filterPostId, $filterUnitId),
            'securities' => $this->securities($scope, $filterUnitId, $filterPostId, $filterTeamId),
            'shiftOptions' => $this->shiftOptions($scope, $filterUnitId),
            'postOptions' => $this->postOptions($scope, $filterUnitId),
            'filters' => [
                'month' => $month,
                'unit_id' => $filterUnitId ?? '',
                'security_post_id' => $filterPostId ?? '',
                'security_team_id' => $filterTeamId ?? '',
                'security_id' => $filterSecurityId ?? '',
                'status' => $status,
                'view' => $view,
            ],
            'statusOptions' => [
                ['value' => '', 'label' => 'Semua Status'],
                ['value' => SchedulePeriod::STATUS_DRAFT, 'label' => 'Draft'],
                ['value' => SchedulePeriod::STATUS_ACTIVE, 'label' => 'Aktif'],
                ['value' => SchedulePeriod::STATUS_COMPLETED, 'label' => 'Selesai'],
            ],
            'requires_unit_selection' => false,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Schedule $schedule, bool $hasPatrolActivity = false): array
    {
        $period = $schedule->schedulePeriod;
        $shift = $schedule->shift;

        $rotationCode = null;
        if ($schedule->schedule_pattern_id !== null && $schedule->pattern_day_order !== null) {
            $rotationCode = $schedule->schedulePattern?->details
                ?->firstWhere('day_order', (int) $schedule->pattern_day_order)
                ?->code;
        }

        return [
            'id' => $schedule->id,
            'date' => $schedule->date->toDateString(),
            'date_label' => $schedule->date->format('d M Y'),
            'day' => $schedule->date->day,
            'security_id' => $schedule->security_id,
            'full_name' => $schedule->security?->full_name ?? '-',
            'registration_number' => $schedule->security?->registration_number,
            'member_sort_order' => $schedule->schedulePeriodMember?->sort_order,
            'shift_id' => $schedule->shift_id,
            'shift_name' => $schedule->resolvedShiftName(),
            'shift_code' => $schedule->resolvedShiftCode(),
            'rotation_code' => $rotationCode,
            'pattern_day_order' => $schedule->pattern_day_order,
            'shift_color' => $shift?->color,
            'shift_time' => $this->shiftTime($schedule),
            'end_day_offset' => $schedule->resolvedShiftEndDayOffset(),
            'is_off' => $this->isOffShift($schedule),
            'security_post_id' => $schedule->security_post_id,
            'is_manual' => ($period?->method ?? SchedulePeriod::METHOD_ROTATION) === SchedulePeriod::METHOD_MANUAL,
            'has_patrol_activity' => $hasPatrolActivity,
            'source' => $schedule->source,
            'notes' => $schedule->notes,
            'updated_by_name' => $schedule->updater?->name,
            'updated_at' => AttendanceClock::formatWib($schedule->updated_at),
            'period_id' => $schedule->schedule_period_id,
            'period_name' => $period?->name,
            'period_status' => $period?->status,
            'period_status_label' => $period ? $this->statusLabel($period->status) : null,
            'unit_id' => $period?->unit_id,
            'unit_name' => $period?->unit?->unit_name,
            'post_name' => $schedule->securityPost?->name ?? $period?->securityPost?->name,
            'team_name' => $period?->securityTeam?->name ?? $period?->security_team_name,
            'can_edit' => $period !== null && $period->status !== SchedulePeriod::STATUS_COMPLETED,
        ];
    }

    /**
     * @param  Collection<int, Schedule>  $schedules
     * @return array<int, array<string, mixed>>
     */
    private function legend($schedules): array
    {
        return $schedules
            ->map(function (Schedule $schedule) {
                $shift = $schedule->shift;
                if ($shift === null && $schedule->shift_id === null) {
                    return null;
                }
                return (object) [
                    'id' => $schedule->shift_id ?? $shift?->id,
                    'name' => $schedule->resolvedShiftName(),
                    'code' => $schedule->resolvedShiftCode(),
                    'color' => $shift?->color,
                    'is_off' => $this->isOffShift($schedule),
                ];
            })
            ->filter()
            ->unique('id')
            ->map(fn (object $shift) => [
                'id' => $shift->id,
                'name' => $shift->name,
                'code' => $shift->code,
                'color' => $shift->color,
                'is_off' => $shift->is_off,
            ])
            ->sortBy('name')
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function days(Carbon $start, Carbon $end): array
    {
        $weekdayLabels = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'];
        $today = AttendanceClock::todayWib();

        $days = [];
        $cursor = $start->copy();

        while ($cursor->lte($end)) {
            $days[] = [
                'date' => $cursor->toDateString(),
                'day' => $cursor->day,
                'weekday' => $weekdayLabels[$cursor->dayOfWeekIso],
                'is_weekend' => in_array($cursor->dayOfWeekIso, [6, 7], true),
                'is_today' => $cursor->toDateString() === $today,
            ];

            $cursor->addDay();
        }

        return $days;
    }

        private function shiftTime(Schedule|Shift|null $source): ?string
    {
        if ($source === null) {
            return null;
        }

        $start = $source instanceof Schedule ? $source->resolvedShiftStartTime() : $source->start_time;
        $end = $source instanceof Schedule ? $source->resolvedShiftEndTime() : $source->end_time;
        $offset = $source instanceof Schedule ? $source->resolvedShiftEndDayOffset() : (int) ($source->end_day_offset ?? 0);

        if (! $start || ! $end) {
            return null;
        }

        return substr((string) $start, 0, 5).' - '.substr((string) $end, 0, 5)
            .($offset ? ' (+1 hari)' : '');
    }

        private function isOffShift(Schedule|Shift|null $source): bool
    {
        if ($source === null) {
            return false;
        }

        if ($source instanceof Schedule) {
            return $source->isDayOffShift();
        }

        if (method_exists($source, 'isDayOff') && $source->isDayOff()) {
            return true;
        }

        if (($source->type ?? null) === Shift::TYPE_DAY_OFF) {
            return true;
        }

        $haystack = Str::lower(trim(($source->name ?? '').' '.($source->code ?? '')));

        return str_contains($haystack, 'lepas')
            || str_contains($haystack, 'libur')
            || str_contains($haystack, 'off');
    }

    private function monthLabel(Carbon $date): string
    {
        $months = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];

        return $months[$date->month].' '.$date->year;
    }

    private function queryMonth(Request $request): string
    {
        $raw = trim((string) $request->query('month', ''));

        if ($raw !== '') {
            try {
                return Carbon::createFromFormat(
                    'Y-m',
                    $raw,
                    AttendanceClock::OPERATIONAL_TIMEZONE
                )->format('Y-m');
            } catch (\Throwable) {
                // Fall through to the current operational month.
            }
        }

        return AttendanceClock::nowWib()->format('Y-m');
    }

    /**
     * @param  array<int, int>|null  $scope
     */
    private function resolvePostId(Request $request, ?array $scope): ?int
    {
        $postId = $this->queryInt($request, 'security_post_id');

        if ($postId === null) {
            return null;
        }

        $post = SecurityPost::query()->find($postId);

        if ($post === null) {
            return null;
        }

        if ($scope !== null && ! in_array((int) $post->unit_id, $scope, true)) {
            return null;
        }

        return $postId;
    }

    /**
     * @param  array<int, int>|null  $scope
     */
    private function resolveTeamId(Request $request, ?array $scope, ?int $postId): ?int
    {
        $teamId = $this->queryInt($request, 'security_team_id');

        if ($teamId === null) {
            return null;
        }

        $team = SecurityTeam::query()->find($teamId, ['id', 'unit_id']);

        if ($team === null) {
            return null;
        }

        if ($scope !== null && ! in_array((int) $team->unit_id, $scope, true)) {
            return null;
        }

        return $teamId;
    }

    /**
     * @param  array<int, int>|null  $scope
     */
    private function resolveSecurityId(Request $request, ?array $scope): ?int
    {
        $securityId = $this->queryInt($request, 'security_id');

        if ($securityId === null) {
            return null;
        }

        $security = Security::query()->with('user:id,unit_id')->find($securityId);

        if ($security === null) {
            return null;
        }

        if ($scope !== null && ! in_array((int) $security->user?->unit_id, $scope, true)) {
            return null;
        }

        return $securityId;
    }

    /**
     * @return array<int, string>
     */
    private function statuses(): array
    {
        return [
            SchedulePeriod::STATUS_DRAFT,
            SchedulePeriod::STATUS_ACTIVE,
            SchedulePeriod::STATUS_COMPLETED,
        ];
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            SchedulePeriod::STATUS_DRAFT => 'Draft',
            SchedulePeriod::STATUS_ACTIVE => 'Aktif',
            SchedulePeriod::STATUS_COMPLETED => 'Selesai',
            default => ucfirst($status),
        };
    }

    /**
     * @param  array<int, int>|null  $scope
     * @return array<int, array{value: int, label: string}>
     */
    private function units(?array $scope): array
    {
        return Unit::query()
            ->when($scope !== null, fn ($query) => $query->whereIn('id', $scope))
            ->orderBy('unit_name')
            ->get(['id', 'unit_name'])
            ->map(fn (Unit $unit) => [
                'value' => $unit->id,
                'label' => $unit->unit_name,
            ])
            ->toArray();
    }

    /**
     * @param  array<int, int>|null  $scope
     * @return array<int, array{value: int, label: string, unit_id: int}>
     */
    private function posts(?array $scope, ?int $unitId): array
    {
        return SecurityPost::query()
            ->when($scope !== null, fn ($query) => $query->whereIn('unit_id', $scope))
            ->when($unitId !== null, fn ($query) => $query->where('unit_id', $unitId))
            ->orderBy('name')
            ->get(['id', 'unit_id', 'post_code', 'name'])
            ->map(fn (SecurityPost $post) => [
                'value' => $post->id,
                'label' => $post->post_code.' — '.$post->name,
                'unit_id' => $post->unit_id,
            ])
            ->toArray();
    }

    /**
     * @param  array<int, int>|null  $scope
     * @return array<int, array{value: int, label: string, type: string|null, name: string, unit_id: int}>
     */
    private function shiftOptions(?array $scope, ?int $unitId): array
    {
        return Shift::query()
            ->when($scope !== null, fn ($query) => $query->whereIn('unit_id', $scope))
            ->when($unitId !== null, fn ($query) => $query->where('unit_id', $unitId))
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'unit_id', 'name', 'code', 'type', 'start_time', 'end_time', 'end_day_offset'])
            ->map(fn (Shift $shift) => [
                'value' => $shift->id,
                'label' => $shift->name.($this->shiftTime($shift) ? ' ('.$this->shiftTime($shift).')' : ''),
                'type' => $shift->type,
                'name' => $shift->name,
                'unit_id' => $shift->unit_id,
            ])
            ->toArray();
    }

    /**
     * @param  array<int, int>|null  $scope
     * @return array<int, array{value: int, label: string, post_code: string|null, unit_id: int}>
     */
    private function postOptions(?array $scope, ?int $unitId): array
    {
        return SecurityPost::query()
            ->when($scope !== null, fn ($query) => $query->whereIn('unit_id', $scope))
            ->when($unitId !== null, fn ($query) => $query->where('unit_id', $unitId))
            ->orderBy('name')
            ->get(['id', 'unit_id', 'post_code', 'name'])
            ->map(fn (SecurityPost $post) => [
                'value' => $post->id,
                'label' => $post->name,
                'post_code' => $post->post_code,
                'unit_id' => $post->unit_id,
            ])
            ->toArray();
    }

    /**
     * @param  array<int, int>|null  $scope
     * @return array<int, array{value: int, label: string, security_post_id: int, unit_id: int|null}>
     */
    private function teams(?array $scope, ?int $postId, ?int $unitId): array
    {
        return SecurityTeam::query()
            ->when($scope !== null, fn ($query) => $query->whereIn('unit_id', $scope))
            ->when($unitId !== null, fn ($query) => $query->where('unit_id', $unitId))
            ->orderBy('name')
            ->get(['id', 'unit_id', 'name', 'code'])
            ->map(fn (SecurityTeam $team) => [
                'value' => $team->id,
                'label' => $team->code.' - '.$team->name,
                'unit_id' => $team->unit_id,
            ])
            ->toArray();
    }

    /**
     * @param  array<int, int>|null  $scope
     * @return array<int, array{value: int, label: string, unit_id: int|null}>
     */
    private function securities(?array $scope, ?int $unitId, ?int $postId, ?int $teamId): array
    {
        return Security::query()
            ->when($scope !== null, function ($query) use ($scope) {
                $query->whereHas('user', fn ($userQuery) => $userQuery->whereIn('unit_id', $scope));
            })
            ->when($unitId !== null, function ($query) use ($unitId) {
                $query->whereHas('user', fn ($userQuery) => $userQuery->where('unit_id', $unitId));
            })
            ->when($teamId !== null, function ($query) use ($teamId) {
                $query->whereHas('schedulePeriodMembers.schedulePeriod', function ($periodQuery) use ($teamId) {
                    $periodQuery->where('security_team_id', $teamId);
                });
            })
            ->when($postId !== null, function ($query) use ($postId) {
                $query->whereHas('schedulePeriodMembers.schedulePeriod', function ($periodQuery) use ($postId) {
                    $periodQuery->where('security_post_id', $postId);
                });
            })
            ->with('user:id,unit_id')
            ->orderBy('full_name')
            ->get(['id', 'user_id', 'full_name', 'registration_number'])
            ->map(fn (Security $security) => [
                'value' => $security->id,
                'label' => $security->full_name.($security->registration_number ? ' ('.$security->registration_number.')' : ''),
                'unit_id' => $security->user?->unit_id,
            ])
            ->toArray();
    }

    /**
     * Unit scope for the current user.
     *
     * - null  => unlimited (superadmin).
     * - array => allowed unit ids (user unit + descendants), [] when none.
     *
     * @return array<int, int>|null
     */
    private function unitScope(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null) {
            return [];
        }

        if ($user->role === 'superadmin') {
            return null;
        }

        if (! in_array($user->role, ['security', 'admin'], true) || $user->unit_id === null) {
            return [];
        }

        return array_map('intval', $user->unit?->descendantIds() ?? [$user->unit_id]);
    }

    /**
     * Effective unit filter for the calendar (scope-safe).
     *
     * @param  array<int, int>|null  $scope
     */
    private function resolveFilterUnitId(Request $request, ?array $scope): ?int
    {
        if (! $request->query->has('unit_id')) {
            if ($scope === null) {
                return null;
            }

            $userUnitId = $request->user()?->unit_id;

            return $userUnitId !== null && in_array((int) $userUnitId, $scope, true)
                ? (int) $userUnitId
                : null;
        }

        $raw = trim((string) $request->query('unit_id', ''));

        if ($raw === '' || ! is_numeric($raw)) {
            return null;
        }

        $candidate = (int) $raw;

        if ($scope !== null && ! in_array($candidate, $scope, true)) {
            return null;
        }

        return $candidate;
    }

    private function queryInt(Request $request, string $key): ?int
    {
        $raw = trim((string) $request->query($key, ''));

        return $raw !== '' && is_numeric($raw) ? (int) $raw : null;
    }
}
