<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('security_teams', 'unit_id')) {
            Schema::table('security_teams', function (Blueprint $table) {
                $table->foreignId('unit_id')->nullable()->after('id')->constrained('units')->restrictOnDelete();
            });
        }

        // Backfill unit_id from related security post.
        if (Schema::hasColumn('security_teams', 'security_post_id')) {
            DB::statement('UPDATE security_teams SET unit_id = (SELECT unit_id FROM security_posts WHERE security_posts.id = security_teams.security_post_id) WHERE unit_id IS NULL AND security_post_id IS NOT NULL');
        }

        $this->dropForeignIfExists('security_teams', 'security_teams_security_post_id_foreign', 'security_post_id');
        $this->dropUniqueIfExists('security_teams', 'security_teams_post_code_unique');
        $this->dropUniqueIfExists('security_teams', 'security_teams_post_name_unique');

        // Add new unique constraints by unit.
        $this->addUniqueIfMissing('security_teams', ['unit_id', 'code'], 'security_teams_unit_code_unique');
        $this->addUniqueIfMissing('security_teams', ['unit_id', 'name'], 'security_teams_unit_name_unique');

        if (Schema::hasColumn('security_teams', 'security_post_id')) {
            // MySQL requires no FK/index dependency; already dropped.
            Schema::table('security_teams', function (Blueprint $table) {
                $table->dropColumn('security_post_id');
            });
        }

        // Make unit_id required when possible (MySQL). Existing rows should be backfilled.
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql' && Schema::hasColumn('security_teams', 'unit_id')) {
            // Only tighten if no nulls remain.
            $nulls = DB::table('security_teams')->whereNull('unit_id')->count();
            if ($nulls === 0) {
                DB::statement('ALTER TABLE `security_teams` MODIFY `unit_id` BIGINT UNSIGNED NOT NULL');
            }
        }
    }

    public function down(): void
    {
        // Irreversible safely (would need post mapping).
    }

    private function dropForeignIfExists(string $table, string $foreignName, string $column): void
    {
        try {
            Schema::table($table, function (Blueprint $blueprint) use ($foreignName) {
                $blueprint->dropForeign($foreignName);
            });
            return;
        } catch (\Throwable $e) {
        }
        try {
            Schema::table($table, function (Blueprint $blueprint) use ($column) {
                $blueprint->dropForeign([$column]);
            });
        } catch (\Throwable $e) {
        }
    }

    private function dropUniqueIfExists(string $table, string $indexName): void
    {
        try {
            Schema::table($table, function (Blueprint $blueprint) use ($indexName) {
                $blueprint->dropUnique($indexName);
            });
        } catch (\Throwable $e) {
            // ignore
        }
    }

    private function addUniqueIfMissing(string $table, array $columns, string $name): void
    {
        try {
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $name) {
                $blueprint->unique($columns, $name);
            });
        } catch (\Throwable $e) {
            // ignore if exists
        }
    }
};
