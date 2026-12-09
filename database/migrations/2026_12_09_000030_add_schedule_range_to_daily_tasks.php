<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rentang jadwal NOT untuk tampilan Minggu Ini dan Timeline (Gantt).
 * NOT lama otomatis memakai tanggal yang sudah ada sebagai mulai dan selesai.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_tasks', function (Blueprint $table): void {
            $table->date('start_date')->nullable()->after('task_date');
            $table->date('end_date')->nullable()->after('start_date');
            $table->index(['start_date', 'end_date']);
        });

        DB::table('daily_tasks')
            ->whereNull('start_date')
            ->update([
                'start_date' => DB::raw('task_date'),
                'end_date' => DB::raw('task_date'),
            ]);
    }

    public function down(): void
    {
        Schema::table('daily_tasks', function (Blueprint $table): void {
            $table->dropIndex(['start_date', 'end_date']);
            $table->dropColumn(['start_date', 'end_date']);
        });
    }
};
