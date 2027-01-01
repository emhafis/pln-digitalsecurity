<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceGenerationAnomaly;
use App\Models\AttendanceRecord;
use App\Models\PatrolScan;
use App\Models\PatrolScanPhoto;
use App\Models\PatrolSession;
use App\Models\PatrolSessionMember;
use App\Models\PatrolSessionPoint;
use App\Models\Schedule;
use App\Models\SchedulePattern;
use App\Models\SchedulePeriod;
use App\Models\SchedulePeriodMember;
use App\Models\Security;
use App\Models\SecurityPost;
use App\Models\SecurityTeam;
use App\Models\Shift;
use App\Models\Unit;
use App\Services\SchedulePreviewService;
use App\Support\AttendanceClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SchedulePeriodController extends Controller
{
    /**
     * Schedule period list.
     */
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));

        $sortColumns = [
            'name' => 'schedule_periods.name',
            'status' => 'schedule_periods.status',
            'start_date' => 'schedule_periods.start_date',
            'end_date' => 'schedule_periods.end_date',
            'dibuat' => 'schedule_periods.created_at',
        ];

        $sort = (string) $request->query('sort', 'start_date');
        if (! array_key_exists($sort, $sortColumns) && $sort !== 'unit') {
            $sort = 'start_date';
        }
        $dir = $request->query('dir', 'desc') === 'asc' ? 'asc' : 'desc';

        $status = (string) $request->query('status', '');
        if (! in_array($status, $this->statuses(), true)) {
            $status = '';
        }

        $startDate = $this->queryDate($request, 'start_date');
        $endDate = $this->queryDate($request, 'end_date');

        $query = SchedulePeriod::query()
            ->with(['unit', 'securityPost', 'securityTeam'])
            ->withCount(['members', 'schedules'])
            ->when($search !== '', function ($query) use ($search) {
                $query->where('schedule_periods.name', 'like', "%{$search}%");
            })
            ->when($status !== '', function ($query) use ($status) {
                $query->where('schedule_periods.status', $status);
            })
            ->when($startDate !== null, function ($query) use ($startDate) {
                $query->whereDate('schedule_periods.start_date', '>=', $startDate);
            })
            ->when($endDate !== null, function ($query) use ($endDate) {
                $query->whereDate('schedule_periods.end_date', '<=', $endDate);
            });

        $scope = $this->unitScope($request);
        if ($scope !== null) {
            $query->whereIn('schedule_periods.unit_id', $scope);
        }

        $filterUnitId = $this->resolveFilterUnitId($request, $scope);
        if ($filterUnitId !== null) {
            $query->where('schedule_periods.unit_id', $filterUnitId);
        }

        $filterPostId = $this->queryInt($request, 'security_post_id');
        if ($filterPostId !== null) {
            $query->where('schedule_periods.security_post_id', $filterPostId);
        }

        $filterTeamId = $this->queryInt($request, 'security_team_id');
        if ($filterTeamId !== null) {
            $query->where('schedule_periods.security_team_id', $filterTeamId);
        }

        if ($sort === 'unit') {
            $query->leftJoin('units', 'schedule_periods.unit_id', '=', 'units.id')
                ->orderBy('units.unit_name', $dir)
                ->select('schedule_periods.*');
        } else {
            $query->orderBy($sortColumns[$sort], $dir);
        }

        $paginator = $query->paginate(50);

        return Inertia::render('Admin/SchedulePeriod/Index', [
            'periods' => $paginator->getCollection()->map(fn (SchedulePeriod $period) => $this->listItem($period)),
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
            'status' => $status,
            'start_date' => $startDate ?? '',
            'end_date' => $endDate ?? '',
            'units' => $this->units($scope),
            'teams' => $this->teamOptions($scope),
            'unit_id' => $filterUnitId ?? '',
            'security_post_id' => $filterPostId ?? '',
            'security_team_id' => $filterTeamId ?? '',
        ]);
    }

    /**
     * Schedule period create form.
     */
    public function create(Request $request): Response
    {
        $scope = $this->unitScope($request);

        if ($scope !== null && $request->user()?->unit_id === null) {
            abort(403);
        }

        return Inertia::render('Admin/SchedulePeriod/Create', [
            ...$this->referenceProps($scope),
            'previousPeriods' => $this->previousPeriods($scope),
            'filters' => $this->formFilters($request, $scope),
        ]);
    }

    /**
     * Store a newly created schedule period with its member snapshot.
     */
    public function store(Request $request): RedirectResponse
    {
        $scope = $this->unitScope($request);

        if ($scope !== null && $request->user()?->unit_id === null) {
            abort(403);
        }

        $this->normalizeInput($request);
        $validated = $this->validatePeriod($request, $scope);

        $team = SecurityTeam::query()->findOrFail($validated['security_team_id']);

        if (! $team->is_active) {
            throw ValidationException::withMessages([
                'security_team_id' => 'Regu nonaktif tidak dapat digunakan untuk periode jadwal baru.',
            ]);
        }

        SecurityTeam::query()->whereKey($team->id)->lockForUpdate()->first();

        $this->assertNoPeriodForTeamMonth(
            (int) $team->id,
            $validated['start_date'],
            $validated['end_date']
        );

        $this->assertNoOverlap(
            (int) $team->id,
            $validated['start_date'],
            $validated['end_date']
        );

        $source = $this->copySource($request, $team, $scope);
        $members = $this->resolveMembers($request, $source, $team, (int) $validated['unit_id'], $validated['start_date']);

        $period = DB::transaction(function () use ($request, $validated, $members, $team) {
            $period = SchedulePeriod::create([
                ...Arr::except($validated, ['members', 'copy_from_period_id']),
                'status' => SchedulePeriod::STATUS_DRAFT,
                'method' => SchedulePeriod::METHOD_ROTATION,
                'security_team_name' => $team->name,
                'security_team_code' => $team->code,
                'created_by' => $request->user()->id,
            ]);

            foreach ($members as $member) {
                $period->members()->create($member);
            }

            return $period;
        });

        app(\App\Services\ActivityLogService::class)->log([
            'action' => 'created',
            'module' => 'Periode Jadwal',
            'description' => 'Membuat periode jadwal: '.$period->name,
            'subject' => $period,
            'unit_id' => $period->unit_id,
            'new_values' => [
                'name' => $period->name,
                'start_date' => $period->start_date?->toDateString(),
                'end_date' => $period->end_date?->toDateString(),
                'status' => $period->status,
                'security_post_id' => $period->security_post_id,
                'security_team_id' => $period->security_team_id,
                'members_count' => count($members),
            ],
        ]);

        $preview = app(SchedulePreviewService::class)->make(
            [$period],
            (int) $request->user()->id
        );

        return redirect()->route('admin.schedule-period.preview', $preview['token']);
    }

    /**
     * Form for creating multiple schedule periods for several teams on one post.
     */
    public function bulkCreate(Request $request): Response
    {
        $scope = $this->unitScope($request);

        if ($scope !== null && $request->user()?->unit_id === null) {
            abort(403);
        }

        $selectedUnitId = $this->resolveSelectedUnitId($request, $scope);
        $selectedStartDate = $this->queryDate($request, 'start_date') ?? $request->query('start_date', '');
        $rangeStart = $this->queryDate($request, 'start_date');
        if ($rangeStart === null) {
            $today = AttendanceClock::todayWib();
            $rangeStart = $today !== '' ? Carbon::parse($today)->startOfMonth()->toDateString() : now()->startOfMonth()->toDateString();
        }
        $rangeEnd = Carbon::parse($rangeStart)->endOfMonth()->toDateString();

        $units = $this->units($scope);
        $teams = [];
        $patterns = [];

        if ($selectedUnitId !== null) {
            $patterns = $this->patterns([$selectedUnitId]);
            $teams = array_values(array_filter(
                $this->teamOptions($scope, $rangeStart, $rangeEnd),
                fn ($team) => (int) $team['unit_id'] === $selectedUnitId
                    && (bool) $team['is_active'] === true
            ));
        }

        return Inertia::render('Admin/SchedulePeriod/BulkCreate', [
            'units' => $units,
            'teams' => $teams,
            'patterns' => $patterns,
            'today' => AttendanceClock::todayWib(),
            'filters' => [
                'unit_id' => $selectedUnitId ?? '',
                'start_date' => $selectedStartDate,
            ],
        ]);
    }

    /**
     * Create multiple schedule periods for several teams on one post.
     */
    public function bulkStore(Request $request): RedirectResponse
    {
        $scope = $this->unitScope($request);

        if ($scope !== null && $request->user()?->unit_id === null) {
            abort(403);
        }

        $this->normalizeInput($request);

        $validated = $request->validate([
            'unit_id' => array_merge($this->unitIdRules($scope), ['required']),
            // Legacy field (optional). Bulk creation is now by teams in a unit.
            'security_post_id' => [
                'nullable',
                'integer',
                Rule::exists('security_posts', 'id')->where(
                    fn ($query) => $query->where('unit_id', (int) $request->input('unit_id'))
                ),
            ],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'name' => ['required', 'string', 'max:255'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'status' => ['required', Rule::in($this->statuses())],
            'teams' => ['required', 'array', 'min:1'],
            'teams.*.security_team_id' => ['required', 'integer', 'distinct'],
            'teams.*.members' => ['sometimes', 'array'],
            'teams.*.members.*.security_id' => ['required', 'integer', 'exists:securities,id'],
            'teams.*.members.*.schedule_pattern_id' => ['nullable', 'integer', 'exists:schedule_patterns,id'],
            'teams.*.members.*.start_offset' => ['nullable', 'integer', 'min:0'],
            'teams.*.members.*.rotation_day' => ['nullable', 'integer', 'min:1'],
            'teams.*.members.*.sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $post = null;
        if (! empty($validated['security_post_id'])) {
            $post = SecurityPost::query()->findOrFail((int) $validated['security_post_id']);
            if ($scope !== null && ! in_array((int) $post->unit_id, $scope, true)) {
                abort(403);
            }
            if ((int) $post->unit_id !== (int) $validated['unit_id']) {
                throw ValidationException::withMessages([
                    'security_post_id' => 'Pos jaga harus berada pada unit yang sama dengan periode.',
                ]);
            }
        }

        $teamIds = collect($validated['teams'])
            ->pluck('security_team_id')
            ->map(fn ($id) => (int) $id)
            ->values();

        $teams = SecurityTeam::query()
            ->whereIn('id', $teamIds)
            ->get()
            ->keyBy('id');

        $preparedTeams = [];

        foreach ($validated['teams'] as $index => $teamData) {
            $teamId = (int) $teamData['security_team_id'];
            $team = $teams->get($teamId);

            if ($team === null) {
                throw ValidationException::withMessages([
                    "teams.{$index}.security_team_id" => 'Regu tidak ditemukan.',
                ]);
            }

            if ((int) $team->unit_id !== (int) $validated['unit_id']) {
                throw ValidationException::withMessages([
                    "teams.{$index}.security_team_id" => 'Regu harus berada pada unit yang sama dengan periode.',
                ]);
            }

            if (! $team->is_active) {
                throw ValidationException::withMessages([
                    "teams.{$index}.security_team_id" => 'Regu nonaktif tidak dapat digunakan untuk periode jadwal baru.',
                ]);
            }

            $rows = array_key_exists('members', $teamData) && is_array($teamData['members'])
                ? $teamData['members']
                : $this->activeTeamMemberRows($team, $validated['start_date']);

            foreach ($rows as $memberIndex => $row) {
                if (isset($row['rotation_day']) && $row['rotation_day'] !== null && $row['rotation_day'] !== '') {
                    $rotationDay = (int) $row['rotation_day'];

                    if ($rotationDay < 1) {
                        throw ValidationException::withMessages([
                            "teams.{$index}.members.{$memberIndex}.start_offset" => 'Hari Rotasi awal minimal 1.',
                        ]);
                    }

                    $rows[$memberIndex]['start_offset'] = $rotationDay - 1;
                } elseif (! array_key_exists('start_offset', $row) || $row['start_offset'] === null || $row['start_offset'] === '') {
                    $rows[$memberIndex]['start_offset'] = 0;
                } else {
                    $rows[$memberIndex]['start_offset'] = (int) $row['start_offset'];
                }
            }

            $members = $this->validateMemberRows(
                $rows,
                (int) $validated['unit_id'],
                $team
            );
            usort($members, fn ($a, $b) => ((int) ($a['sort_order'] ?? 0)) <=> ((int) ($b['sort_order'] ?? 0)));
            $members = array_values(array_map(function ($member, $index) {
                $member['sort_order'] = $index;
                return $member;
            }, $members, array_keys($members)));

            $preparedTeams[] = [
                'team' => $team,
                'members' => $members,
            ];
        }

        try {
            $periods = DB::transaction(function () use ($request, $validated, $preparedTeams, $post) {
                $created = [];

                foreach ($preparedTeams as $prepared) {
                    $team = $prepared['team'];

                    SecurityTeam::query()->whereKey($team->id)->lockForUpdate()->first();

                    $this->assertNoPeriodForTeamMonth(
                        (int) $team->id,
                        $validated['start_date'],
                        $validated['end_date']
                    );

                    $this->assertNoOverlap(
                        (int) $team->id,
                        $validated['start_date'],
                        $validated['end_date']
                    );

                    $period = SchedulePeriod::create([
                        'unit_id' => $validated['unit_id'],
                        'security_post_id' => $post?->id,
                        'security_team_id' => $team->id,
                        'security_team_name' => $team->name,
                        'security_team_code' => $team->code,
                        'name' => $validated['name'],
                        'start_date' => $validated['start_date'],
                        'end_date' => $validated['end_date'],
                        'status' => SchedulePeriod::STATUS_DRAFT,
                        'method' => SchedulePeriod::METHOD_ROTATION,
                        'created_by' => $request->user()->id,
                    ]);

                    foreach (array_values($prepared['members']) as $index => $member) {
                        $member['sort_order'] = $member['sort_order'] ?? $index;
                        $period->members()->create($member);
                    }

                    $created[] = $period;
                }

                return $created;
            });
        } catch (QueryException $exception) {
            return back()
                ->withInput()
                ->with('error', 'Tidak dapat membuat periode jadwal massal: '.$exception->getMessage());
        }

        $preview = app(SchedulePreviewService::class)->make(
            $periods,
            (int) $request->user()->id,
            'bulk'
        );

        return redirect()->route('admin.schedule-period.preview', $preview['token']);
    }

    /**
     * Editable preview page for freshly created draft periods.
     */
    public function previewPage(Request $request, string $token, SchedulePreviewService $previews): Response|RedirectResponse
    {
        $preview = $previews->get($token, (int) $request->user()->id);

        if ($preview === null) {
            return redirect()
                ->route('admin.schedule-period.index')
                ->with('error', 'Preview jadwal tidak ditemukan atau sudah kedaluwarsa. Silakan buat ulang periode.');
        }

        $this->authorizePreviewPeriods($preview, $request);
        $options = $previews->options($preview);

        return Inertia::render('Admin/SchedulePeriod/Preview', [
            'token' => $token,
            'preview' => $preview,
            'shiftOptions' => (object) $options['shifts'],
            'postOptions' => (object) $options['posts'],
        ]);
    }

    /**
     * Update a single preview row (shift and/or post) without touching schedules.
     */
    public function previewUpdateRow(Request $request, string $token, SchedulePreviewService $previews): JsonResponse
    {
        $preview = $previews->get($token, (int) $request->user()->id);

        abort_if($preview === null, 404, 'Preview jadwal tidak ditemukan atau sudah kedaluwarsa.');

        $this->authorizePreviewPeriods($preview, $request);

        $validated = $request->validate([
            'key' => ['required', 'string', 'max:160'],
            'shift_id' => ['required', 'integer'],
            'security_post_id' => ['nullable', 'integer'],
        ]);

        $row = $previews->updateRow($preview, $validated['key'], $validated);

        return response()->json(['row' => $row]);
    }

    /**
     * Persist the previewed schedules for all draft periods in one transaction.
     */
    public function previewConfirm(Request $request, string $token, SchedulePreviewService $previews): RedirectResponse
    {
        $preview = $previews->get($token, (int) $request->user()->id);

        if ($preview === null) {
            return redirect()
                ->route('admin.schedule-period.index')
                ->with('error', 'Preview jadwal tidak ditemukan atau sudah kedaluwarsa. Silakan buat ulang periode.');
        }

        $this->authorizePreviewPeriods($preview, $request);

        try {
            $result = $previews->confirm($preview, $request->user());
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'preview' => 'Sebagian jadwal gagal disimpan karena bentrok dengan jadwal lain yang baru dibuat. Muat ulang preview lalu coba lagi.',
            ]);
        }

        $periods = $preview['periods'] ?? [];

        $message = sprintf('%d jadwal berhasil dibuat.', (int) $result['created']);

        if ((int) $result['updated'] > 0) {
            $message .= sprintf(' %d jadwal sistem diperbarui.', (int) $result['updated']);
        }

        if ((int) $result['manual_preserved'] > 0) {
            $message .= sprintf(' %d penyesuaian manual dipertahankan.', (int) $result['manual_preserved']);
        }

        $message .= sprintf(' Absensi otomatis: %d dibuat, %d disinkronkan.', (int) ($result['attendance_created'] ?? 0), (int) ($result['attendance_synced'] ?? 0));

        if (count($periods) === 1) {
            return redirect()
                ->route('admin.schedule-period.show', (int) $periods[0]['id'])
                ->with('success', $message);
        }

        return redirect()
            ->route('admin.schedule-period.index')
            ->with('success', $message);
    }

    /**
     * Cancel a preview and remove untouched draft periods.
     */
    public function previewDiscard(Request $request, string $token, SchedulePreviewService $previews): RedirectResponse
    {
        $preview = $previews->get($token, (int) $request->user()->id);

        if ($preview === null) {
            return redirect()
                ->route('admin.schedule-period.index')
                ->with('error', 'Preview jadwal tidak ditemukan atau sudah kedaluwarsa.');
        }

        $this->authorizePreviewPeriods($preview, $request);
        $previews->discard($preview);

        return redirect()
            ->route('admin.schedule-period.index')
            ->with('success', 'Preview dibatalkan. Periode yang belum disimpan telah dihapus.');
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function authorizePreviewPeriods(array $preview, Request $request): void
    {
        $scope = $this->unitScope($request);

        if ($scope === null) {
            return;
        }

        foreach ($preview['periods'] ?? [] as $period) {
            if (! in_array((int) $period['unit_id'], $scope, true)) {
                abort(403);
            }
        }
    }

    /**
     * Schedule period detail.
     */
    public function show(Request $request, int $id): Response
    {
        $period = SchedulePeriod::query()
            ->with([
                'unit',
                'securityPost',
                'securityTeam',
                'members' => fn ($query) => $query->orderBy('sort_order')->orderBy('id'),
                'members.security',
                'members.schedulePattern',
            ])
            ->withCount('schedules')
            ->findOrFail($id);

        $this->authorizeScope($request, $period);

        $schedules = $period->schedules()
            ->with([
                'security:id,full_name,registration_number',
                'shift:id,name,code,start_time,end_time,end_day_offset',
                'securityPost:id,post_code,name',
                'updater:id,name',
            ])
            ->orderBy('date')
            ->orderBy('security_id')
            ->get()
            ->map(fn (Schedule $schedule) => [
                'id' => $schedule->id,
                'date' => $schedule->date->toDateString(),
                'date_label' => $schedule->date->format('d M Y'),
                'security_id' => $schedule->security_id,
                'full_name' => $schedule->security?->full_name ?? '-',
                'shift_id' => $schedule->shift_id,
                'shift_name' => $schedule->resolvedShiftName(),
                'shift_time' => $this->shiftTime($schedule),
                'security_post_id' => $schedule->security_post_id,
                'post_name' => $schedule->securityPost?->name ?? $period->securityPost?->name,
                'pattern_day_order' => $schedule->pattern_day_order,
                'source' => $schedule->source,
                'notes' => $schedule->notes,
                'updated_by_name' => $schedule->updater?->name,
                'updated_at' => AttendanceClock::formatWib($schedule->updated_at),
            ]);

        $shiftOptions = Shift::query()
            ->where('unit_id', $period->unit_id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'type', 'start_time', 'end_time', 'end_day_offset'])
            ->map(fn (Shift $shift) => [
                'value' => $shift->id,
                'label' => $shift->name.($this->shiftTime($shift) ? ' ('.$this->shiftTime($shift).')' : ''),
                'type' => $shift->type,
                'name' => $shift->name,
            ]);

        $postOptions = SecurityPost::query()
            ->where('unit_id', $period->unit_id)
            ->orderBy('name')
            ->get(['id', 'post_code', 'name'])
            ->map(fn (SecurityPost $post) => [
                'value' => $post->id,
                'label' => $post->name,
                'post_code' => $post->post_code,
            ]);

        return Inertia::render('Admin/SchedulePeriod/Show', [
            'period' => $this->transform($period),
            'schedules' => $schedules,
            'shiftOptions' => $shiftOptions,
            'postOptions' => $postOptions,
            'isLocked' => $period->status === SchedulePeriod::STATUS_COMPLETED,
            'isManual' => $period->isManual(),
        ]);
    }

    /**
     * Manually adjust the shift of one schedule row in this period.
     */
    public function updateSchedule(Request $request, int $id, int $scheduleId): RedirectResponse|JsonResponse
    {
        $period = SchedulePeriod::findOrFail($id);
        $this->authorizeScope($request, $period);

        if ($period->status === SchedulePeriod::STATUS_COMPLETED) {
            throw ValidationException::withMessages([
                'schedule' => 'Periode sudah selesai sehingga jadwal tidak dapat diubah.',
            ]);
        }

        $validated = $request->validate([
            'shift_id' => [
                'required',
                'integer',
                Rule::exists('shifts', 'id')
                    ->where('unit_id', $period->unit_id)
                    ->where('is_active', true),
            ],
            'security_post_id' => [
                'nullable',
                'integer',
                'bail',
                Rule::exists('security_posts', 'id'),
            ],
            'notes' => ['required', 'string', 'max:1000'],
        ], [
            'shift_id.exists' => 'Shift pengganti harus aktif dan berasal dari unit periode.',
            'security_post_id.exists' => 'Pos jaga yang dipilih tidak valid.',
            'notes.required' => 'Alasan perubahan wajib diisi.',
        ]);

        $logPayload = null;
        DB::transaction(function () use ($request, $period, $scheduleId, $validated, &$logPayload) {
            // Keep the lock order consistent with the generator: period row
            // first, then the schedule row.
            $lockedPeriod = SchedulePeriod::query()
                ->whereKey($period->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPeriod->status === SchedulePeriod::STATUS_COMPLETED) {
                throw ValidationException::withMessages([
                    'schedule' => 'Periode sudah selesai sehingga jadwal tidak dapat diubah.',
                ]);
            }

            $schedule = Schedule::query()
                ->with(['security:id,full_name', 'shift:id,name,type', 'securityPost:id,name'])
                ->where('schedule_period_id', $lockedPeriod->id)
                ->lockForUpdate()
                ->findOrFail($scheduleId);

            $isSnapshotMember = SchedulePeriodMember::query()
                ->whereKey($schedule->schedule_period_member_id)
                ->where('schedule_period_id', $lockedPeriod->id)
                ->where('security_id', $schedule->security_id)
                ->exists();

            if (! $isSnapshotMember) {
                throw ValidationException::withMessages([
                    'schedule' => 'Satpam pada jadwal ini bukan anggota snapshot periode.',
                ]);
            }

            $attendanceRecord = AttendanceRecord::query()
                ->where('schedule_id', $schedule->id)
                ->lockForUpdate()
                ->first();

            $hasAttendanceActivity = $attendanceRecord !== null
                && $attendanceRecord->hasRealAttendanceHistory();

            if ($hasAttendanceActivity) {
                throw ValidationException::withMessages([
                    'schedule' => 'Jadwal ini tidak dapat disesuaikan karena sudah memiliki riwayat absensi.',
                ]);
            }

            $isManualPeriod = ($lockedPeriod->method ?? SchedulePeriod::METHOD_ROTATION) === SchedulePeriod::METHOD_MANUAL;

            $newShift = Shift::query()->find((int) $validated['shift_id']);
            if ($newShift === null) {
                throw ValidationException::withMessages([
                    'shift_id' => 'Shift pengganti tidak ditemukan.',
                ]);
            }

            $newPostId = null;
            $postInput = $validated['security_post_id'] ?? null;

            if ($isManualPeriod) {
                if ($newShift->isDayOff()) {
                    if ($postInput !== null && $postInput !== '') {
                        throw ValidationException::withMessages([
                            'security_post_id' => 'Lepas Dinas tidak boleh memiliki pos jaga.',
                        ]);
                    }

                    $newPostId = null;
                } elseif ($postInput === null || $postInput === '') {
                    throw ValidationException::withMessages([
                        'security_post_id' => 'Pos jaga wajib dipilih untuk shift kerja.',
                    ]);
                } else {
                    $post = SecurityPost::query()->find((int) $postInput);

                    if ($post === null || (int) $post->unit_id !== (int) $lockedPeriod->unit_id) {
                        throw ValidationException::withMessages([
                            'security_post_id' => 'Pos jaga harus berasal dari unit periode.',
                        ]);
                    }

                    $newPostId = (int) $post->id;
                }
            }

            $shiftChanged = (int) $schedule->shift_id !== (int) $validated['shift_id'];
            $postChanged = $isManualPeriod
                && (int) ($schedule->security_post_id ?? 0) !== (int) ($newPostId ?? 0);

            if (! $shiftChanged && ! $postChanged) {
                throw ValidationException::withMessages([
                    'shift_id' => 'Shift atau pos jaga pengganti sama dengan data saat ini.',
                ]);
            }

            $oldShiftId = $schedule->shift_id;
            $oldShiftName = $schedule->resolvedShiftName();
            $oldPostId = $schedule->security_post_id;
            $oldPostName = $schedule->securityPost?->name;

            $updatePayload = [
                'shift_id' => (int) $validated['shift_id'],
                'source' => Schedule::SOURCE_ADJUSTMENT,
                'notes' => trim($validated['notes']),
                'updated_by' => $request->user()->id,
            ] + Schedule::snapshotFromShift($newShift);

            if ($isManualPeriod) {
                $updatePayload['security_post_id'] = $newPostId;
            }

            // ponytail: only shift/post/source/notes/updated_by change; date and security stay fixed,
            // so the (security_id, date) unique index cannot be violated here.
            $schedule->update($updatePayload);
            $schedule->refresh();

            if ($attendanceRecord !== null && ! $attendanceRecord->hasRealAttendanceHistory()) {
                app(\App\Services\AttendanceGenerator::class)->syncRecordForSchedule(
                    $schedule,
                    $lockedPeriod,
                    $request->user()
                );
            }

            app(\App\Services\PatrolSessionGenerator::class)->syncScheduleAfterAdjustment((int) $schedule->id);

            $logPayload = [
                'schedule_id' => $schedule->id,
                'date' => $schedule->date?->toDateString(),
                'security_name' => $schedule->security?->full_name,
                'old_shift_id' => $oldShiftId,
                'old_shift_name' => $oldShiftName,
                'old_post_id' => $oldPostId,
                'old_post_name' => $oldPostName,
                'new_shift_id' => (int) $validated['shift_id'],
                'new_post_id' => $newPostId,
                'notes' => trim($validated['notes']),
            ];
        });

        if ($logPayload !== null) {
            $newShiftName = Shift::query()->whereKey($logPayload['new_shift_id'])->value('name');
            $newPostName = $logPayload['new_post_id'] !== null
                ? SecurityPost::query()->whereKey($logPayload['new_post_id'])->value('name')
                : null;

            app(\App\Services\ActivityLogService::class)->log([
                'action' => 'updated',
                'module' => 'Periode Jadwal',
                'description' => 'Penyesuaian jadwal manual: '.($logPayload['security_name'] ?? 'Satpam').' '.$logPayload['date'],
                'subject_type' => Schedule::class,
                'subject_id' => $logPayload['schedule_id'],
                'unit_id' => $period->unit_id,
                'old_values' => [
                    'shift_id' => $logPayload['old_shift_id'],
                    'shift_name' => $logPayload['old_shift_name'],
                    'security_post_id' => $logPayload['old_post_id'],
                    'post_name' => $logPayload['old_post_name'],
                ],
                'new_values' => [
                    'shift_id' => $logPayload['new_shift_id'],
                    'shift_name' => $newShiftName,
                    'security_post_id' => $logPayload['new_post_id'],
                    'post_name' => $newPostName,
                    'notes' => $logPayload['notes'],
                    'source' => Schedule::SOURCE_ADJUSTMENT,
                ],
            ]);
        }

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => 'Jadwal berhasil disesuaikan secara manual.',
            ]);
        }

        return redirect()
            ->route('admin.schedule-period.show', $period->id)
            ->with('success', 'Jadwal berhasil disesuaikan secara manual.');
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

        return substr((string) $start, 0, 5).'-'.substr((string) $end, 0, 5).($offset ? ' (+1 hari)' : '');
    }

    /**
     * Schedule period edit form.
     */
    public function edit(Request $request, int $id): Response
    {
        $period = SchedulePeriod::query()
            ->with([
                'unit',
                'securityPost',
                'securityTeam',
                'members' => fn ($query) => $query->orderBy('sort_order')->orderBy('id'),
                'members.security',
                'members.schedulePattern',
            ])
            ->withCount('schedules')
            ->findOrFail($id);

        $this->authorizeScope($request, $period);

        $scope = $this->unitScope($request);

        return Inertia::render('Admin/SchedulePeriod/Edit', [
            'period' => $this->transform($period),
            ...$this->referenceProps($scope),
            'previousPeriods' => $this->previousPeriods($scope, (int) $period->id),
            'shifts' => $this->shiftOptions($scope),
            'posts' => $this->postOptions($scope),
            'schedules' => $this->periodScheduleRows($period),
        ]);
    }

    /**
     * Update schedule period status inline from list.
     */
    public function updateStatus(Request $request, int $id): RedirectResponse
    {
        $period = SchedulePeriod::findOrFail($id);
        $this->authorizeScope($request, $period);

        $allowedStatuses = $this->statuses();
        $validated = $request->validate([
            'status' => ['required', Rule::in($allowedStatuses)],
        ]);

        if ($validated['status'] === $period->status) {
            return back();
        }

        $period->update([
            'status' => $validated['status'],
        ]);

        return back()->with('success', 'Status periode jadwal berhasil diperbarui.');
    }

    /**
     * Update an existing schedule period.
     */
    public function update(Request $request, int $id): RedirectResponse
    {
        $period = SchedulePeriod::findOrFail($id);
        $this->authorizeScope($request, $period);

        $scope = $this->unitScope($request);

        $this->normalizeInput($request);
        $validated = $this->validatePeriod($request, $scope, (int) $period->id);

        $hasSchedules = $period->schedules()->exists();

        if ($hasSchedules) {
            $this->assertLockedFieldsUnchanged($period, $validated);
            $this->assertLockedMembersUnchanged($period, $request);

            $scheduleRows = $request->exists('schedules')
                ? $this->validateScheduleRows($period, (array) $request->input('schedules', []))
                : null;

            DB::transaction(function () use ($period, $validated, $scheduleRows, $request) {
                $period->update([
                    'name' => $validated['name'],
                    'status' => $validated['status'],
                ]);

                if ($scheduleRows !== null) {
                    $this->applyScheduleRows($period, $scheduleRows, (int) $request->user()->id);
                }
            });

            return redirect()
                ->route('admin.schedule-period.show', $period->id)
                ->with('success', 'Periode jadwal berhasil diperbarui.');
        }

        if ($period->security_team_id === null) {
            if ($request->exists('members') || ($request->input('copy_from_period_id') !== null && $request->input('copy_from_period_id') !== '')) {
                throw ValidationException::withMessages([
                    'copy_from_period_id' => 'Regu periode ini sudah dihapus; komposisi anggota tidak dapat diubah/disalin.',
                ]);
            }
            // Historical period whose team was deleted: keep team fields null and preserve snapshots.
            DB::transaction(function () use ($period, $validated) {
                $period->update([
                    'unit_id' => $validated['unit_id'],
                    'security_post_id' => $validated['security_post_id'],
                    'security_team_id' => null,
                    'security_team_name' => $period->security_team_name,
                    'security_team_code' => $period->security_team_code,
                    'name' => $validated['name'],
                    'start_date' => $validated['start_date'],
                    'end_date' => $validated['end_date'],
                    'status' => $validated['status'],
                ]);
            });

            return redirect()
                ->route('admin.schedule-period.show', $period->id)
                ->with('success', 'Periode jadwal berhasil diperbarui.');
        }

        $team = SecurityTeam::query()->findOrFail($validated['security_team_id']);

        if (
            (int) $team->id !== (int) $period->security_team_id
            && ! $team->is_active
        ) {
            throw ValidationException::withMessages([
                'security_team_id' => 'Regu nonaktif tidak dapat digunakan untuk periode jadwal baru.',
            ]);
        }

        SecurityTeam::query()->whereKey($team->id)->lockForUpdate()->first();

        $this->assertNoPeriodForTeamMonth(
            (int) $team->id,
            $validated['start_date'],
            $validated['end_date'],
            (int) $period->id
        );

        $this->assertNoOverlap(
            (int) $team->id,
            $validated['start_date'],
            $validated['end_date'],
            (int) $period->id
        );

        $source = $this->copySource($request, $team, $scope);
        $members = null;

        if ($request->exists('members') || $source !== null) {
            $members = $this->resolveMembers($request, $source, $team, (int) $validated['unit_id'], $validated['start_date']);
        }

        DB::transaction(function () use ($period, $validated, $members, $team) {
            $period->update([
                'unit_id' => $validated['unit_id'],
                'security_post_id' => $validated['security_post_id'],
                'security_team_id' => $validated['security_team_id'],
                'security_team_name' => $team->name,
                'security_team_code' => $team->code,
                'name' => $validated['name'],
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'],
                'status' => $validated['status'],
            ]);

            if ($members !== null) {
                $period->members()->delete();

                foreach ($members as $member) {
                    $period->members()->create($member);
                }
            }
        });

        return redirect()
            ->route('admin.schedule-period.show', $period->id)
            ->with('success', 'Periode jadwal berhasil diperbarui.');
    }

    /**
     * Summary of data that will be deleted with the period.
     */
    public function deleteSummary(Request $request, int $id): JsonResponse
    {
        $period = SchedulePeriod::query()
            ->with(['unit:id,unit_name', 'securityPost:id,name', 'securityTeam:id,name'])
            ->findOrFail($id);
        $this->authorizeScope($request, $period);

        $summary = $this->buildDeleteSummary($period);

        return response()->json($summary);
    }

    /**
     * Delete a schedule period and all period-scoped related data.
     */
    public function destroy(Request $request, int $id): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'string'],
        ], [
            'password.required' => 'Password akun wajib diisi untuk konfirmasi penghapusan.',
        ]);

        $user = $request->user();
        if ($user === null || ! Hash::check((string) $request->input('password'), (string) $user->password)) {
            throw ValidationException::withMessages([
                'password' => 'Password yang Anda masukkan tidak sesuai.',
            ]);
        }

        $period = SchedulePeriod::query()->with(['unit:id,unit_name', 'securityPost:id,name', 'securityTeam:id,name'])->findOrFail($id);
        $this->authorizeScope($request, $period);
        $this->assertPeriodDeletable($period);
        $summary = $this->buildDeleteSummary($period);

        $photoPaths = [];

        DB::transaction(function () use ($request, $id, &$photoPaths) {
            $period = SchedulePeriod::query()
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeScope($request, $period);
            $this->assertPeriodDeletable($period);

            $photoPaths = $this->collectPeriodPhotoPaths((int) $period->id);
            $this->deletePeriodData((int) $period->id);
            $period->delete();
        });

        app(\App\Services\ActivityLogService::class)->log([
            'action' => 'deleted',
            'module' => 'Periode Jadwal',
            'description' => 'Menghapus periode jadwal: '.$summary['period']['name'],
            'subject_type' => SchedulePeriod::class,
            'subject_id' => $id,
            'unit_id' => $period->unit_id,
            'old_values' => [
                'name' => $summary['period']['name'],
                'start_date' => $summary['period']['start_date'],
                'end_date' => $summary['period']['end_date'],
                'unit_name' => $summary['period']['unit_name'],
                'post_name' => $summary['period']['post_name'],
                'team_name' => $summary['period']['team_name'],
                'counts' => collect($summary['counts'])->mapWithKeys(fn ($c) => [$c['key'] => $c['count']])->all(),
            ],
        ]);

        $failedFiles = $this->cleanupPhotoPaths($photoPaths, $id, $request->user()?->id);

        $message = 'Periode jadwal berhasil dihapus beserta data terkait.';
        $redirect = $request->boolean('redirect_back')
            ? redirect()->back()->with('success', $message)
            : redirect()->route('admin.schedule-period.index')->with('success', $message);

        if ($failedFiles > 0) {
            $redirect->with('error', 'Data periode berhasil dihapus, tetapi '.$failedFiles.' file dokumentasi gagal dibersihkan. Silakan periksa log aplikasi.');
        }

        return $redirect;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDeleteSummary(SchedulePeriod $period): array
    {
        $periodId = (int) $period->id;
        $isLocked = $period->status === SchedulePeriod::STATUS_COMPLETED;

        $scheduleIds = Schedule::query()
            ->where('schedule_period_id', $periodId)
            ->pluck('id');

        $rotationCount = Schedule::query()
            ->where('schedule_period_id', $periodId)
            ->where('source', Schedule::SOURCE_SYSTEM_GENERATED)
            ->count();
        $manualCount = Schedule::query()
            ->where('schedule_period_id', $periodId)
            ->whereIn('source', [Schedule::SOURCE_ADJUSTMENT, Schedule::SOURCE_MANUAL])
            ->count();

        $memberCount = SchedulePeriodMember::query()
            ->where('schedule_period_id', $periodId)
            ->count();

        $attendanceRecordCount = AttendanceRecord::query()
            ->where('schedule_period_id', $periodId)
            ->count();
        $attendanceCorrectionCount = AttendanceCorrection::query()
            ->whereIn('attendance_record_id', function ($query) use ($periodId) {
                $query->select('id')
                    ->from('attendance_records')
                    ->where('schedule_period_id', $periodId);
            })
            ->count();
        $attendanceAnomalyCount = AttendanceGenerationAnomaly::query()
            ->where('schedule_period_id', $periodId)
            ->count();

        $sessionIds = PatrolSession::query()
            ->where('schedule_period_id', $periodId)
            ->pluck('id');
        $patrolSessionCount = $sessionIds->count();
        $patrolMemberCount = PatrolSessionMember::query()
            ->whereIn('patrol_session_id', $sessionIds)
            ->count();
        $patrolPointCount = PatrolSessionPoint::query()
            ->whereIn('patrol_session_id', $sessionIds)
            ->count();
        $patrolScanCount = PatrolScan::query()
            ->whereIn('patrol_session_id', $sessionIds)
            ->count();
        $patrolIncidentCount = PatrolScan::query()
            ->whereIn('patrol_session_id', $sessionIds)
            ->where('has_incident', true)
            ->count();
        $patrolPhotoCount = $this->countPeriodPhotoFiles($sessionIds);

        return [
            'period' => [
                'id' => $period->id,
                'name' => $period->name,
                'start_date' => $period->start_date?->format('Y-m-d'),
                'end_date' => $period->end_date?->format('Y-m-d'),
                'start_date_label' => $period->start_date?->format('d M Y'),
                'end_date_label' => $period->end_date?->format('d M Y'),
                'status' => $period->status,
                'status_label' => $this->statusLabel($period->status),
                'unit_name' => $period->unit?->unit_name ?? '-',
                'post_name' => $period->securityPost?->name ?? '-',
                'team_name' => $period->securityTeam?->name ?? $period->security_team_name ?? '-',
            ],
            'is_locked' => $isLocked,
            'can_delete' => ! $isLocked,
            'locked_reason' => $isLocked
                ? 'Periode tidak dapat dihapus karena sudah selesai atau dikunci.'
                : null,
            'counts' => [
                ['key' => 'period', 'label' => 'Periode jadwal', 'count' => 1],
                ['key' => 'schedules_rotation', 'label' => 'Jadwal rotation', 'count' => $rotationCount],
                ['key' => 'schedules_manual', 'label' => 'Jadwal manual', 'count' => $manualCount],
                ['key' => 'members', 'label' => 'Snapshot anggota regu', 'count' => $memberCount],
                ['key' => 'attendance_records', 'label' => 'Absensi', 'count' => $attendanceRecordCount],
                ['key' => 'attendance_corrections', 'label' => 'Koreksi absensi', 'count' => $attendanceCorrectionCount],
                ['key' => 'attendance_anomalies', 'label' => 'Anomali generate absensi', 'count' => $attendanceAnomalyCount],
                ['key' => 'patrol_sessions', 'label' => 'Sesi patroli', 'count' => $patrolSessionCount],
                ['key' => 'patrol_members', 'label' => 'Anggota sesi patroli', 'count' => $patrolMemberCount],
                ['key' => 'patrol_points', 'label' => 'Titik sesi patroli', 'count' => $patrolPointCount],
                ['key' => 'patrol_scans', 'label' => 'Scan patroli', 'count' => $patrolScanCount],
                ['key' => 'patrol_incidents', 'label' => 'Insiden patroli', 'count' => $patrolIncidentCount],
                ['key' => 'patrol_photos', 'label' => 'Dokumentasi foto patroli', 'count' => $patrolPhotoCount],
            ],
            'total_schedules' => $scheduleIds->count(),
            'has_activity' => $attendanceRecordCount > 0 || $patrolSessionCount > 0,
        ];
    }

    private function assertPeriodDeletable(SchedulePeriod $period): void
    {
        if ($period->status === SchedulePeriod::STATUS_COMPLETED) {
            throw ValidationException::withMessages([
                'period' => 'Periode tidak dapat dihapus karena sudah selesai atau dikunci.',
            ]);
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, int>  $sessionIds
     */
    private function countPeriodPhotoFiles($sessionIds): int
    {
        if ($sessionIds->isEmpty()) {
            return 0;
        }

        $paths = [];

        PatrolScanPhoto::query()
            ->whereIn('patrol_scan_id', function ($query) use ($sessionIds) {
                $query->select('id')
                    ->from('patrol_scans')
                    ->whereIn('patrol_session_id', $sessionIds);
            })
            ->pluck('photo_path')
            ->each(function ($path) use (&$paths) {
                $normalized = $this->normalizePhotoPath($path);
                if ($normalized !== null) {
                    $paths[$normalized] = true;
                }
            });

        PatrolScan::query()
            ->whereIn('patrol_session_id', $sessionIds)
            ->whereNotNull('incident_photo_path')
            ->pluck('incident_photo_path')
            ->each(function ($path) use (&$paths) {
                $normalized = $this->normalizePhotoPath($path);
                if ($normalized !== null) {
                    $paths[$normalized] = true;
                }
            });

        return count($paths);
    }

    /**
     * @return array<int, string>
     */
    private function collectPeriodPhotoPaths(int $periodId): array
    {
        $sessionIds = PatrolSession::query()
            ->where('schedule_period_id', $periodId)
            ->pluck('id');

        if ($sessionIds->isEmpty()) {
            return [];
        }

        $paths = [];

        PatrolScanPhoto::query()
            ->whereIn('patrol_scan_id', function ($query) use ($sessionIds) {
                $query->select('id')
                    ->from('patrol_scans')
                    ->whereIn('patrol_session_id', $sessionIds);
            })
            ->pluck('photo_path')
            ->each(function ($path) use (&$paths) {
                $normalized = $this->normalizePhotoPath($path);
                if ($normalized !== null) {
                    $paths[$normalized] = $normalized;
                }
            });

        PatrolScan::query()
            ->whereIn('patrol_session_id', $sessionIds)
            ->whereNotNull('incident_photo_path')
            ->pluck('incident_photo_path')
            ->each(function ($path) use (&$paths) {
                $normalized = $this->normalizePhotoPath($path);
                if ($normalized !== null) {
                    $paths[$normalized] = $normalized;
                }
            });

        return array_values($paths);
    }

    private function normalizePhotoPath(mixed $path): ?string
    {
        if (! is_string($path)) {
            return null;
        }

        $trimmed = trim($path);
        if ($trimmed === '') {
            return null;
        }

        $trimmed = str_replace('\\', '/', $trimmed);
        $trimmed = ltrim($trimmed, '/');

        if (str_starts_with($trimmed, 'storage/')) {
            $trimmed = substr($trimmed, strlen('storage/'));
        }

        if ($trimmed === '' || str_contains($trimmed, '..')) {
            return null;
        }

        return $trimmed;
    }

    private function deletePeriodData(int $periodId): void
    {
        AttendanceCorrection::query()
            ->whereIn('attendance_record_id', function ($query) use ($periodId) {
                $query->select('id')
                    ->from('attendance_records')
                    ->where('schedule_period_id', $periodId);
            })
            ->delete();

        AttendanceRecord::query()
            ->where('schedule_period_id', $periodId)
            ->delete();

        AttendanceGenerationAnomaly::query()
            ->where('schedule_period_id', $periodId)
            ->delete();

        $sessionIds = PatrolSession::query()
            ->where('schedule_period_id', $periodId)
            ->pluck('id');

        if ($sessionIds->isNotEmpty()) {
            PatrolScanPhoto::query()
                ->whereIn('patrol_scan_id', function ($query) use ($sessionIds) {
                    $query->select('id')
                        ->from('patrol_scans')
                        ->whereIn('patrol_session_id', $sessionIds);
                })
                ->delete();

            PatrolScan::query()
                ->whereIn('patrol_session_id', $sessionIds)
                ->delete();

            PatrolSessionPoint::query()
                ->whereIn('patrol_session_id', $sessionIds)
                ->delete();

            PatrolSessionMember::query()
                ->whereIn('patrol_session_id', $sessionIds)
                ->delete();

            PatrolSession::query()
                ->whereIn('id', $sessionIds)
                ->delete();
        }

        Schedule::query()
            ->where('schedule_period_id', $periodId)
            ->delete();

        SchedulePeriodMember::query()
            ->where('schedule_period_id', $periodId)
            ->delete();
    }

    /**
     * @param  array<int, string>  $paths
     */
    private function cleanupPhotoPaths(array $paths, int $periodId, ?int $userId): int
    {
        $failed = 0;

        foreach ($paths as $path) {
            try {
                if (Storage::disk('public')->exists($path)) {
                    Storage::disk('public')->delete($path);
                }
            } catch (\Throwable $exception) {
                $failed++;
                Log::warning('Failed to cleanup schedule period photo file.', [
                    'schedule_period_id' => $periodId,
                    'user_id' => $userId,
                    'path' => $path,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $failed;
    }

    /**
     * @param  array<int, int>|null  $scope
     * @return array<string, mixed>
     */
    private function referenceProps(?array $scope): array
    {
        return [
            'units' => $this->units($scope),
            'teams' => $this->teamOptions($scope),
            'patterns' => $this->patterns($scope),
            'securities' => $this->securities($scope),
            'today' => AttendanceClock::todayWib(),
        ];
    }

    /**
     * @param  array<int, int>|null  $scope
     * @return array<string, mixed>
     */
    private function formFilters(Request $request, ?array $scope): array
    {
        $unitId = $this->queryInt($request, 'unit_id');
        if ($unitId !== null && $scope !== null && ! in_array($unitId, $scope, true)) {
            $unitId = null;
        }

        $postId = $this->queryInt($request, 'security_post_id');
        $teamId = $this->queryInt($request, 'security_team_id');
        $startDate = $this->queryDate($request, 'start_date');

        if ($postId !== null) {
            $post = SecurityPost::query()->find($postId);
            $allowed = $post !== null && ($scope === null || in_array((int) $post->unit_id, $scope, true));
            if (! $allowed) {
                $postId = null;
            } else {
                $unitId = $unitId ?? (int) $post->unit_id;
            }
        }

        if ($teamId !== null) {
            $team = SecurityTeam::query()->find($teamId);
            $allowed = $team !== null
                && ($scope === null || in_array((int) $team->unit_id, $scope, true))
                && ($unitId === null || (int) $team->unit_id === $unitId);
            if (! $allowed) {
                $teamId = null;
            } else {
                $unitId = $unitId ?? (int) $team->unit_id;
            }
        }

        return [
            'unit_id' => $unitId ?? '',
            'security_team_id' => $teamId ?? '',
            'start_date' => $startDate ?? '',
        ];
    }

    /**
     * Validate the base period fields.
     *
     * @param  array<int, int>|null  $scope
     * @return array<string, mixed>
     */
    private function validatePeriod(Request $request, ?array $scope, ?int $ignoreId = null): array
    {
        $teamRule = ['required', 'integer', Rule::exists('security_teams', 'id')->where(
            fn ($query) => $query->where('unit_id', (int) $request->input('unit_id'))
        )];
        if ($ignoreId !== null) {
            $existing = SchedulePeriod::query()->find($ignoreId);
            if ($existing && $existing->security_team_id === null) {
                $teamRule = ['nullable', 'prohibited']; // historical period: team was permanently deleted
            }
        }

        $allowedStatuses = $this->statuses();
        if ($ignoreId !== null) {
            $existingStatus = SchedulePeriod::query()->whereKey($ignoreId)->value('status');
            if ($existingStatus === SchedulePeriod::STATUS_DRAFT) {
                $allowedStatuses[] = SchedulePeriod::STATUS_DRAFT;
            }
        }

        $validated = $request->validate([
            'unit_id' => array_merge($this->unitIdRules($scope), ['required']),
            // Legacy field: no longer required for new periods. Pos jaga harian comes from schedule pattern details.
            'security_post_id' => [
                'nullable',
                'integer',
                Rule::exists('security_posts', 'id')->where(
                    fn ($query) => $query->where('unit_id', (int) $request->input('unit_id'))
                ),
            ],
            'security_team_id' => $teamRule,
            'month' => ['nullable', 'integer', 'between:1,12'],
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'name' => ['required', 'string', 'max:255'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'status' => ['required', Rule::in($allowedStatuses)],
            'copy_from_period_id' => ['nullable', 'integer', 'exists:schedule_periods,id'],
            'members' => ['sometimes', 'array'],
            'members.*.security_id' => ['required', 'integer', 'distinct', 'exists:securities,id'],
            'members.*.schedule_pattern_id' => ['nullable', 'integer', 'exists:schedule_patterns,id'],
            'members.*.start_offset' => ['nullable', 'integer', 'min:0'],
        ]);

        // Preserve legacy post on edits when form no longer submits it.
        if ($ignoreId !== null && ! $request->has('security_post_id')) {
            $existing = $existing ?? SchedulePeriod::query()->find($ignoreId);
            $validated['security_post_id'] = $existing?->security_post_id;
        } else {
            $validated['security_post_id'] = $validated['security_post_id'] ?? null;
        }
        return $validated;
    }

    /**
     * @return array<int, string>
     */
    private function statuses(): array
    {
        return [
            SchedulePeriod::STATUS_ACTIVE,
            SchedulePeriod::STATUS_COMPLETED,
        ];
    }

    private function copySource(Request $request, SecurityTeam $team, ?array $scope): ?SchedulePeriod
    {
        $raw = $request->input('copy_from_period_id');

        if ($raw === null || $raw === '') {
            return null;
        }

        $source = SchedulePeriod::query()
            ->with(['members.security', 'members.schedulePattern'])
            ->find((int) $raw);

        if ($source === null) {
            throw ValidationException::withMessages([
                'copy_from_period_id' => 'Periode sumber tidak ditemukan.',
            ]);
        }

        if ($scope !== null && ! in_array((int) $source->unit_id, $scope, true)) {
            throw ValidationException::withMessages([
                'copy_from_period_id' => 'Periode sumber berada di luar unit yang dapat diakses.',
            ]);
        }

        if ((int) $source->security_team_id !== (int) $team->id) {
            throw ValidationException::withMessages([
                'copy_from_period_id' => 'Snapshot hanya dapat disalin dari periode dengan regu yang sama.',
            ]);
        }

        return $source;
    }

    /**
     * Resolve the final snapshot rows for store/update.
     *
     * @return array<int, array{security_id: int, schedule_pattern_id: int|null, start_offset: int}>
     */
    private function resolveMembers(
        Request $request,
        ?SchedulePeriod $source,
        SecurityTeam $team,
        int $unitId,
        string $startDate
    ): array {
        if ($request->exists('members')) {
            $members = $this->validateMemberRows(
                (array) $request->input('members', []),
                $unitId,
                $team
            );
            usort($members, fn ($a, $b) => ((int) ($a['sort_order'] ?? 0)) <=> ((int) ($b['sort_order'] ?? 0)));
            return array_values(array_map(function ($member, $index) {
                $member['sort_order'] = $index;
                return $member;
            }, $members, array_keys($members)));
        }

        if ($source !== null) {
            $rows = $source->members->map(fn ($member, $index) => [
                'security_id' => $member->security_id,
                'schedule_pattern_id' => $member->schedule_pattern_id,
                'start_offset' => $member->start_offset,
                'sort_order' => $member->sort_order ?? $index,
            ])->all();

            return $this->validateMemberRows($rows, $unitId, $team);
        }

        return $this->activeTeamMemberRows($team, $startDate);
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return array<int, array{security_id: int, schedule_pattern_id: int|null, start_offset: int}>
     */
    private function validateMemberRows(array $rows, int $unitId, SecurityTeam $team): array
    {
        $team->loadMissing('unit');

        $securityIds = collect($rows)
            ->pluck('security_id')
            ->filter(fn ($value) => $value !== null && $value !== '')
            ->map(fn ($value) => (int) $value)
            ->unique()
            ->values();

        $patternIds = collect($rows)
            ->pluck('schedule_pattern_id')
            ->filter(fn ($value) => $value !== null && $value !== '')
            ->map(fn ($value) => (int) $value)
            ->unique()
            ->values();

        $securities = Security::query()
            ->with('user:id,unit_id')
            ->whereIn('id', $securityIds)
            ->get()
            ->keyBy('id');

        $patterns = SchedulePattern::query()
            ->whereIn('id', $patternIds)
            ->get()
            ->keyBy('id');

        $result = [];
        $seen = [];

        foreach (array_values($rows) as $index => $row) {
            $securityId = (int) ($row['security_id'] ?? 0);
            $patternId = $row['schedule_pattern_id'] ?? null;
            $patternId = $patternId === null || $patternId === '' ? null : (int) $patternId;
            $startOffset = (int) ($row['start_offset'] ?? 0);

            if ($securityId < 1 || ! $securities->has($securityId)) {
                throw ValidationException::withMessages([
                    "members.{$index}.security_id" => 'Satpam tidak ditemukan.',
                ]);
            }

            if (isset($seen[$securityId])) {
                throw ValidationException::withMessages([
                    "members.{$index}.security_id" => 'Satpam tidak boleh dipilih lebih dari sekali.',
                ]);
            }
            $seen[$securityId] = true;

            if (! $team->acceptsSecurity($securities->get($securityId))) {
                throw ValidationException::withMessages([
                    "members.{$index}.security_id" => 'Satpam harus berada dalam unit pos jaga regu.',
                ]);
            }

            $exactUnitId = null;
            $authUser = auth()->user();
            if ($authUser !== null && $authUser->role !== 'superadmin' && $authUser->unit_id !== null) {
                $exactUnitId = (int) $authUser->unit_id;
            }

            if ($exactUnitId !== null && (int) ($securities->get($securityId)->user?->unit_id ?? 0) !== $exactUnitId) {
                throw ValidationException::withMessages([
                    "members.{$index}.security_id" => 'Satpam berada di luar unit yang dapat diakses.',
                ]);
            }

            if ($patternId !== null) {
                $pattern = $patterns->get($patternId);

                if ($pattern === null) {
                    throw ValidationException::withMessages([
                        "members.{$index}.schedule_pattern_id" => 'Pola rotasi tidak ditemukan.',
                    ]);
                }

                if ((int) $pattern->unit_id !== $unitId) {
                    throw ValidationException::withMessages([
                        "members.{$index}.schedule_pattern_id" => 'Pola rotasi harus berada pada unit yang sama dengan periode.',
                    ]);
                }

                if (! $pattern->is_active) {
                    throw ValidationException::withMessages([
                        "members.{$index}.schedule_pattern_id" => 'Pola rotasi nonaktif tidak dapat digunakan untuk periode baru.',
                    ]);
                }

                if ($startOffset < 0 || $startOffset >= (int) $pattern->cycle_length) {
                    throw ValidationException::withMessages([
                        "members.{$index}.start_offset" => 'Posisi awal rotasi harus berada di antara 0 dan jumlah hari siklus - 1.',
                    ]);
                }
            } elseif ($startOffset !== 0) {
                throw ValidationException::withMessages([
                    "members.{$index}.start_offset" => 'Posisi awal rotasi hanya dapat diisi jika pola rotasi dipilih.',
                ]);
            }

            $result[] = [
                'security_id' => $securityId,
                'schedule_pattern_id' => $patternId,
                'start_offset' => $startOffset,
                'sort_order' => (int) ($row['sort_order'] ?? $index),
            ];
        }

        return $result;
    }

    /**
     * Snapshot rows for team members who are active on the period start date.
     *
     * @return array<int, array{security_id: int, schedule_pattern_id: int|null, start_offset: int}>
     */
    private function activeTeamMemberRows(SecurityTeam $team, string $startDate): array
    {
        $team->loadMissing('unit');

        return $team->members()
            ->with(['security:id,user_id,full_name,registration_number', 'security.user:id,unit_id'])
            ->whereDate('joined_at', '<=', $startDate)
            ->where(function ($query) use ($startDate) {
                $query->whereNull('left_at')
                    ->orWhereDate('left_at', '>=', $startDate);
            })
            ->get()
            ->filter(fn ($member) => $member->security !== null && $team->acceptsSecurity($member->security))
            ->sortBy(fn ($member) => $member->security->full_name)
            ->values()
            ->map(fn ($member, $index) => [
                'security_id' => (int) $member->security_id,
                'schedule_pattern_id' => null,
                'start_offset' => 0,
                'sort_order' => $index,
            ])
            ->all();
    }

    private function assertNoPeriodForTeamMonth(
        int $teamId,
        string $startDate,
        string $endDate,
        ?int $ignoreId = null
    ): void {
        if (SchedulePeriod::hasPeriodInMonthRange($teamId, $startDate, $endDate, $ignoreId)) {
            throw ValidationException::withMessages([
                'start_date' => 'Regu ini sudah memiliki periode jadwal pada salah satu bulan dalam rentang tanggal tersebut.',
            ]);
        }
    }

    private function assertNoOverlap(
        int $teamId,
        string $startDate,
        string $endDate,
        ?int $ignoreId = null
    ): void {
        $exists = SchedulePeriod::query()
            ->where('security_team_id', $teamId)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->overlapping($startDate, $endDate)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'start_date' => 'Periode jadwal untuk regu ini sudah ada pada rentang tanggal tersebut.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertLockedFieldsUnchanged(SchedulePeriod $period, array $validated): void
    {
        $locked = [
            'unit_id' => [(int) $validated['unit_id'], (int) $period->unit_id],
            'security_post_id' => [(int) $validated['security_post_id'], (int) $period->security_post_id],
            'security_team_id' => [(int) ($validated['security_team_id'] ?? 0), (int) ($period->security_team_id ?? 0)],
            'start_date' => [$validated['start_date'], $period->start_date->toDateString()],
            'end_date' => [$validated['end_date'], $period->end_date->toDateString()],
        ];

        $messages = [
            'unit_id' => 'Unit periode tidak dapat diubah karena periode sudah memiliki jadwal.',
            'security_post_id' => 'Pos jaga tidak dapat diubah karena periode sudah memiliki jadwal.',
            'security_team_id' => 'Regu tidak dapat diubah karena periode sudah memiliki jadwal.',
            'start_date' => 'Tanggal mulai tidak dapat diubah karena periode sudah memiliki jadwal.',
            'end_date' => 'Tanggal selesai tidak dapat diubah karena periode sudah memiliki jadwal.',
        ];

        foreach ($locked as $field => [$submitted, $current]) {
            if ((string) $submitted !== (string) $current) {
                throw ValidationException::withMessages([$field => $messages[$field]]);
            }
        }
    }

    private function assertLockedMembersUnchanged(SchedulePeriod $period, Request $request): void
    {
        if (! $request->exists('members')) {
            return;
        }

        $submitted = $this->memberSignature((array) $request->input('members', []));
        $current = $this->memberSignature(
            $period->members()
                ->get(['security_id', 'schedule_pattern_id', 'start_offset'])
                ->map(fn ($member) => [
                    'security_id' => $member->security_id,
                    'schedule_pattern_id' => $member->schedule_pattern_id,
                    'start_offset' => $member->start_offset,
                ])
                ->all()
        );

        if ($submitted !== $current) {
            throw ValidationException::withMessages([
                'members' => 'Anggota periode tidak dapat diubah karena periode sudah memiliki jadwal.',
            ]);
        }
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return array<int, array{security_id: int, schedule_pattern_id: int|null, start_offset: int}>
     */
    private function memberSignature(array $rows): array
    {
        $signature = [];

        foreach ($rows as $row) {
            $patternId = $row['schedule_pattern_id'] ?? null;

            $signature[] = [
                'security_id' => (int) ($row['security_id'] ?? 0),
                'schedule_pattern_id' => $patternId === null || $patternId === '' ? null : (int) $patternId,
                'start_offset' => (int) ($row['start_offset'] ?? 0),
            ];
        }

        usort($signature, fn ($a, $b) => $a['security_id'] <=> $b['security_id']);

        return $signature;
    }

    /**
     * Validate the matrix payload submitted by the manual edit form.
     *
     * @param  array<int, mixed>  $rows
     * @return array<int, array{security_id: int, date: string, shift_id: int, security_post_id: int|null, schedule_period_member_id: int}>
     */
    private function validateScheduleRows(SchedulePeriod $period, array $rows): array
    {
        if ($period->status === SchedulePeriod::STATUS_COMPLETED) {
            throw ValidationException::withMessages([
                'schedules' => 'Periode sudah selesai sehingga jadwal tidak dapat diubah.',
            ]);
        }

        $startDate = $period->start_date->toDateString();
        $endDate = $period->end_date->toDateString();

        $members = $period->members()->get(['id', 'security_id']);
        $memberIds = $members->pluck('security_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $memberIdBySecurity = $members->mapWithKeys(
            fn (SchedulePeriodMember $member) => [(int) $member->security_id => (int) $member->id]
        );

        $shifts = Shift::query()
            ->where('unit_id', $period->unit_id)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        $posts = SecurityPost::query()
            ->where('unit_id', $period->unit_id)
            ->get()
            ->keyBy('id');

        $daysCount = (int) Carbon::parse($startDate)->startOfDay()
            ->diffInDays(Carbon::parse($endDate)->startOfDay()) + 1;

        $prepared = [];
        $seen = [];

        foreach (array_values($rows) as $row) {
            $securityId = (int) ($row['security_id'] ?? 0);
            $rawDate = trim((string) ($row['date'] ?? ''));

            if (! $memberIds->contains($securityId)) {
                throw ValidationException::withMessages([
                    'schedules' => 'Satpam bukan anggota aktif regu pada periode ini.',
                ]);
            }

            try {
                $date = Carbon::createFromFormat('Y-m-d', $rawDate)->startOfDay();
            } catch (\Throwable) {
                throw ValidationException::withMessages([
                    'schedules' => 'Tanggal jadwal tidak valid.',
                ]);
            }

            $dateString = $date->toDateString();

            if ($dateString < $startDate || $dateString > $endDate) {
                throw ValidationException::withMessages([
                    'schedules' => 'Tanggal jadwal harus berada di dalam rentang periode.',
                ]);
            }

            $key = $securityId.'|'.$dateString;

            if (isset($seen[$key])) {
                throw ValidationException::withMessages([
                    'schedules' => 'Terdapat jadwal ganda untuk satpam dan tanggal yang sama.',
                ]);
            }

            $seen[$key] = true;

            $shiftId = (int) ($row['shift_id'] ?? 0);
            $shift = $shifts->get($shiftId);

            if ($shift === null) {
                throw ValidationException::withMessages([
                    'schedules' => 'Shift tidak aktif atau bukan milik unit periode.',
                ]);
            }

            $postId = $row['security_post_id'] ?? null;
            $postId = $postId === null || $postId === '' ? null : (int) $postId;

            if ($shift->isDayOff()) {
                if ($postId !== null) {
                    throw ValidationException::withMessages([
                        'schedules' => 'Shift Lepas Dinas tidak boleh memiliki pos jaga.',
                    ]);
                }

                $postId = null;
            } elseif ($postId === null || ! $posts->has($postId)) {
                throw ValidationException::withMessages([
                    'schedules' => 'Pos jaga wajib dipilih untuk shift kerja dan harus berasal dari unit periode.',
                ]);
            }

            $prepared[] = [
                'security_id' => $securityId,
                'date' => $dateString,
                'shift_id' => $shiftId,
                'security_post_id' => $postId,
                'schedule_period_member_id' => $memberIdBySecurity[$securityId],
            ];
        }

        $expectedCount = $memberIds->count() * $daysCount;

        if (count($prepared) !== $expectedCount) {
            throw ValidationException::withMessages([
                'schedules' => sprintf(
                    'Jadwal belum lengkap. Diperlukan %d jadwal (anggota x hari), tetapi hanya %d yang dikirim.',
                    $expectedCount,
                    count($prepared)
                ),
            ]);
        }

        return $prepared;
    }

    /**
     * Apply validated matrix rows in place: only changed rows are updated and
     * missing rows are inserted. Nothing is ever deleted.
     *
     * @param  array<int, array{security_id: int, date: string, shift_id: int, security_post_id: int|null, schedule_period_member_id: int}>  $rows
     */
    private function applyScheduleRows(SchedulePeriod $period, array $rows, int $actorId): void
    {
        $existing = Schedule::query()
            ->where('schedule_period_id', $period->id)
            ->get(['id', 'security_id', 'date', 'shift_id', 'security_post_id'])
            ->keyBy(fn (Schedule $schedule) => $schedule->security_id.'|'.$schedule->date->toDateString());

        $updates = [];
        $creates = [];

        foreach ($rows as $row) {
            $current = $existing->get($row['security_id'].'|'.$row['date']);

            if ($current === null) {
                $creates[] = $row;

                continue;
            }

            $shiftChanged = (int) $current->shift_id !== $row['shift_id'];
            $postChanged = (int) ($current->security_post_id ?? 0) !== (int) ($row['security_post_id'] ?? 0);

            if ($shiftChanged || $postChanged) {
                $updates[] = ['schedule' => $current, 'row' => $row];
            }
        }

        if ($updates !== []) {
            $scheduleIds = array_map(fn (array $item) => (int) $item['schedule']->id, $updates);

            $attendanceRecords = AttendanceRecord::query()
                ->whereIn('schedule_id', $scheduleIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('schedule_id');

            $hasAttendance = $attendanceRecords->contains(
                fn (AttendanceRecord $record) => $record->hasRealAttendanceHistory()
            );

            if ($hasAttendance) {
                throw ValidationException::withMessages([
                    'schedules' => 'Terdapat jadwal yang sudah memiliki riwayat absensi sehingga tidak dapat diubah.',
                ]);
            }
        }

        $patrolGenerator = app(\App\Services\PatrolSessionGenerator::class);

        foreach ($updates as $item) {
            $item['schedule']->update([
                'shift_id' => $item['row']['shift_id'],
                'security_post_id' => $item['row']['security_post_id'],
                'source' => Schedule::SOURCE_ADJUSTMENT,
                'updated_by' => $actorId,
            ]);
            $item['schedule']->refresh();
            $patrolGenerator->syncScheduleAfterAdjustment((int) $item['schedule']->id);
        }

        foreach ($creates as $row) {
            $schedule = Schedule::create([
                'schedule_period_id' => $period->id,
                'schedule_period_member_id' => $row['schedule_period_member_id'],
                'security_id' => $row['security_id'],
                'shift_id' => $row['shift_id'],
                'security_post_id' => $row['security_post_id'],
                'schedule_pattern_id' => null,
                'pattern_day_order' => null,
                'date' => $row['date'],
                'source' => Schedule::SOURCE_MANUAL,
                'notes' => null,
                'created_by' => $actorId,
                'updated_by' => null,
            ]);

            $patrolGenerator->syncScheduleAfterAdjustment((int) $schedule->id);
        }

        if ($updates !== [] || $creates !== []) {
            $lockedPeriod = SchedulePeriod::query()->whereKey($period->id)->lockForUpdate()->firstOrFail();
            $readiness = app(\App\Services\AttendanceReadinessChecker::class)->checkPeriod($lockedPeriod);
            if (! ($readiness['ready'] ?? false)) {
                $messages = collect($readiness['issues'] ?? [])->pluck('message')->filter()->unique()->values()->all();
                $summary = $messages !== [] ? implode(' ', array_slice($messages, 0, 5)) : 'Data jadwal belum siap untuk dibuatkan absensi.';
                throw ValidationException::withMessages([
                    'schedules' => 'Jadwal tidak dapat disimpan karena data belum siap untuk absensi otomatis. '.$summary,
                ]);
            }

            $actor = User::query()->find($actorId);
            $generated = app(\App\Services\AttendanceGenerator::class)->generateForLockedPeriod($lockedPeriod, $actor);
            if (! ($generated['ready'] ?? false)) {
                $messages = collect($generated['errors'] ?? [])->filter()->unique()->values()->all();
                $summary = $messages !== [] ? implode(' ', $messages) : 'Terjadi masalah saat membuat absensi otomatis.';
                throw ValidationException::withMessages([
                    'schedules' => 'Jadwal tidak dapat disimpan karena absensi otomatis gagal dibuat. '.$summary,
                ]);
            }
        }
    }

    private function normalizeInput(Request $request): void
    {
        $month = $request->input('month');
        $year = $request->input('year');

        if ($month !== null && $month !== '' && $year !== null && $year !== '') {
            $month = (int) $month;
            $year = (int) $year;
            $start = Carbon::create($year, $month, 1);
            $end = $start->copy()->endOfMonth();

            $request->merge([
                'month' => $month,
                'year' => $year,
                'name' => trim((string) $request->input('name')) ?: $start->translatedFormat('F Y'),
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
            ]);

            return;
        }

        $request->merge([
            'name' => trim((string) $request->input('name')),
        ]);
    }

    private function listItem(SchedulePeriod $period): array
    {
        return [
            'id' => $period->id,
            'name' => $period->name,
            'unit_id' => $period->unit_id,
            'unit_name' => $period->unit?->unit_name ?? '-',
            'security_post_id' => $period->security_post_id,
            'post_name' => $period->securityPost?->name ?? '-',
            'security_team_id' => $period->security_team_id,
            'team_name' => $period->securityTeam?->name ?? $period->security_team_name ?? '-',
            'start_date' => $period->start_date?->format('Y-m-d'),
            'end_date' => $period->end_date?->format('Y-m-d'),
            'start_date_label' => $period->start_date?->format('d M Y'),
            'end_date_label' => $period->end_date?->format('d M Y'),
            'members_count' => (int) $period->members_count,
            'schedules_count' => (int) $period->schedules_count,
            'is_active' => $period->status === SchedulePeriod::STATUS_ACTIVE,
            'status' => $period->status,
            'status_label' => $this->statusLabel($period->status),
            'method' => $period->method ?? SchedulePeriod::METHOD_ROTATION,
            'is_manual' => $period->isManual(),
        ];
    }

    private function transform(SchedulePeriod $period): array
    {
        return [
            'id' => $period->id,
            'unit_id' => $period->unit_id,
            'unit_name' => $period->unit?->unit_name ?? '-',
            'security_post_id' => $period->security_post_id,
            'post_name' => $period->securityPost?->name ?? '-',
            'security_team_id' => $period->security_team_id,
            'team_name' => $period->securityTeam?->name ?? $period->security_team_name ?? '-',
            'name' => $period->name,
            'start_date' => $period->start_date?->format('Y-m-d'),
            'end_date' => $period->end_date?->format('Y-m-d'),
            'start_date_label' => $period->start_date?->format('d M Y'),
            'end_date_label' => $period->end_date?->format('d M Y'),
            'status' => $period->status,
            'status_label' => $this->statusLabel($period->status),
            'method' => $period->method ?? SchedulePeriod::METHOD_ROTATION,
            'is_manual' => $period->isManual(),
            'schedules_count' => (int) $period->schedules_count,
            'has_schedules' => $period->schedules_count > 0,
            'members' => $period->members->map(fn ($member) => [
                'id' => $member->id,
                'security_id' => $member->security_id,
                'full_name' => $member->security?->full_name ?? '-',
                'registration_number' => $member->security?->registration_number,
                'schedule_pattern_id' => $member->schedule_pattern_id,
                'pattern_name' => $member->schedulePattern?->name,
                'pattern_cycle_length' => $member->schedulePattern?->cycle_length,
                'start_offset' => (int) $member->start_offset,
            ])->values(),
            'created_at' => AttendanceClock::formatWib($period->created_at),
            'updated_at' => AttendanceClock::formatWib($period->updated_at),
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

    /**
     * Existing schedule rows used to prefill the edit matrix.
     *
     * @return array<int, array{security_id: int, date: string, shift_id: int|null, security_post_id: int|null}>
     */
    private function periodScheduleRows(SchedulePeriod $period): array
    {
        return $period->schedules()
            ->get(['security_id', 'date', 'shift_id', 'security_post_id'])
            ->map(fn (Schedule $schedule) => [
                'security_id' => (int) $schedule->security_id,
                'date' => $schedule->date?->toDateString(),
                'shift_id' => $schedule->shift_id !== null ? (int) $schedule->shift_id : null,
                'security_post_id' => $schedule->security_post_id !== null ? (int) $schedule->security_post_id : null,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>|null  $scope
     * @return array<int, array<string, mixed>>
     */
    private function teamOptions(?array $scope, ?string $rangeStart = null, ?string $rangeEnd = null): array
    {
        return SecurityTeam::query()
            ->when($scope !== null, fn ($query) => $query->whereIn('unit_id', $scope))
            ->with([
                'members.security:id,user_id,full_name,registration_number',
                'schedulePeriods' => function ($query) use ($rangeStart, $rangeEnd) {
                    if ($rangeStart !== null && $rangeEnd !== null) {
                        $query->overlapping($rangeStart, $rangeEnd)
                            ->select(['id', 'security_team_id', 'name', 'status', 'start_date', 'end_date']);
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                },
            ])
            ->withExists(['schedulePeriods as has_schedule_in_range' => function ($query) use ($rangeStart, $rangeEnd) {
                if ($rangeStart !== null && $rangeEnd !== null) {
                    $query->overlapping($rangeStart, $rangeEnd);
                } else {
                    $query->whereRaw('1 = 0');
                }
            }])
            ->orderBy('name')
            ->get(['id', 'unit_id', 'name', 'code', 'is_active'])
            ->map(fn (SecurityTeam $team) => [
                'value' => $team->id,
                'label' => $team->code.' - '.$team->name.($team->is_active ? '' : ' (Nonaktif)'),
                'unit_id' => $team->unit_id,
                'is_active' => $team->is_active,
                'has_schedule_in_range' => (bool) $team->has_schedule_in_range,
                'conflicting_periods' => $team->schedulePeriods->map(fn ($period) => [
                    'id' => $period->id,
                    'name' => $period->name,
                    'status' => $period->status,
                    'can_delete' => $period->status !== SchedulePeriod::STATUS_COMPLETED,
                    'start_date_label' => $period->start_date?->format('d M Y'),
                    'end_date_label' => $period->end_date?->format('d M Y'),
                ])->values(),
                'memberships' => $team->members
                    ->sortBy(fn ($member) => $member->security?->full_name ?? '')
                    ->values()
                    ->map(fn ($member) => [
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
     * @return array<int, array{value: int, label: string, unit_id: int, cycle_length: int}>
     */
    private function patterns(?array $scope): array
    {
        return SchedulePattern::query()
            ->when($scope !== null, fn ($query) => $query->whereIn('unit_id', $scope))
            ->where('is_active', true)
            ->with([
                'details.shift:id,name,code,start_time,end_time,end_day_offset,type',
                'details.securityPost:id,name',
            ])
            ->orderBy('name')
            ->get(['id', 'unit_id', 'name', 'cycle_length'])
            ->map(fn (SchedulePattern $pattern) => [
                'value' => $pattern->id,
                'label' => $pattern->name.' ('.$pattern->cycle_length.' hari)',
                'unit_id' => $pattern->unit_id,
                'cycle_length' => (int) $pattern->cycle_length,
                'details' => $pattern->details->map(fn ($detail) => [
                    'day_order' => (int) $detail->day_order,
                    'code' => $detail->code,
                    'shift_id' => (int) $detail->shift_id,
                    'shift_name' => $detail->shift?->name,
                    'shift_code' => $detail->shift?->code,
                    'shift_type' => $detail->shift?->type,
                    'security_post_id' => $detail->security_post_id !== null ? (int) $detail->security_post_id : null,
                    'post_name' => $detail->securityPost?->name,
                    'shift_time' => $detail->shift !== null && $detail->shift->type !== Shift::TYPE_DAY_OFF
                        ? substr((string) $detail->shift->start_time, 0, 5).' - '.substr((string) $detail->shift->end_time, 0, 5).($detail->shift->end_day_offset ? ' (+1 hari)' : '')
                        : null,
                ])->values(),
            ])
            ->toArray();
    }

    /**
     * @param  array<int, int>|null  $scope
     * @return array<int, array<string, mixed>>
     */
    private function securities(?array $scope): array
    {
        $exactUnitId = null;
        $user = auth()->user();
        if ($scope !== null && $user !== null && $user->role !== 'superadmin' && $user->unit_id !== null) {
            $exactUnitId = (int) $user->unit_id;
        }

        return Security::query()
            ->when($exactUnitId !== null, function ($query) use ($exactUnitId) {
                $query->whereHas('user', fn ($userQuery) => $userQuery->where('unit_id', $exactUnitId));
            }, function ($query) use ($scope) {
                $query->when($scope !== null, fn ($q) => $q->whereHas('user', fn ($userQuery) => $userQuery->whereIn('unit_id', $scope)));
            })
            ->with('user:id,unit_id', 'user.unit:id,unit_name')
            ->orderBy('full_name')
            ->get(['id', 'user_id', 'full_name', 'registration_number'])
            ->map(fn (Security $security) => [
                'value' => $security->id,
                'label' => $security->full_name.($security->registration_number ? ' ('.$security->registration_number.')' : ''),
                'unit_id' => $security->user?->unit_id,
                'unit_name' => $security->user?->unit?->unit_name ?? '-',
                'full_name' => $security->full_name,
                'registration_number' => $security->registration_number,
                'active_team_id' => $security->activeSecurityTeamMembership?->security_team_id,
            ])
            ->toArray();
    }

    /**
     * @param  array<int, int>|null  $scope
     * @return array<int, array<string, mixed>>
     */
    private function previousPeriods(?array $scope, ?int $excludeId = null): array
    {
        return SchedulePeriod::query()
            ->when($scope !== null, fn ($query) => $query->whereIn('unit_id', $scope))
            ->when($excludeId !== null, fn ($query) => $query->whereKeyNot($excludeId))
            ->withCount('members')
            ->with([
                'members.security:id,user_id,full_name,registration_number',
                'members.schedulePattern:id,name,cycle_length,is_active',
            ])
            ->orderByDesc('start_date')
            ->get()
            ->map(fn (SchedulePeriod $period) => [
                'id' => $period->id,
                'name' => $period->name,
                'unit_id' => $period->unit_id,
                'security_post_id' => $period->security_post_id,
                'security_team_id' => $period->security_team_id,
                'start_date' => $period->start_date?->format('Y-m-d'),
                'end_date' => $period->end_date?->format('Y-m-d'),
                'status' => $period->status,
                'status_label' => $this->statusLabel($period->status),
                'members_count' => (int) $period->members_count,
                'members' => $period->members->map(fn ($member) => [
                    'security_id' => $member->security_id,
                    'full_name' => $member->security?->full_name ?? '-',
                    'registration_number' => $member->security?->registration_number,
                    'schedule_pattern_id' => $member->schedule_pattern_id,
                    'pattern_name' => $member->schedulePattern?->name,
                    'pattern_cycle_length' => $member->schedulePattern?->cycle_length,
                    'start_offset' => (int) $member->start_offset,
                ])->values(),
            ])
            ->toArray();
    }

    /**
     * Unit scope for the current user.
     *
     * - null  => unlimited (superadmin).
     * - array => allowed unit ids (user unit + descendants), [] when none.
     */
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
     * Effective unit filter for the list (scope-safe).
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

    /**
     * @param  array<int, int>|null  $scope
     * @return array<int, string>
     */
    private function unitIdRules(?array $scope): array
    {
        return $scope === null
            ? ['integer', 'exists:units,id']
            : ['integer', Rule::in($scope)];
    }

    private function authorizeScope(Request $request, SchedulePeriod $period): void
    {
        $scope = $this->unitScope($request);

        if ($scope !== null && ! in_array((int) $period->unit_id, $scope, true)) {
            abort(403);
        }
    }

    private function queryInt(Request $request, string $key): ?int
    {
        $raw = trim((string) $request->query($key, ''));

        return $raw !== '' && is_numeric($raw) ? (int) $raw : null;
    }

    private function queryDate(Request $request, string $key): ?string
    {
        $raw = trim((string) $request->query($key, ''));

        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $raw)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
