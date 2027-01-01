<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        try {
            Schema::table('attendance_records', function (Blueprint $table) {
                $table->dropForeign('attendance_records_security_post_id_foreign');
            });
        } catch (\Throwable $e) {
            try {
                Schema::table('attendance_records', function (Blueprint $table) {
                    $table->dropForeign(['security_post_id']);
                });
            } catch (\Throwable $e2) {
            }
        }

        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE `attendance_records` MODIFY `security_post_id` BIGINT UNSIGNED NULL');
        } elseif ($driver !== 'sqlite') {
            DB::statement('ALTER TABLE attendance_records ALTER COLUMN security_post_id DROP NOT NULL');
        }

        try {
            Schema::table('attendance_records', function (Blueprint $table) {
                $table->foreign('security_post_id')
                    ->references('id')
                    ->on('security_posts')
                    ->nullOnDelete();
            });
        } catch (\Throwable $e) {
        }
    }

    public function down(): void
    {
        // Irreversible safely: existing day-off attendance rows may contain null.
    }
};
