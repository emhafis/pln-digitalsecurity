<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SchedulePattern;
use App\Models\SecurityPost;
use App\Models\Shift;
use App\Models\Unit;
use App\Services\ActivityLogService;
use App\Support\AttendanceClock;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SchedulePatternController extends Controller
{
    /**
     * Rotation pattern list.
     */
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));

        $sortColumns = [
            'name' => 'schedule_patterns.name',
            'cycle_length' => 'schedule_patterns.cycle_length',
            'status' => 'schedule_patterns.is_active',
            'dibuat' => 'schedule_patterns.created_at',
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

        $query = SchedulePattern::query()
            ->with(['unit', 'details'])
            ->withCount('details')
            ->when($search !== '', function ($query) use ($search) {
                $query->where('schedule_patterns.name', 'like', "%{$search}%");
            })
            ->when($activeFilter !== '', function ($query) use ($activeFilter) {
                $query->where('schedule_patterns.is_active', $activeFilter === '1');
            });

        $scope = $this->unitScope($request);
        if ($scope !== null) {
            $query->whereIn('schedule_patterns.unit_id', $scope);
        }

        $filterUnitId = $this->resolveFilterUnitId($request, $scope);
        if ($filterUnitId !== null) {
            $query->where('schedule_patterns.unit_id', $filterUnitId);
        }

        if ($sort === 'unit') {
            $query->leftJoin('units', 'schedule_patterns.unit_id', '=', 'units.id')
                ->orderBy('units.unit_name', $dir)
                ->select('schedule_patterns.*');
        } else {
            $query->orderBy($sortColumns[$sort], $dir);
        }

        $paginator = $query->paginate(50);

        return Inertia::render('Admin/SchedulePattern/Index', [
            'patterns' => $paginator->getCollection()->map(fn (SchedulePattern $pattern) => $this->listItem($pattern)),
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

        return Inertia::render('Admin/SchedulePattern/Create', [
            'units' => $this->units($scope),
            'shifts' => $this->shiftOptions($scope),
            'posts' => $this->postOptions($scope),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $scope = $this->unitScope($request);

        if ($scope !== null && $request->user()?->unit_id === null) {
            abort(403);
        }

        $this->normalizeInput($request);

        $validated = $request->validate([
            'unit_id' => array_merge($this->unitIdRules($request), ['required']),
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('schedule_patterns', 'name')->where(
                    fn ($query) => $query->where('unit_id', (int) $request->input('unit_id'))
                ),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['is_active'] = $request->has('is_active')
            ? $request->boolean('is_active')
            : true;

        $unitId = (int) $validated['unit_id'];
        $details = $this->validateDetails($request, $unitId);
        $validated['cycle_length'] = count($details);

        $pattern = DB::transaction(function () use ($validated, $details) {
            $pattern = SchedulePattern::create($validated);

            foreach ($details as $detail) {
                $pattern->details()->create($detail);
            }

            return $pattern;
        });

        app(ActivityLogService::class)->log([
            'action' => 'created',
            'module' => 'Pola Rotasi',
            'description' => 'Membuat pola rotasi: '.$pattern->name,
            'subject' => $pattern,
            'unit_id' => $pattern->unit_id,
            'new_values' => ['name' => $pattern->name, 'cycle_length' => $pattern->cycle_length, 'is_active' => $pattern->is_active, 'details_count' => count($details)],
        ]);

        return redirect()
            ->route('admin.schedule-pattern.show', $pattern->id)
            ->with('success', 'Pola rotasi berhasil ditambahkan.');
    }

    public function show(Request $request, int $id): Response
    {
        $pattern = SchedulePattern::query()
            ->with(['unit', 'details.shift', 'details.securityPost'])
            ->withCount(['schedulePeriodMembers', 'schedules'])
            ->findOrFail($id);

        $this->authorizeScope($request, $pattern);

        return Inertia::render('Admin/SchedulePattern/Show', [
            'pattern' => $this->transform($pattern),
        ]);
    }

    public function edit(Request $request, int $id): Response
    {
        $pattern = SchedulePattern::query()
            ->with(['unit', 'details.shift', 'details.securityPost'])
            ->withCount(['schedulePeriodMembers', 'schedules'])
            ->findOrFail($id);

        $this->authorizeScope($request, $pattern);

        $scope = $this->unitScope($request);

        return Inertia::render('Admin/SchedulePattern/Edit', [
            'pattern' => $this->transform($pattern),
            'units' => $this->units($scope),
            'shifts' => $this->shiftOptions($scope),
            'posts' => $this->postOptions($scope),
        ]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $pattern = SchedulePattern::findOrFail($id);
        $this->authorizeScope($request, $pattern);

        $this->normalizeInput($request);

        $validated = $request->validate([
            'unit_id' => array_merge($this->unitIdRules($request), ['required']),
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('schedule_patterns', 'name')
                    ->where(fn ($query) => $query->where('unit_id', (int) $request->input('unit_id')))
                    ->ignore($pattern->id),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['is_active'] = $request->has('is_active')
            ? $request->boolean('is_active')
            : $pattern->is_active;

        $isUsed = $this->isReferenced($pattern);

        if ($isUsed && (int) $validated['unit_id'] !== (int) $pattern->unit_id) {
            throw ValidationException::withMessages([
                'unit_id' => 'Unit pola rotasi tidak dapat diubah karena pola sudah digunakan pada periode atau jadwal.',
            ]);
        }

        $unitId = (int) $validated['unit_id'];
        $details = $this->validateDetails($request, $unitId);

        if ($isUsed && count($details) !== (int) $pattern->cycle_length) {
            throw ValidationException::withMessages([
                'details' => 'Jumlah hari siklus tidak dapat diubah karena pola rotasi sudah digunakan pada periode atau jadwal.',
            ]);
        }

        $validated['cycle_length'] = count($details);

        $old = $pattern->only(['unit_id', 'name', 'description', 'cycle_length', 'is_active']);
        DB::transaction(function () use ($pattern, $validated, $details) {
            $pattern->update($validated);
            $pattern->details()->delete();

            foreach ($details as $detail) {
                $pattern->details()->create($detail);
            }
        });

        app(ActivityLogService::class)->log([
            'action' => 'updated',
            'module' => 'Pola Rotasi',
            'description' => 'Mengubah pola rotasi: '.$pattern->name,
            'subject' => $pattern,
            'unit_id' => $pattern->unit_id,
            'old_values' => $old,
            'new_values' => array_merge($pattern->only(['unit_id', 'name', 'description', 'cycle_length', 'is_active']), ['details_count' => count($details)]),
        ]);

        return redirect()
            ->route('admin.schedule-pattern.show', $pattern->id)
            ->with('success', 'Pola rotasi berhasil diperbarui.');
    }

    public function toggle(Request $request, int $id): RedirectResponse
    {
        $pattern = SchedulePattern::findOrFail($id);
        $this->authorizeScope($request, $pattern);

        $pattern->update(['is_active' => ! $pattern->is_active]);

        return back()->with(
            'success',
            $pattern->is_active ? 'Pola rotasi berhasil diaktifkan.' : 'Pola rotasi berhasil dinonaktifkan.'
        );
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        $pattern = SchedulePattern::findOrFail($id);
        $this->authorizeScope($request, $pattern);

        if ($this->isReferenced($pattern)) {
            return back()->with(
                'error',
                'Pola rotasi tidak dapat dihapus karena sudah digunakan oleh periode atau jadwal. Nonaktifkan pola jika tidak ingin dipakai lagi.'
            );
        }

        $old = $pattern->only(['id', 'unit_id', 'name', 'cycle_length', 'is_active']);
        try {
            DB::transaction(fn () => $pattern->delete());
        } catch (QueryException) {
            return back()->with('error', 'Tidak dapat menghapus pola rotasi yang masih digunakan.');
        }

        app(ActivityLogService::class)->log([
            'action' => 'deleted',
            'module' => 'Pola Rotasi',
            'description' => 'Menghapus pola rotasi: '.($old['name'] ?? '-'),
            'subject_type' => SchedulePattern::class,
            'subject_id' => $old['id'] ?? $id,
            'unit_id' => $old['unit_id'] ?? null,
            'old_values' => $old,
        ]);

        return redirect()
            ->route('admin.schedule-pattern.index')
            ->with('success', 'Pola rotasi berhasil dihapus.');
    }

    private function normalizeInput(Request $request): void
    {
        $description = trim((string) $request->input('description', ''));

        $request->merge([
            'name' => trim((string) $request->input('name')),
            'description' => $description === '' ? null : $description,
        ]);
    }

    /**
     * Validate the complete ordered cycle details.
     *
     * @return array<int, array{day_order: int, code: string, shift_id: int, security_post_id: int|null}>
     */
    private function validateDetails(Request $request, int $unitId): array
    {
        $details = $request->input('details');

        if (! is_array($details) || count($details) < 1) {
            throw ValidationException::withMessages([
                'details' => 'Minimal harus ada 1 hari dalam urutan siklus.',
            ]);
        }

        $cycleLength = count($details);
        if ($cycleLength > 366) {
            throw ValidationException::withMessages([
                'details' => 'Jumlah hari siklus maksimal 366.',
            ]);
        }

        $rules = [];
        $messages = [];

        for ($day = 1; $day <= $cycleLength; $day++) {
            $index = $day - 1;

            $rules["details.{$index}.day_order"] = ['required', 'integer', 'in:'.$day];
            $rules["details.{$index}.code"] = ['nullable', 'string', 'max:2', 'regex:/^[A-Za-z]{1,2}$/'];
            $rules["details.{$index}.shift_id"] = [
                'required',
                'integer',
                Rule::exists('shifts', 'id')->where(
                    fn ($query) => $query->where('unit_id', $unitId)->where('is_active', true)
                ),
            ];
            $rules["details.{$index}.security_post_id"] = [
                'nullable',
                'integer',
                Rule::exists('security_posts', 'id')->where(
                    fn ($query) => $query->where('unit_id', $unitId)
                ),
            ];

            $messages["details.{$index}.day_order.required"] = "Urutan hari ke-{$day} wajib diisi.";
            $messages["details.{$index}.day_order.in"] = "Urutan hari ke-{$day} tidak valid atau duplikat.";
            $messages["details.{$index}.code.regex"] = "Kode hari ke-{$day} harus 1-2 huruf.";
            $messages["details.{$index}.shift_id.required"] = "Shift untuk hari ke-{$day} wajib dipilih.";
            $messages["details.{$index}.shift_id.exists"] = "Shift untuk hari ke-{$day} harus shift aktif dari unit yang sama.";
            $messages["details.{$index}.security_post_id.exists"] = "Pos jaga untuk hari ke-{$day} harus berasal dari unit yang sama.";
        }

        $validated = $request->validate($rules, $messages);

        $shifts = Shift::query()
            ->where('unit_id', $unitId)
            ->get(['id', 'name', 'code', 'type'])
            ->keyBy('id');

        $posts = SecurityPost::query()
            ->where('unit_id', $unitId)
            ->get(['id', 'name'])
            ->keyBy('id');

        $unitName = (string) (Unit::query()->whereKey($unitId)->value('unit_name') ?? '');

        $result = [];

        for ($day = 1; $day <= $cycleLength; $day++) {
            $index = $day - 1;
            $shiftId = (int) $validated['details'][$index]['shift_id'];
            $postId = $validated['details'][$index]['security_post_id'] ?? null;
            $postId = $postId === '' || $postId === null ? null : (int) $postId;
            $shift = $shifts->get($shiftId);

            if ($shift !== null && $shift->isDayOff()) {
                $postId = null;
            } elseif ($postId === null) {
                throw ValidationException::withMessages([
                    "details.{$index}.security_post_id" => "Pos jaga untuk hari ke-{$day} wajib dipilih untuk shift kerja.",
                ]);
            }

            $codeInput = strtoupper(trim((string) ($validated['details'][$index]['code'] ?? '')));
            if ($codeInput === '') {
                $codeInput = $this->generateDetailCode(
                    $shift,
                    $postId !== null ? $posts->get($postId) : null,
                    $unitName
                );
            }
            $codeInput = strtoupper(substr(preg_replace('/[^A-Z]/', '', $codeInput) ?? '', 0, 2));
            if ($codeInput === '') {
                $codeInput = 'XX';
            }

            $result[] = [
                'day_order' => $day,
                'code' => $codeInput,
                'shift_id' => $shiftId,
                'security_post_id' => $postId,
            ];
        }

        return $result;
    }

    private function generateDetailCode(?Shift $shift, ?SecurityPost $post, string $unitName): string
    {
        $shiftName = (string) ($shift?->name ?? '');
        $shiftCode = (string) ($shift?->code ?? '');
        $isDayOff = $shift?->isDayOff() ?? false;
        $lower = mb_strtolower($shiftName);
        if (! $isDayOff) {
            foreach (['lepas', 'libur', 'off'] as $needle) {
                if (str_contains($lower, $needle)) {
                    $isDayOff = true;
                    break;
                }
            }
        }

        if ($isDayOff || $post === null) {
            return 'L';
        }

        $shiftLetter = $this->firstLetter($shiftName !== '' ? $shiftName : $shiftCode);
        $postLetter = $this->firstPostLetter((string) $post->name, $unitName);
        $code = strtoupper($shiftLetter.$postLetter);
        $code = preg_replace('/[^A-Z]/', '', $code) ?? '';

        if ($code === '') {
            return 'XX';
        }

        return substr(str_pad($code, 2, 'X'), 0, 2);
    }

    private function firstPostLetter(string $postName, string $unitName): string
    {
        $name = trim($postName);
        $name = preg_replace('/^\s*pos\b[\s\-:]*/i', '', $name) ?? $name;
        $unitName = trim($unitName);
        if ($unitName !== '') {
            $name = str_ireplace($unitName, ' ', $name);
        }
        $name = preg_replace('/\b(unit|ulp|uip|ultg|up2b|up3|uiw)\b/i', ' ', $name) ?? $name;

        return $this->firstLetter($name);
    }

    private function firstLetter(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return 'X';
        }

        $parts = preg_split('/[\s\-\/]+/u', $value) ?: [];
        foreach ($parts as $part) {
            $part = preg_replace('/[^\p{L}\p{N}]/u', '', $part) ?? '';
            if ($part === '') {
                continue;
            }

            return mb_strtoupper(mb_substr($part, 0, 1));
        }

        return 'X';
    }

    private function isReferenced(SchedulePattern $pattern): bool
    {
        return $pattern->schedulePeriodMembers()->exists() || $pattern->schedules()->exists();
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

    private function unitIdRules(Request $request): array
    {
        $scope = $this->unitScope($request);

        return $scope === null
            ? ['integer', 'exists:units,id']
            : ['integer', Rule::in($scope)];
    }

    private function authorizeScope(Request $request, SchedulePattern $pattern): void
    {
        $scope = $this->unitScope($request);

        if ($scope !== null && ! in_array((int) $pattern->unit_id, $scope, true)) {
            abort(403);
        }
    }

    private function listItem(SchedulePattern $pattern): array
    {
        return [
            'id' => $pattern->id,
            'name' => $pattern->name,
            'description' => $pattern->description,
            'unit_id' => $pattern->unit_id,
            'unit_name' => $pattern->unit?->unit_name ?? '-',
            'cycle_length' => (int) $pattern->cycle_length,
            'details_count' => (int) $pattern->details_count,
            'shifts_count' => $pattern->details->pluck('shift_id')->unique()->count(),
            'is_active' => $pattern->is_active,
            'status' => $pattern->is_active ? 'Aktif' : 'Nonaktif',
        ];
    }

    private function transform(SchedulePattern $pattern): array
    {
        return [
            'id' => $pattern->id,
            'unit_id' => $pattern->unit_id,
            'unit_name' => $pattern->unit?->unit_name ?? '-',
            'name' => $pattern->name,
            'description' => $pattern->description,
            'cycle_length' => (int) $pattern->cycle_length,
            'is_active' => $pattern->is_active,
            'status' => $pattern->is_active ? 'Aktif' : 'Nonaktif',
            'is_used' => $pattern->schedule_period_members_count > 0 || $pattern->schedules_count > 0,
            'period_members_count' => (int) $pattern->schedule_period_members_count,
            'schedules_count' => (int) $pattern->schedules_count,
            'details' => $pattern->details->map(fn ($detail) => [
                'day_order' => (int) $detail->day_order,
                'code' => $detail->code,
                'shift_id' => $detail->shift_id,
                'shift_code' => $detail->shift?->code,
                'shift_name' => $detail->shift?->name,
                'shift_time' => $this->timeRange(
                    $detail->shift?->start_time,
                    $detail->shift?->end_time,
                    (int) ($detail->shift?->end_day_offset ?? 0)
                ),
                'shift_is_active' => (bool) $detail->shift?->is_active,
                'security_post_id' => $detail->security_post_id,
                'post_name' => $detail->securityPost?->name,
                'post_code' => $detail->securityPost?->post_code,
            ])->values(),
            'created_at' => AttendanceClock::formatWib($pattern->created_at),
            'updated_at' => AttendanceClock::formatWib($pattern->updated_at),
        ];
    }

    private function timeRange(?string $start, ?string $end, int $endDayOffset): ?string
    {
        if ($start === null || $start === '' || $end === null || $end === '') {
            return null;
        }

        return substr($start, 0, 5).' - '.substr($end, 0, 5).($endDayOffset ? ' (+1 hari)' : '');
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
    private function shiftOptions(?array $scope): array
    {
        return Shift::query()
            ->when($scope !== null, fn ($query) => $query->whereIn('unit_id', $scope))
            ->where('is_active', true)
            ->orderBy('unit_id')
            ->orderBy('code')
            ->get(['id', 'unit_id', 'name', 'code', 'start_time', 'end_time', 'end_day_offset', 'type'])
            ->map(fn (Shift $shift) => [
                'id' => $shift->id,
                'unit_id' => $shift->unit_id,
                'name' => $shift->name,
                'code' => $shift->code,
                'type' => $shift->type,
                'is_day_off' => $shift->isDayOff(),
                'label' => $shift->code.' - '.$shift->name,
                'time_label' => $this->timeRange(
                    $shift->start_time,
                    $shift->end_time,
                    (int) $shift->end_day_offset
                ),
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
            ->orderBy('unit_id')
            ->orderBy('name')
            ->get(['id', 'unit_id', 'name', 'post_code'])
            ->map(fn (SecurityPost $post) => [
                'id' => $post->id,
                'unit_id' => $post->unit_id,
                'name' => $post->name,
                'post_code' => $post->post_code,
                'label' => ($post->post_code ? $post->post_code.' - ' : '').$post->name,
            ])
            ->toArray();
    }
}
