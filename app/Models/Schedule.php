<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

class Schedule extends Model
{
    use HasFactory;

    public const SOURCE_SYSTEM_GENERATED = 'system_generated';

    public const SOURCE_ADJUSTMENT = 'adjustment';

    public const SOURCE_MANUAL = 'manual';

    protected $fillable = [
        'schedule_period_id',
        'schedule_period_member_id',
        'security_id',
        'shift_id',
        'shift_name',
        'shift_code',
        'shift_type',
        'shift_start_time',
        'shift_end_time',
        'shift_end_day_offset',
        'security_post_id',
        'schedule_pattern_id',
        'pattern_day_order',
        'date',
        'source',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'date' => 'date',
        'pattern_day_order' => 'integer',
        'shift_end_day_offset' => 'integer',
        'source' => 'string',
    ];

    public function schedulePeriod(): BelongsTo
    {
        return $this->belongsTo(SchedulePeriod::class, 'schedule_period_id');
    }

    public function schedulePeriodMember(): BelongsTo
    {
        return $this->belongsTo(SchedulePeriodMember::class, 'schedule_period_member_id');
    }

    public function security(): BelongsTo
    {
        return $this->belongsTo(Security::class, 'security_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'shift_id');
    }

    public function securityPost(): BelongsTo
    {
        return $this->belongsTo(SecurityPost::class, 'security_post_id');
    }

    public function schedulePattern(): BelongsTo
    {
        return $this->belongsTo(SchedulePattern::class, 'schedule_pattern_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function attendanceRecord(): HasOne
    {
        return $this->hasOne(AttendanceRecord::class);
    }

    /**
     * @return array{shift_name:string|null,shift_code:string|null,shift_type:string|null,shift_start_time:mixed,shift_end_time:mixed,shift_end_day_offset:int}
     */
    public static function snapshotFromShift(?Shift $shift): array
    {
        if ($shift === null) {
            return [
                'shift_name' => null,
                'shift_code' => null,
                'shift_type' => null,
                'shift_start_time' => null,
                'shift_end_time' => null,
                'shift_end_day_offset' => 0,
            ];
        }

        return [
            'shift_name' => $shift->name,
            'shift_code' => $shift->code,
            'shift_type' => $shift->type,
            'shift_start_time' => $shift->start_time,
            'shift_end_time' => $shift->end_time,
            'shift_end_day_offset' => (int) ($shift->end_day_offset ?? 0),
        ];
    }

    public function resolvedShiftName(): ?string
    {
        return $this->shift_name ?? $this->shift?->name;
    }

    public function resolvedShiftCode(): ?string
    {
        return $this->shift_code ?? $this->shift?->code;
    }

    public function resolvedShiftType(): ?string
    {
        return $this->shift_type ?? $this->shift?->type;
    }

    public function resolvedShiftStartTime(): mixed
    {
        return $this->shift_start_time ?? $this->shift?->start_time;
    }

    public function resolvedShiftEndTime(): mixed
    {
        return $this->shift_end_time ?? $this->shift?->end_time;
    }

    public function resolvedShiftEndDayOffset(): int
    {
        return (int) ($this->shift_end_day_offset ?? $this->shift?->end_day_offset ?? 0);
    }

    public function isDayOffShift(): bool
    {
        $type = $this->resolvedShiftType();

        if ($type !== null) {
            return $type === Shift::TYPE_DAY_OFF;
        }

        $name = strtolower(trim((string) ($this->resolvedShiftName() ?? '').' '.($this->resolvedShiftCode() ?? '')));

        return str_contains($name, 'lepas') || str_contains($name, 'libur') || str_contains($name, 'off');
    }

    protected static function booted(): void
    {
        static::saving(function (self $schedule) {
            $periodUnitId = SchedulePeriod::query()
                ->whereKey($schedule->schedule_period_id)
                ->value('unit_id');

            if ($periodUnitId === null) {
                return;
            }

            if ($schedule->shift_id !== null) {
                $shiftUnitId = Shift::query()
                    ->whereKey($schedule->shift_id)
                    ->value('unit_id');

                if ($shiftUnitId !== null && (int) $shiftUnitId !== (int) $periodUnitId) {
                    throw ValidationException::withMessages([
                        'shift_id' => 'Shift harus berada pada unit yang sama dengan periode jadwal.',
                    ]);
                }
            }

            if ($schedule->security_post_id !== null) {
                $postUnitId = SecurityPost::query()
                    ->whereKey($schedule->security_post_id)
                    ->value('unit_id');

                if ($postUnitId !== null && (int) $postUnitId !== (int) $periodUnitId) {
                    throw ValidationException::withMessages([
                        'security_post_id' => 'Pos jaga harus berada pada unit yang sama dengan periode jadwal.',
                    ]);
                }
            }

            if ($schedule->schedule_pattern_id !== null) {
                $patternUnitId = SchedulePattern::query()
                    ->whereKey($schedule->schedule_pattern_id)
                    ->value('unit_id');

                if ($patternUnitId !== null && (int) $patternUnitId !== (int) $periodUnitId) {
                    throw ValidationException::withMessages([
                        'schedule_pattern_id' => 'Pola rotasi harus berada pada unit yang sama dengan periode jadwal.',
                    ]);
                }
            }

            if ($schedule->schedule_period_member_id !== null) {
                $member = SchedulePeriodMember::query()
                    ->whereKey($schedule->schedule_period_member_id)
                    ->first(['id', 'schedule_period_id', 'security_id']);

                if ($member !== null) {
                    if ((int) $member->schedule_period_id !== (int) $schedule->schedule_period_id) {
                        throw ValidationException::withMessages([
                            'schedule_period_member_id' => 'Anggota periode harus berasal dari periode jadwal yang sama.',
                        ]);
                    }

                    if ((int) $member->security_id !== (int) $schedule->security_id) {
                        throw ValidationException::withMessages([
                            'security_id' => 'Satpam pada jadwal harus sama dengan anggota periode.',
                        ]);
                    }
                }
            }
        });
    }
}
