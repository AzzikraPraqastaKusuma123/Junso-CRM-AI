<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_tasks', function (Blueprint $table): void {
            $table->string('start_time', 8)->nullable()->after('due_time');
        });
    }

    public function down(): void
    {
        Schema::table('daily_tasks', function (Blueprint $table): void {
            $table->dropColumn('start_time');
        });
    }
};
