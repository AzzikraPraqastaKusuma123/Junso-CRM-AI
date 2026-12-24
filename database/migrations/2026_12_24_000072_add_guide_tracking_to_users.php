<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Pusat Panduan: catatan per akun kapan penjelasan otomatis sudah tampil.
| - guide_welcome_at kosong berarti akun baru, penjelasan lengkap tampil sekali saat login pertama.
| - guide_release_seen berisi versi "Yang baru" terakhir yang sudah tampil; versi baru tampil sekali ke semua akun.
| Akun yang sudah ada dianggap sudah kenal aplikasi, jadi hanya melihat penjelasan versi baru.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('guide_welcome_at')->nullable();
            $table->string('guide_release_seen', 40)->nullable();
        });

        DB::table('users')->whereNull('guide_welcome_at')->update(['guide_welcome_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['guide_welcome_at', 'guide_release_seen']);
        });
    }
};
