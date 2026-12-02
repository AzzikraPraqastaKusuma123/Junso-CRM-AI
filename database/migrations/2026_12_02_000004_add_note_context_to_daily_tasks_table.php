<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_tasks', function (Blueprint $table): void {
            $table->boolean('is_pinned_note')->default(false)->index()->after('due_time');
            $table->string('source_path', 255)->nullable()->after('is_pinned_note');
            $table->string('source_label', 120)->nullable()->after('source_path');
        });
    }

    public function down(): void
    {
        Schema::table('daily_tasks', function (Blueprint $table): void {
            $table->dropColumn(['is_pinned_note', 'source_path', 'source_label']);
        });
    }
};
