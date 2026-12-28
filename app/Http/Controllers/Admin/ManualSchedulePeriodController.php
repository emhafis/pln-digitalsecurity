<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SchedulePeriod;
use App\Models\SecurityPost;
use App\Models\SecurityTeam;
use App\Models\Shift;
use App\Models\Unit;
use App\Services\ManualScheduleService;
use App\Support\AttendanceClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ManualSchedulePeriodController extends Controller
{
    /**
     * Manual schedule creation form.
     */
    public function create(Request $request): Response
    {
        $scope = $this->unitScope($request);

        if ($scope !== null && $request->user()?->unit_id === null) {
            abort(403);
        }

        $selectedUnitId = $this->resolveSelectedUnitId($request, $scope);
        $today = AttendanceClock::todayWib();

        return Inertia::render('Admin/SchedulePeriod/ManualCreate', [
            'units' => $this->units($scope),
            'teams' => $this->teamOptions($scope),
            'shifts' => $this->shiftOptions($scope),
            'posts' => $this->postOptions($scope),
            'today' => $today,
            'filters' => [
                'unit_id' => $selectedUnitId ?? '',
                'month' => $this->queryInt($request, 'month') ?? (int) substr($today, 5, 2),
                'year' => $this->queryInt($request, 'year') ?? (int) substr($today, 0, 4),
            ],
        ]);
    }

    /**
     * Store a fully manual schedule period.
     */
    public function store(Request $request, ManualScheduleService $service): RedirectResponse
    {
        $scope = $this->unitScope($request);

        if ($scope !== null && $request->user()?->unit_id === null) {
            abort(403);
        }

        $unitRule = $scope === null
            ? ['integer', 'exists:units,id']
            : ['integer', Rule::in($scope)];

        $validated = $request->validate([
            'unit_id' => array_merge($unitRule, ['required']),
            'security_team_id' => [
                'required',
                'integer',
                Rule::exists('security_teams', 'id')->where(
                    fn ($query) => $query->where('unit_id', (int) $request->input('unit_id'))
                ),
            ],
            'month' => ['required', 'integer', 'between:1,12'],
            'year' => ['required', 'integer', 'between:2000,2100'],
            'name' => ['nullable', 'string', 'max:255'],
            'schedules' => ['required', 'array', 'min:1'],
            'schedules.*.security_id' => ['required', 'integer'],
            'schedules.*.date' => ['required', 'date_format:Y-m-d'],
            'schedules.*.shift_id' => ['required', 'integer'],
            'schedules.*.security_post_id' => ['nullable', 'integer'],
        ], [
            'security_team_id.exists' => 'Regu harus berada pada unit yang sama dengan periode.',
        ]);

        $period = $service->store($validated, $request->user(), $scope);

        app(\App\Services\ActivityLogService::class)->log([
            'action' => 'created',
            'module' => 'Periode Jadwal',
            'description' => 'Membuat periode jadwal manual: '.$period->name,
            'subject' => $period,
            'unit_id' => $period->unit_id,
            'new_values' => [
                'name' => $period->name,
                'method' => SchedulePeriod::METHOD_MANUAL,
                'start_date' => $period->start_date?->toDateString(),
                'end_date' => $period->end_date?->toDateString(),
                'status' => $period->status,
                'security_team_id' => $period->security_team_id,
                'members_count' => $period->members()->count(),
                'schedules_count' => $period->schedules()->count(),
            ],
        ]);

        $generated = $period->getAttribute('attendance_generation') ?? [];
        $message = 'Periode jadwal manual berhasil dibuat. Absensi otomatis: '.((int) ($generated['created'] ?? 0)).' dibuat, '.((int) ($generated['synced'] ?? 0)).' disinkronkan.';

        return redirect()
            ->route('admin.schedule-period.show', $period->id)
            ->with('success', $message);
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
     * @return array<int, array<string, mixed>>
     */
    private function teamOptions(?array $scope): array
    {
        return SecurityTeam::query()
            ->when($scope !== null, fn ($query) => $query->whereIn('unit_id', $scope))
            ->with([
                'members.security:id,user_id,full_name,registration_number',
            ])
            ->orderBy('name')
            ->get(['id', 'unit_id', 'name', 'code', 'is_active'])
            ->map(fn (SecurityTeam $team) => [
                'value' => $team->id,
                'label' => $team->code.' - '.$team->name.($team->is_active ? '' : ' (Nonaktif)'),
                'unit_id' => $team->unit_id,
                'is_active' => $team->is_active,
                'memberships' => $team->members->map(fn ($member) => [
                    'security_id' => $member->security_id,
                    'joined_at' => $member->joined_at?->format('Y-m-d'),
                    'left_at' => $member->left_at?->format('Y-m-d'),
                    'full_name' => $member->security?->full_name ?? '-',
                    'registration_number' => $member->security?->registration_number,
                ])->values(),
            ])
            ->toArray();
    }

    /**
     * @param  array<int, int>|null  $scope
     * @return array<int, array<string, mixed>>
     */
    private function shiftOptions(?array $scope): array
    {
        return Shift::query()
            ->when($scope !== null, fn ($query) => $query->whereIn('unit_id', $scope))
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'unit_id', 'name', 'code', 'type', 'start_time', 'end_time', 'end_day_offset', 'color'])
            ->map(fn (Shift $shift) => [
                'value' => $shift->id,
                'label' => $shift->name,
                'unit_id' => $shift->unit_id,
                'name' => $shift->name,
                'code' => $shift->code,
                'type' => $shift->type,
                'start_time' => $shift->start_time !== null ? substr((string) $shift->start_time, 0, 5) : null,
                'end_time' => $shift->end_time !== null ? substr((string) $shift->end_time, 0, 5) : null,
                'end_day_offset' => (int) $shift->end_day_offset,
                'color' => $shift->color,
            ])
            ->toArray();
    }

    /**
     * @param  array<int, int>|null  $scope
     * @return array<int, array<string, mixed>>
     */
    private function postOptions(?array $scope): array
    {
        return SecurityPost::query()
            ->when($scope !== null, fn ($query) => $query->whereIn('unit_id', $scope))
            ->orderBy('name')
            ->get(['id', 'unit_id', 'post_code', 'name'])
            ->map(fn (SecurityPost $post) => [
                'value' => $post->id,
                'label' => $post->name,
                'unit_id' => $post->unit_id,
                'post_code' => $post->post_code,
            ])
            ->toArray();
    }

    private function resolveSelectedUnitId(Request $request, ?array $scope): ?int
    {
        if ($scope !== null) {
            $userUnitId = $request->user()?->unit_id;

            if ($userUnitId !== null && in_array((int) $userUnitId, $scope, true)) {
                return (int) $userUnitId;
            }

            return null;
        }

        $raw = trim((string) $request->query('unit_id', ''));

        if ($raw === '' || ! is_numeric($raw)) {
            return null;
        }

        $candidate = (int) $raw;

        return Unit::query()->whereKey($candidate)->exists() ? $candidate : null;
    }

    /**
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

    private function queryInt(Request $request, string $key): ?int
    {
        $raw = trim((string) $request->query($key, ''));

        return $raw !== '' && is_numeric($raw) ? (int) $raw : null;
    }
}
