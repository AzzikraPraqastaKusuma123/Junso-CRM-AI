<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SS profil TikTok affiliate yang diisi tim dari jendela Edit Data Affiliate.
 * Isinya daftar file gambar: id, path, nama, ukuran, pengunggah, waktu unggah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_submissions', function (Blueprint $table): void {
            $table->json('tiktok_screenshots')->nullable()->after('tiktok_verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('affiliate_submissions', function (Blueprint $table): void {
            $table->dropColumn('tiktok_screenshots');
        });
    }
};
