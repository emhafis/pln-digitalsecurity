<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('schedules', 'security_post_id')) {
            Schema::table('schedules', function (Blueprint $table) {
                $table->foreignId('security_post_id')
                    ->nullable()
                    ->after('shift_id')
                    ->constrained('security_posts')
                    ->restrictOnDelete();
                $table->index('security_post_id', 'schedules_security_post_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('schedules', 'security_post_id')) {
            Schema::table('schedules', function (Blueprint $table) {
                try { $table->dropForeign(['security_post_id']); } catch (\Throwable $e) {}
                try { $table->dropIndex('schedules_security_post_idx'); } catch (\Throwable $e) {}
                $table->dropColumn('security_post_id');
            });
        }
    }
};
