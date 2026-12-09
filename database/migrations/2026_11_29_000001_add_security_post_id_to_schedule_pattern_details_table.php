<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('schedule_pattern_details', 'security_post_id')) {
            Schema::table('schedule_pattern_details', function (Blueprint $table) {
                $table->foreignId('security_post_id')
                    ->nullable()
                    ->after('shift_id')
                    ->constrained('security_posts')
                    ->restrictOnDelete();
                $table->index('security_post_id', 'schedule_pattern_details_post_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('schedule_pattern_details', 'security_post_id')) {
            Schema::table('schedule_pattern_details', function (Blueprint $table) {
                try { $table->dropForeign(['security_post_id']); } catch (\Throwable $e) {}
                try { $table->dropIndex('schedule_pattern_details_post_idx'); } catch (\Throwable $e) {}
                $table->dropColumn('security_post_id');
            });
        }
    }
};
