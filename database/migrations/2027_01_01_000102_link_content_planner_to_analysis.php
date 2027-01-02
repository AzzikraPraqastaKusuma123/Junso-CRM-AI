<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jadwal Konten NOT tersambung ke konten yang tayang dan ke Analisis Link:
 * link postingan bisa terisi sendiri, lalu AI menilai hasilnya dibanding rencana.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_planner_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('content_planner_items', 'content_post_id')) {
                $table->foreignId('content_post_id')->nullable()->after('post_link')->constrained('content_posts')->nullOnDelete();
            }
            if (! Schema::hasColumn('content_planner_items', 'link_source')) {
                // manual = diisi orang, upload = dari Upload Konten, auto = dicocokkan otomatis.
                $table->string('link_source', 20)->nullable()->after('content_post_id');
            }
        });

        Schema::table('content_link_analyses', function (Blueprint $table): void {
            if (! Schema::hasColumn('content_link_analyses', 'content_planner_item_id')) {
                $table->foreignId('content_planner_item_id')->nullable()->after('content_post_id')->constrained('content_planner_items')->nullOnDelete();
            }
            if (! Schema::hasColumn('content_link_analyses', 'auto')) {
                // Analisis otomatis 24 jam setelah tayang tidak memakai jatah harian orang.
                $table->boolean('auto')->default(false)->after('content_planner_item_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('content_link_analyses', function (Blueprint $table): void {
            if (Schema::hasColumn('content_link_analyses', 'content_planner_item_id')) {
                $table->dropConstrainedForeignId('content_planner_item_id');
            }
            if (Schema::hasColumn('content_link_analyses', 'auto')) {
                $table->dropColumn('auto');
            }
        });
        Schema::table('content_planner_items', function (Blueprint $table): void {
            if (Schema::hasColumn('content_planner_items', 'content_post_id')) {
                $table->dropConstrainedForeignId('content_post_id');
            }
            if (Schema::hasColumn('content_planner_items', 'link_source')) {
                $table->dropColumn('link_source');
            }
        });
    }
};
