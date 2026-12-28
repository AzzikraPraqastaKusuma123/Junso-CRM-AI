<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tulisan yang wajib terbaca AI di foto absen, misalnya plang "PT Bangun Prima Makmur". */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('attendance_locations', 'required_text')) {
            return;
        }
        Schema::table('attendance_locations', function (Blueprint $table): void {
            $table->string('required_text', 120)->nullable()->after('required_visual_marker');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('attendance_locations', 'required_text')) {
            Schema::table('attendance_locations', function (Blueprint $table): void {
                $table->dropColumn('required_text');
            });
        }
    }
};
