<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Schedule;
use App\Models\SchedulePeriod;
use App\Models\Security;
use App\Models\SecurityTeam;
use App\Models\SecurityTeamMember;
use App\Models\Unit;
use App\Services\ActivityLogService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SecurityTeamController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));

        $sortColumns = [
            'code' => 'security_teams.code',
            'name' => 'security_teams.name',
            'status' => 'security_teams.is_active',
            'members' => 'active_members_count',
            'dibuat' => 'security_teams.created_at',
        ];

        $sort = (string) $request->query('sort', 'name');
        if (! array_key_exists($sort, $sortColumns) && $sort !== 'unit') {
            $sort = 'name';
        }
        $dir = $request->query('dir', 'asc') === 'desc' ? 'desc' : 'asc';

        $activeFilter = (string) $request->query('is_active', '');
        if (! in_array($activeFilter, ['0', '1'], true)) {
            $activeFilter = '';
        }

        $query = SecurityTeam::query()
            ->with(['unit'])
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('security_teams.code', 'like', "%{$search}%")
                        ->orWhere('security_teams.name', 'like', "%{$search}%")
                        ->orWhere('security_teams.description', 'like', "%{$search}%");
                });
            })
            ->when($activeFilter !== '', function ($query) use ($activeFilter) {
                $query->where('security_teams.is_active', $activeFilter === '1');
            });

        $scope = $this->unitScope($request);
        if ($scope !== null) {
            $query->whereIn('security_teams.unit_id', $scope);
        }

        $filterUnitId = $this->resolveFilterUnitId($request, $scope);
        if ($filterUnitId !== null) {
            $query->where('security_teams.unit_id', $filterUnitId);
        }

        if ($sort === 'unit') {
            $query->leftJoin('units', 'security_teams.unit_id', '=', 'units.id')
                ->orderBy('units.unit_name', $dir)
                ->select('security_teams.*');
        } else {
            $query->orderBy($sortColumns[$sort], $dir);
        }

        $query->withCount(['activeMembers', 'members', 'schedulePeriods']);
        $paginator = $query->paginate(50);

        return Inertia::render('Admin/SecurityTeam/Index', [
            'teams' => $paginator->getCollection()->map(fn (SecurityTeam $team) => $this->listItem($team)),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'search' => $search,
            'sort' => $sort,
            'dir' => $dir,
            'is_active' => $activeFilter,
            'units' => $this->units($scope),
            'unit_id' => $filterUnitId ?? '',
        ]);
    }

    public function create(Request $request): Response
    {
        $scope = $this->unitScope($request);
        if ($scope !== null && $request->user()?->unit_id === null) {
            abort(403);
        }

        return Inertia::render('Admin/SecurityTeam/Create', [
            'units' => $this->units($scope),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $scope = $this->unitScope($request);
        if ($scope !== null && $request->user()?->unit_id === null) {
            abort(403);
        }

        $this->normalizeInput($request);
        $validated = $this->validateTeam($request, null, $scope);
        $team = SecurityTeam::create($validated);

        app(ActivityLogService::class)->log([
            'action' => 'created',
            'module' => 'Regu',
            'description' => 'Membuat regu: '.$team->name,
            'subject' => $team,
            'unit_id' => $team->unit_id,
            'new_values' => $team->only(['name', 'code', 'unit_id', 'is_active', 'description']),
        ]);

        return redirect()
            ->route('admin.security-team.show', $team->id)
            ->with('success', 'Regu berhasil ditambahkan.');
    }

    public function show(Request $request, int $id): Response
    {
        $team = SecurityTeam::query()
            ->with(['unit'])
            ->withCount(['activeMembers', 'members', 'schedulePeriods'])
            ->findOrFail($id);

        $this->authorizeScope($request, $team);

        $members = $team->members()
            ->with(['security.user.unit'])
            ->orderByDesc('joined_at')
            ->orderByDesc('id')
            ->get();

        $runningIds = $this->runningScheduleSecurityIds(
            $members->pluck('security_id')->unique()->values()->all()
        );

        return Inertia::render('Admin/SecurityTeam/Show', [
            'team' => $this->transform($team),
            'activeMembers' => $members->whereNull('left_at')->values()
                ->map(fn (SecurityTeamMember $member) => $this->memberItem($member, $runningIds))
                ->all(),
            'history' => $members
                ->map(fn (SecurityTeamMember $member) => $this->memberItem($member, $runningIds))
                ->all(),
            'securityOptions' => $this->securityOptions($team, $this->unitScope($request), $request->user()?->unit_id),
            'teamOptions' => $this->teamOptions($this->unitScope($request), (int) $team->id),
            'canAddMember' => $team->is_active,
            'canDelete' => true,
            'identityLocked' => $this->isReferenced($team),
        ]);
    }

    public function edit(Request $request, int $id): Response
    {
        $team = SecurityTeam::query()
            ->with(['unit'])
            ->withCount(['activeMembers', 'members', 'schedulePeriods'])
            ->findOrFail($id);

        $this->authorizeScope($request, $team);

        return Inertia::render('Admin/SecurityTeam/Edit', [
            'team' => $this->transform($team),
            'units' => $this->units($this->unitScope($request)),
            'identityLocked' => $this->isReferenced($team),
        ]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $team = SecurityTeam::findOrFail($id);
        $this->authorizeScope($request, $team);
        $scope = $this->unitScope($request);
        $this->normalizeInput($request);

        $validated = $this->validateTeam($request, $team, $scope);

        if (
            $this->isReferenced($team)
            && ((int) $validated['unit_id'] !== (int) $team->unit_id || $validated['name'] !== $team->name)
        ) {
            throw ValidationException::withMessages([
                'name' => 'Nama/kode dan unit regu tidak dapat diubah karena regu sudah memiliki riwayat anggota atau periode jadwal.',
            ]);
        }

        $old = $team->only(['name', 'code', 'unit_id', 'is_active', 'description']);
        $team->update($validated);

        app(ActivityLogService::class)->log([
            'action' => 'updated',
            'module' => 'Regu',
            'description' => 'Mengubah regu: '.$team->name,
            'subject' => $team,
            'unit_id' => $team->unit_id,
            'old_values' => $old,
            'new_values' => $team->only(['name', 'code', 'unit_id', 'is_active', 'description']),
        ]);

        return redirect()
            ->route('admin.security-team.show', $team->id)
            ->with('success', 'Regu berhasil diperbarui.');
    }

    public function toggle(Request $request, int $id): RedirectResponse
    {
        $team = SecurityTeam::findOrFail($id);
        $this->authorizeScope($request, $team);
        $team->update(['is_active' => ! $team->is_active]);

        $message = $team->is_active
            ? 'Regu berhasil diaktifkan.'
            : 'Regu berhasil dinonaktifkan. Regu nonaktif tidak dapat menerima anggota baru atau digunakan untuk periode jadwal baru.';

        return back()->with('success', $message);
    }

    /**
     * Permanently delete a team and its operational planning data.
     * Actual started/occurred attendance and patrol activities are preserved as detached historical snapshots.
     */
    public function destroy(Request $request, int $id): RedirectResponse
    {
        $team = SecurityTeam::query()->findOrFail($id);
        $this->authorizeScope($request, $team);

        $old = $team->only(['id', 'name', 'code', 'unit_id', 'is_active']);
        $unitId = $team->unit_id;
        $today = \App\Support\AttendanceClock::todayWib();

        try {
            DB::transaction(function () use ($team, $today) {
                $lockedTeam = SecurityTeam::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();

                $periodIds = SchedulePeriod::query()->where('security_team_id', $lockedTeam->id)->lockForUpdate()->pluck('id');
                $scheduleIds = Schedule::query()->whereIn('schedule_period_id', $periodIds)->lockForUpdate()->pluck('id');

                $attendanceQuery = \App\Models\AttendanceRecord::query()
                    ->where(function ($q) use ($periodIds, $scheduleIds, $lockedTeam) {
                        $q->whereIn('schedule_period_id', $periodIds)
                            ->orWhereIn('schedule_id', $scheduleIds)
                            ->orWhere('security_team_id', $lockedTeam->id);
                    });
                $historicalAttendanceIds = (clone $attendanceQuery)
                    ->where(function ($q) {
                        $q->whereNotNull('check_in_at')->orWhereNotNull('check_out_at')
                            ->orWhereNotNull('corrected_check_in_at')->orWhereNotNull('corrected_check_out_at')
                            ->orWhereNotNull('corrected_status')->orWhereNotNull('absent_marked_at')
                            ->orWhereNotNull('snapshot_locked_at')->orWhereHas('corrections');
                    })->lockForUpdate()->pluck('id');
                $planAttendanceIds = (clone $attendanceQuery)->whereNotIn('id', $historicalAttendanceIds)->lockForUpdate()->pluck('id');

                $patrolSessionQuery = \App\Models\PatrolSession::query()
                    ->where(function ($q) use ($periodIds, $lockedTeam) {
                        $q->whereIn('schedule_period_id', $periodIds)->orWhere('security_team_id', $lockedTeam->id);
                    });
                $historicalPatrolSessionIds = (clone $patrolSessionQuery)
                    ->where(function ($q) {
                        $q->whereNotNull('started_at')
                            ->orWhereIn('status', [\App\Models\PatrolSession::STATUS_ACTIVE, \App\Models\PatrolSession::STATUS_COMPLETED])
                            ->orWhereHas('scans');
                    })->lockForUpdate()->pluck('id');
                $planPatrolSessionIds = (clone $patrolSessionQuery)->whereNotIn('id', $historicalPatrolSessionIds)->lockForUpdate()->pluck('id');

                SchedulePeriod::query()->whereIn('id', $periodIds)->update([
                    'security_team_name' => DB::raw("COALESCE(security_team_name, " . DB::getPdo()->quote($lockedTeam->name) . ")"),
                    'security_team_code' => DB::raw("COALESCE(security_team_code, " . DB::getPdo()->quote((string) $lockedTeam->code) . ")"),
                ]);
                SecurityTeamMember::query()->where('security_team_id', $lockedTeam->id)->update([
                    'team_name' => DB::raw("COALESCE(team_name, " . DB::getPdo()->quote($lockedTeam->name) . ")"),
                    'team_code' => DB::raw("COALESCE(team_code, " . DB::getPdo()->quote((string) $lockedTeam->code) . ")"),
                ]);

                if ($historicalAttendanceIds->isNotEmpty()) {
                    \App\Models\AttendanceRecord::query()->whereIn('id', $historicalAttendanceIds)->update([
                        'schedule_period_id' => null, 'schedule_id' => null, 'security_team_id' => null,
                        'security_team_name' => DB::raw("COALESCE(security_team_name, " . DB::getPdo()->quote($lockedTeam->name) . ")"),
                    ]);
                }
                if ($historicalPatrolSessionIds->isNotEmpty()) {
                    \App\Models\PatrolSession::query()->whereIn('id', $historicalPatrolSessionIds)->update([
                        'schedule_period_id' => null, 'security_team_id' => null,
                        'team_name' => DB::raw("COALESCE(team_name, " . DB::getPdo()->quote($lockedTeam->name) . ")"),
                        'team_code' => DB::raw("COALESCE(team_code, " . DB::getPdo()->quote((string) $lockedTeam->code) . ")"),
                    ]);
                }
                if ($scheduleIds->isNotEmpty()) {
                    \App\Models\PatrolSessionMember::query()
                        ->whereIn('schedule_id', $scheduleIds)
                        ->whereIn('patrol_session_id', $historicalPatrolSessionIds)
                        ->update(['schedule_id' => null]);
                }
                if ($planAttendanceIds->isNotEmpty()) {
                    \App\Models\AttendanceCorrection::query()->whereIn('attendance_record_id', $planAttendanceIds)->delete();
                    \App\Models\AttendanceRecord::query()->whereIn('id', $planAttendanceIds)->delete();
                }
                if ($planPatrolSessionIds->isNotEmpty()) {
                    \App\Models\PatrolSessionMember::query()->whereIn('patrol_session_id', $planPatrolSessionIds)->delete();
                    \App\Models\PatrolSessionPoint::query()->whereIn('patrol_session_id', $planPatrolSessionIds)->delete();
                    \App\Models\PatrolSession::query()->whereIn('id', $planPatrolSessionIds)->delete();
                }

                \App\Models\AttendanceGenerationAnomaly::query()->where(function ($q) use ($periodIds, $scheduleIds) {
                    $q->whereIn('schedule_period_id', $periodIds)->orWhereIn('schedule_id', $scheduleIds);
                })->delete();
                Schedule::query()->whereIn('schedule_period_id', $periodIds)->delete();
                \App\Models\SchedulePeriodMember::query()->whereIn('schedule_period_id', $periodIds)->delete();
                SchedulePeriod::query()->whereIn('id', $periodIds)->delete();

                $activeMembers = SecurityTeamMember::query()->where('security_team_id', $lockedTeam->id)->whereNull('left_at')->lockForUpdate()->get();
                foreach ($activeMembers as $member) {
                    $leftAt = $today;
                    if ($member->joined_at && Carbon::parse($member->joined_at)->toDateString() > $leftAt) {
                        $leftAt = Carbon::parse($member->joined_at)->toDateString();
                    }
                    $member->forceFill(['left_at' => $leftAt, 'active_security_id' => null])->save();
                }
                SecurityTeamMember::query()->where('security_team_id', $lockedTeam->id)->delete();
                $lockedTeam->delete();
            });
        } catch (QueryException $e) {
            return back()->with('error', 'Regu tidak dapat dihapus.');
        }

        app(ActivityLogService::class)->log([
            'action' => 'deleted',
            'module' => 'Regu',
            'description' => 'Menghapus regu: '.($old['name'] ?? '-'),
            'subject_type' => SecurityTeam::class,
            'subject_id' => $old['id'] ?? $id,
            'unit_id' => $unitId,
            'old_values' => $old,
        ]);

        return redirect()->route('admin.security-team.index')
            ->with('success', 'Regu berhasil dihapus. Periode dan jadwal terkait dihapus, riwayat absensi/patroli aktual tetap dipertahankan.');
    }

    public function storeMember(Request $request, int $id): RedirectResponse
    {
        $team = SecurityTeam::query()->with(['unit'])->findOrFail($id);
        $this->authorizeScope($request, $team);

        $validated = $request->validate([
            'security_id' => ['nullable', 'integer', 'exists:securities,id'],
            'security_ids' => ['nullable', 'array'],
            'security_ids.*' => ['integer', 'exists:securities,id'],
            'joined_at' => ['required', 'date_format:Y-m-d'],
            'target_security_team_id' => ['nullable', 'integer', 'exists:security_teams,id'],
        ]);

        $securityIds = collect($validated['security_ids'] ?? [])
            ->merge(isset($validated['security_id']) ? [$validated['security_id']] : [])
            ->map(fn ($id) => (int) $id)->filter()->unique()->values();

        if ($securityIds->isEmpty()) {
            throw ValidationException::withMessages(['security_id' => 'Satpam wajib dipilih.']);
        }

        $target = $team;
        if (! empty($validated['target_security_team_id']) && (int) $validated['target_security_team_id'] !== (int) $team->id) {
            $target = SecurityTeam::query()->with(['unit'])->findOrFail((int) $validated['target_security_team_id']);
            $this->authorizeScope($request, $target);
        }

        if (! $target->is_active) {
            $errorKey = (int) $target->id === (int) $team->id ? 'security_id' : 'target_security_team_id';
            throw ValidationException::withMessages([$errorKey => 'Regu nonaktif sehingga tidak dapat menerima anggota baru.']);
        }

        $scope = $this->unitScope($request);
        $exactUnitId = $request->user()?->unit_id;

        DB::transaction(function () use ($target, $securityIds, $validated, $scope, $exactUnitId) {
            foreach ($securityIds as $securityId) {
                $security = Security::query()->with(['user.unit'])->findOrFail((int) $securityId);

                if ($security->user === null || $security->user->unit_id === null) {
                    throw ValidationException::withMessages(['security_id' => 'Satpam belum memiliki user atau unit yang valid.']);
                }
                if ($scope !== null && ! in_array((int) $security->user->unit_id, $scope, true)) {
                    throw ValidationException::withMessages(['security_id' => 'Satpam berada di luar unit yang dapat diakses.']);
                }
                if ($exactUnitId !== null && (int) $security->user->unit_id !== (int) $exactUnitId) {
                    throw ValidationException::withMessages(['security_id' => 'Satpam berada di luar unit yang dapat diakses.']);
                }
                if ((int) $security->user->unit_id !== (int) $target->unit_id) {
                    throw ValidationException::withMessages(['security_id' => 'Satpam harus berasal dari unit yang sama dengan regu.']);
                }

                $target->assignMember($security, $validated['joined_at']);
            }
        });

        $response = redirect()->route('admin.security-team.show', $team->id)->with('success', 'Anggota regu berhasil ditambahkan.');
        foreach ($securityIds as $securityId) {
            if ($this->hasRunningSchedule((int) $securityId)) {
                $response->with('warning', 'Satpam ini masih memiliki jadwal pada periode draft/aktif. Jadwal dan snapshot periode tidak diubah oleh perubahan keanggotaan.');
                break;
            }
        }
        return $response;
    }

    public function endMember(Request $request, int $id, int $memberId): RedirectResponse
    {
        $team = SecurityTeam::query()->findOrFail($id);
        $this->authorizeScope($request, $team);

        $validated = $request->validate(['left_at' => ['required', 'date_format:Y-m-d']]);

        $member = DB::transaction(function () use ($team, $memberId, $validated) {
            $member = SecurityTeamMember::query()->whereKey($memberId)->where('security_team_id', $team->id)->firstOrFail();
            Security::query()->whereKey($member->security_id)->lockForUpdate()->firstOrFail();
            $member = SecurityTeamMember::query()->whereKey($memberId)->where('security_team_id', $team->id)->lockForUpdate()->firstOrFail();

            if ($member->left_at !== null) {
                throw ValidationException::withMessages(['left_at' => 'Keanggotaan ini sudah berakhir.']);
            }
            $leftAt = Carbon::parse($validated['left_at'])->startOfDay();
            if ($leftAt->lt($member->joined_at)) {
                throw ValidationException::withMessages(['left_at' => 'Tanggal berakhir tidak boleh lebih awal dari tanggal bergabung.']);
            }
            $member->update(['left_at' => $leftAt->toDateString()]);
            return $member;
        });

        $response = redirect()->route('admin.security-team.show', $team->id)->with('success', 'Keanggotaan regu berhasil diakhiri.');
        if ($this->hasRunningSchedule((int) $member->security_id)) {
            $response->with('warning', 'Satpam ini masih memiliki jadwal pada periode draft/aktif. Jadwal dan snapshot periode tidak diubah oleh perubahan keanggotaan.');
        }
        return $response;
    }

    private function validateTeam(Request $request, ?SecurityTeam $team, ?array $scope): array
    {
        $unitId = (int) $request->input('unit_id');
        $name = trim((string) $request->input('name'));

        if ($team !== null && $this->isReferenced($team) && $name !== $team->name) {
            throw ValidationException::withMessages([
                'name' => 'Nama dan kode regu tidak dapat diubah karena regu sudah memiliki riwayat anggota atau periode jadwal.',
            ]);
        }

        $request->merge(['code' => SecurityTeam::codeForName($name)]);

        $validated = $request->validate([
            'unit_id' => ['required', 'integer', 'exists:units,id'],
            'name' => [
                'required', 'string', Rule::in(array_values(SecurityTeam::NAMES)),
                Rule::unique('security_teams', 'name')->where(fn ($query) => $query->where('unit_id', $unitId))->ignore($team?->id),
            ],
            'code' => [
                'required', 'string', Rule::in(array_keys(SecurityTeam::NAMES)),
                Rule::unique('security_teams', 'code')->where(fn ($query) => $query->where('unit_id', $unitId))->ignore($team?->id),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $unit = Unit::query()->findOrFail($unitId);
        if ($scope !== null && ! in_array((int) $unit->id, $scope, true)) {
            throw ValidationException::withMessages(['unit_id' => 'Unit berada di luar akses Anda.']);
        }

        $validated['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : ($team?->is_active ?? true);
        return $validated;
    }

    private function normalizeInput(Request $request): void
    {
        $description = trim((string) $request->input('description', ''));
        $request->merge([
            'name' => trim((string) $request->input('name')),
            'description' => $description === '' ? null : $description,
        ]);
    }

    private function isReferenced(SecurityTeam $team): bool
    {
        return $team->members()->exists() || $team->schedulePeriods()->exists();
    }

    private function hasRunningSchedule(int $securityId): bool
    {
        return Schedule::query()
            ->where('security_id', $securityId)
            ->whereHas('schedulePeriod', fn ($query) => $query->whereIn('status', [SchedulePeriod::STATUS_DRAFT, SchedulePeriod::STATUS_ACTIVE]))
            ->exists();
    }

    private function runningScheduleSecurityIds(array $securityIds): array
    {
        if ($securityIds === []) {
            return [];
        }
        return Schedule::query()
            ->whereIn('security_id', $securityIds)
            ->whereHas('schedulePeriod', fn ($query) => $query->whereIn('status', [SchedulePeriod::STATUS_DRAFT, SchedulePeriod::STATUS_ACTIVE]))
            ->distinct()->pluck('security_id')->map(fn ($id) => (int) $id)->all();
    }

    private function listItem(SecurityTeam $team): array
    {
        return [
            'id' => $team->id,
            'code' => $team->code,
            'name' => $team->name,
            'description' => $team->description,
            'is_active' => $team->is_active,
            'status' => $team->is_active ? 'Aktif' : 'Nonaktif',
            'unit_id' => $team->unit_id,
            'unit_name' => $team->unit?->unit_name ?? '-',
            'active_members_count' => (int) ($team->active_members_count ?? 0),
            'members_count' => (int) ($team->members_count ?? 0),
            'schedule_periods_count' => (int) ($team->schedule_periods_count ?? 0),
            'is_referenced' => ((int) ($team->members_count ?? 0) + (int) ($team->schedule_periods_count ?? 0)) > 0,
            'created_at' => $team->created_at?->format('d M Y, H:i'),
        ];
    }

    private function transform(SecurityTeam $team): array
    {
        return [
            'id' => $team->id,
            'code' => $team->code,
            'name' => $team->name,
            'description' => $team->description,
            'is_active' => $team->is_active,
            'status' => $team->is_active ? 'Aktif' : 'Nonaktif',
            'unit_id' => $team->unit_id,
            'unit_name' => $team->unit?->unit_name ?? '-',
            'active_members_count' => (int) ($team->active_members_count ?? 0),
            'members_count' => (int) ($team->members_count ?? 0),
            'schedule_periods_count' => (int) ($team->schedule_periods_count ?? 0),
            'is_referenced' => ((int) ($team->members_count ?? 0) + (int) ($team->schedule_periods_count ?? 0)) > 0,
            'created_at' => $team->created_at?->format('d M Y, H:i'),
            'updated_at' => $team->updated_at?->format('d M Y, H:i'),
        ];
    }

    private function memberItem(SecurityTeamMember $member, array $runningIds): array
    {
        return [
            'id' => $member->id,
            'security_id' => $member->security_id,
            'full_name' => $member->security?->full_name ?? '-',
            'registration_number' => $member->security?->registration_number,
            'unit_id' => $member->security?->user?->unit_id,
            'unit_name' => $member->security?->user?->unit?->unit_name ?? '-',
            'joined_at' => $member->joined_at?->toDateString(),
            'left_at' => $member->left_at?->toDateString(),
            'is_active' => $member->left_at === null,
            'has_running_schedule' => in_array((int) $member->security_id, $runningIds, true),
        ];
    }

    private function securityOptions(SecurityTeam $team, ?array $scope = null, ?int $exactUnitId = null): array
    {
        $unitIds = $team->unit_id !== null ? [(int) $team->unit_id] : [];
        if ($scope !== null) {
            $unitIds = array_values(array_intersect($unitIds, $scope));
        }
        if ($exactUnitId !== null) {
            $unitIds = array_values(array_intersect($unitIds, [$exactUnitId]));
        }
        if ($unitIds === []) {
            return [];
        }

        return Security::query()
            ->with(['user:id,unit_id', 'user.unit:id,unit_name', 'activeSecurityTeamMembership.securityTeam:id,name,code'])
            ->whereHas('user', fn ($query) => $query->whereIn('unit_id', $unitIds))
            ->orderBy('full_name')
            ->get(['id', 'user_id', 'full_name', 'registration_number'])
            ->map(fn (Security $security) => [
                'value' => $security->id,
                'label' => $security->full_name.($security->registration_number ? ' ('.$security->registration_number.')' : ''),
                'unit_id' => $security->user?->unit_id,
                'unit_name' => $security->user?->unit?->unit_name ?? '-',
                'active_team_id' => $security->activeSecurityTeamMembership?->security_team_id,
                'active_team_name' => $security->activeSecurityTeamMembership?->securityTeam?->name,
                'active_team_code' => $security->activeSecurityTeamMembership?->securityTeam?->code,
                'eligible' => true,
                'disabled_reason' => null,
            ])->toArray();
    }

    private function teamOptions(?array $scope, ?int $excludeId = null): array
    {
        return SecurityTeam::query()
            ->where('is_active', true)
            ->when($excludeId !== null, fn ($query) => $query->whereKeyNot($excludeId))
            ->when($scope !== null, fn ($query) => $query->whereIn('unit_id', $scope))
            ->with(['unit:id,unit_name'])
            ->orderBy('name')
            ->get(['id', 'unit_id', 'name', 'code'])
            ->map(fn (SecurityTeam $team) => [
                'value' => $team->id,
                'label' => $team->code.' - '.$team->name,
                'unit_id' => $team->unit_id,
                'unit_name' => $team->unit?->unit_name,
            ])->toArray();
    }

    private function units(?array $scope): array
    {
        return Unit::query()
            ->when($scope !== null, fn ($query) => $query->whereIn('id', $scope))
            ->orderBy('unit_name')
            ->get(['id', 'unit_name'])
            ->map(fn (Unit $unit) => ['value' => $unit->id, 'label' => $unit->unit_name])
            ->toArray();
    }

    private function unitScope(Request $request): ?array
    {
        $user = $request->user();
        if ($user === null) return [];
        if ($user->role === 'superadmin') return null;
        if (! in_array($user->role, ['security', 'admin'], true) || $user->unit_id === null) return [];

        return array_map('intval', $user->unit?->descendantIds() ?? [$user->unit_id]);
    }

    private function authorizeScope(Request $request, SecurityTeam $team): void
    {
        $scope = $this->unitScope($request);
        $unitId = $team->unit_id;
        if ($scope !== null && ($unitId === null || ! in_array((int) $unitId, $scope, true))) {
            abort(403);
        }
    }

    private function resolveFilterUnitId(Request $request, ?array $scope): ?int
    {
        if (! $request->query->has('unit_id')) {
            if ($scope === null) return null;
            $userUnitId = $request->user()?->unit_id;
            return $userUnitId !== null && in_array((int) $userUnitId, $scope, true) ? (int) $userUnitId : null;
        }

        $raw = trim((string) $request->query('unit_id', ''));
        if ($raw === '' || ! is_numeric($raw)) return null;
        $candidate = (int) $raw;
        if ($scope !== null && ! in_array($candidate, $scope, true)) return null;
        return $candidate;
    }
}
