<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_planner_items', function (Blueprint $table): void {
            $table->string('post_time', 5)->nullable()->after('post_date');
        });
    }

    public function down(): void
    {
        Schema::table('content_planner_items', function (Blueprint $table): void {
            $table->dropColumn('post_time');
        });
    }
};
