<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('schedule_pattern_details', 'code')) {
            Schema::table('schedule_pattern_details', function (Blueprint $table) {
                $table->string('code', 2)->nullable()->after('day_order');
            });
        }

        $this->backfillCodes();
    }

    public function down(): void
    {
        if (Schema::hasColumn('schedule_pattern_details', 'code')) {
            Schema::table('schedule_pattern_details', function (Blueprint $table) {
                $table->dropColumn('code');
            });
        }
    }

    private function backfillCodes(): void
    {
        if (! Schema::hasTable('schedule_pattern_details')) {
            return;
        }

        $details = DB::table('schedule_pattern_details as d')
            ->leftJoin('shifts as sh', 'sh.id', '=', 'd.shift_id')
            ->leftJoin('security_posts as sp', 'sp.id', '=', 'd.security_post_id')
            ->leftJoin('schedule_patterns as p', 'p.id', '=', 'd.schedule_pattern_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->select([
                'd.id',
                'd.code',
                'd.security_post_id',
                'sh.name as shift_name',
                'sh.code as shift_code',
                'sh.type as shift_type',
                'sp.name as post_name',
                'u.unit_name as unit_name',
            ])
            ->orderBy('d.id')
            ->get();

        foreach ($details as $detail) {
            if (is_string($detail->code) && trim($detail->code) !== '') {
                continue;
            }

            $code = $this->generateCode(
                (string) ($detail->shift_name ?? ''),
                (string) ($detail->shift_code ?? ''),
                (string) ($detail->shift_type ?? ''),
                $detail->security_post_id === null ? null : (string) ($detail->post_name ?? ''),
                (string) ($detail->unit_name ?? '')
            );

            DB::table('schedule_pattern_details')->where('id', $detail->id)->update(['code' => $code]);
        }
    }

    private function generateCode(string $shiftName, string $shiftCode, string $shiftType, ?string $postName, string $unitName): string
    {
        $isDayOff = $shiftType === 'day_off'
            || $this->containsAny(mb_strtolower($shiftName), ['lepas', 'libur', 'off']);

        $shiftLetter = $this->firstLetter($shiftName !== '' ? $shiftName : $shiftCode);

        if ($isDayOff || $postName === null || trim($postName) === '') {
            return 'L';
        }

        $postLetter = $this->firstPostLetter($postName, $unitName);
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

        // Remove "Pos" prefix
        $name = preg_replace('/^\s*pos\b[\s\-:]*/i', '', $name) ?? $name;

        // Remove unit name tokens if present
        $unitName = trim($unitName);
        if ($unitName !== '') {
            $name = str_ireplace($unitName, ' ', $name);
        }

        // Also remove common unit label words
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

    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($needle !== '' && str_contains($haystack, $needle)) {
                return true;
            }
        }
        return false;
    }
};
