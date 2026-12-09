<?php

namespace App\Console\Commands;

use App\Models\AttendanceRecord;
use App\Support\AttendanceClock;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class NormalizeAttendanceScheduledTimes extends Command
{
    protected $signature = 'attendance:normalize-scheduled-times
        {--apply : Apply the normalization (default is dry-run)}
        {--chunk=200 : Chunk size}
        {--sample=10 : Number of sample rows to display per category}';

    protected $description = 'Normalize attendance scheduled_start_at/scheduled_end_at from legacy WIB wall-clock to UTC (dry-run by default).';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $chunk = max(1, (int) $this->option('chunk'));
        $sampleLimit = max(1, (int) $this->option('sample'));

        $stats = [
            'scanned' => 0,
            'already_utc' => 0,
            'converted' => 0,
            'would_convert' => 0,
            'ambiguous' => 0,
            'unchanged_null' => 0,
        ];
        $samples = [
            'would_convert' => [],
            'ambiguous' => [],
        ];
        $ambiguousIds = [];

        $this->info($apply ? 'MODE: APPLY (will write changes)' : 'MODE: DRY-RUN (no changes will be written)');
        $this->line('Connection: ' . config('database.default') . ' / DB: ' . config('database.connections.' . config('database.default') . '.database'));
        $this->line('App timezone: ' . config('app.timezone'));

        if ($apply) {
            $backupPath = $this->backup();
            $this->info('Backup written: ' . $backupPath);
        }

        $query = AttendanceRecord::query()
            ->where(function ($q) {
                $q->whereNotNull('scheduled_start_at')
                    ->orWhereNotNull('scheduled_end_at');
            })
            ->orderBy('id');

        $query->chunkById($chunk, function ($records) use (&$stats, &$samples, &$ambiguousIds, $apply, $sampleLimit) {
            foreach ($records as $record) {
                $stats['scanned']++;

                $decision = $this->classify($record);

                if ($decision['status'] === 'unchanged_null') {
                    $stats['unchanged_null']++;
                    continue;
                }

                if ($decision['status'] === 'already_utc') {
                    $stats['already_utc']++;
                    continue;
                }

                if ($decision['status'] === 'ambiguous') {
                    $stats['ambiguous']++;
                    $ambiguousIds[] = $record->id;
                    if (count($samples['ambiguous']) < $sampleLimit) {
                        $samples['ambiguous'][] = $decision['sample'];
                    }
                    continue;
                }

                $stats['would_convert']++;
                if (count($samples['would_convert']) < $sampleLimit) {
                    $samples['would_convert'][] = $decision['sample'];
                }

                if ($apply) {
                    DB::transaction(function () use ($record, &$stats) {
                        $fresh = AttendanceRecord::query()->whereKey($record->id)->lockForUpdate()->first();
                        if ($fresh === null) {
                            return;
                        }
                        // Re-classify inside tx to keep idempotent/race-safe.
                        $again = $this->classify($fresh);
                        if ($again['status'] !== 'would_convert') {
                            return;
                        }
                        $updates = [];
                        foreach (['scheduled_start_at', 'scheduled_end_at'] as $col) {
                            if (array_key_exists($col, $again['target'])) {
                                $updates[$col] = $again['target'][$col];
                            }
                        }
                        if ($updates !== []) {
                            $fresh->forceFill($updates)->save();
                            $stats['converted']++;
                        }
                    });
                }
            }
        });

        $this->newLine();
        $this->table(['metric', 'value'], collect($stats)->map(fn ($v, $k) => [$k, $v])->values()->all());

        $this->newLine();
        $this->line('Samples (would_convert):');
        foreach ($samples['would_convert'] as $s) {
            $this->line(json_encode($s, JSON_UNESCAPED_UNICODE));
        }
        $this->newLine();
        $this->line('Samples (ambiguous):');
        foreach ($samples['ambiguous'] as $s) {
            $this->line(json_encode($s, JSON_UNESCAPED_UNICODE));
        }

        if ($ambiguousIds !== []) {
            $this->warn('Ambiguous record IDs (NOT changed): ' . implode(',', $ambiguousIds));
        }

        if (! $apply) {
            $this->warn('Dry-run only. Re-run with --apply to perform changes.');
        } else {
            $this->info('Apply complete. Converted: ' . $stats['converted']);
        }

        return self::SUCCESS;
    }

    /**
     * @return array{status:string,target?:array<string,string>,sample?:array<string,mixed>}
     */
    private function classify(AttendanceRecord $record): array
    {
        $startRaw = $this->raw($record, 'scheduled_start_at');
        $endRaw = $this->raw($record, 'scheduled_end_at');

        if ($startRaw === null && $endRaw === null) {
            return ['status' => 'unchanged_null'];
        }

        $workDate = $record->work_date?->toDateString();
        $shiftStart = $record->shift_start_time ? substr((string) $record->shift_start_time, 0, 8) : null;
        $shiftEnd = $record->shift_end_time ? substr((string) $record->shift_end_time, 0, 8) : null;
        $offset = (int) ($record->shift_end_day_offset ?? 0);

        if (! $workDate || ! $shiftStart || ! $shiftEnd) {
            return [
                'status' => 'ambiguous',
                'sample' => $this->sample($record, $startRaw, $endRaw, null, null, 'missing_shift_context'),
            ];
        }

        $expectedStartUtc = AttendanceClock::scheduledStart($workDate, $shiftStart)->format('Y-m-d H:i:s');
        $expectedEndUtc = AttendanceClock::scheduledEnd($workDate, $shiftEnd, $offset)->format('Y-m-d H:i:s');

        // Legacy WIB wall-clock storage: raw value equals local WIB clock time (same numbers as shift).
        $wibWallStart = Carbon::parse($workDate . ' ' . $shiftStart, AttendanceClock::OPERATIONAL_TIMEZONE)->format('Y-m-d H:i:s');
        $endDate = Carbon::parse($workDate, AttendanceClock::OPERATIONAL_TIMEZONE)->addDays($offset)->toDateString();
        $wibWallEnd = Carbon::parse($endDate . ' ' . $shiftEnd, AttendanceClock::OPERATIONAL_TIMEZONE)->format('Y-m-d H:i:s');

        $startStatus = $this->classifyValue($startRaw, $expectedStartUtc, $wibWallStart);
        $endStatus = $this->classifyValue($endRaw, $expectedEndUtc, $wibWallEnd);

        if ($startStatus === 'ambiguous' || $endStatus === 'ambiguous') {
            return [
                'status' => 'ambiguous',
                'sample' => $this->sample($record, $startRaw, $endRaw, $expectedStartUtc, $expectedEndUtc, "start:$startStatus end:$endStatus wibwall_start:$wibWallStart wibwall_end:$wibWallEnd"),
            ];
        }

        $needsStart = $startStatus === 'wib_wallclock';
        $needsEnd = $endStatus === 'wib_wallclock';
        if (! $needsStart && ! $needsEnd) {
            return ['status' => 'already_utc'];
        }

        $target = [];
        if ($needsStart) {
            $target['scheduled_start_at'] = $expectedStartUtc;
        }
        if ($needsEnd) {
            $target['scheduled_end_at'] = $expectedEndUtc;
        }

        return [
            'status' => 'would_convert',
            'target' => $target,
            'sample' => $this->sample($record, $startRaw, $endRaw, $expectedStartUtc, $expectedEndUtc, 'convert:' . implode(',', array_keys($target)) . " wibwall_start:$wibWallStart wibwall_end:$wibWallEnd"),
        ];
    }

    private function classifyValue(?string $raw, string $expectedUtc, string $wibWall): string
    {
        if ($raw === null) {
            return 'null';
        }
        $rawNorm = $this->normalizeDateTime($raw);
        if ($rawNorm === $expectedUtc) {
            return 'already_utc';
        }
        if ($rawNorm === $wibWall) {
            return 'wib_wallclock';
        }
        return 'ambiguous';
    }

    private function normalizeDateTime(string $value): string
    {
        return Carbon::parse($value)->format('Y-m-d H:i:s');
    }

    private function raw(AttendanceRecord $record, string $column): ?string
    {
        $raw = $record->getRawOriginal($column);
        if ($raw === null) {
            return null;
        }
        return $this->normalizeDateTime((string) $raw);
    }

    /**
     * @return array<string,mixed>
     */
    private function sample(AttendanceRecord $record, ?string $startRaw, ?string $endRaw, ?string $expectedStart, ?string $expectedEnd, string $note): array
    {
        return [
            'id' => $record->id,
            'work_date' => $record->work_date?->toDateString(),
            'shift' => $record->shift_name,
            'shift_start' => $record->shift_start_time,
            'shift_end' => $record->shift_end_time,
            'offset' => $record->shift_end_day_offset,
            'raw_start' => $startRaw,
            'raw_end' => $endRaw,
            'expected_start_utc' => $expectedStart,
            'expected_end_utc' => $expectedEnd,
            'note' => $note,
        ];
    }

    private function backup(): string
    {
        $dir = storage_path('app/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $name = 'attendance_scheduled_times_backup_' . now()->format('Ymd_His') . '.json';
        $path = $dir . DIRECTORY_SEPARATOR . $name;

        $rows = [];
        AttendanceRecord::query()
            ->where(function ($q) {
                $q->whereNotNull('scheduled_start_at')
                    ->orWhereNotNull('scheduled_end_at');
            })
            ->orderBy('id')
            ->chunkById(500, function ($chunk) use (&$rows) {
                foreach ($chunk as $r) {
                    $rows[] = [
                        'id' => $r->id,
                        'scheduled_start_at' => $r->getRawOriginal('scheduled_start_at'),
                        'scheduled_end_at' => $r->getRawOriginal('scheduled_end_at'),
                    ];
                }
            });

        file_put_contents($path, json_encode([
            'generated_at' => now()->toIso8601String(),
            'connection' => config('database.default'),
            'database' => config('database.connections.' . config('database.default') . '.database'),
            'count' => count($rows),
            'rows' => $rows,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return $path;
    }
}
