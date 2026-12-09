<?php

use App\Services\CrmSettingsService;
use Illuminate\Database\Migrations\Migration;

/**
 * Kunci API (Shopee/TikTok/Gemini/Telegram/bridge) sebelumnya tersimpan polos di
 * tabel crm_settings. Migrasi ini mengenkripsinya dengan APP_KEY; nilainya tidak berubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(CrmSettingsService::class)->encryptStoredSecrets();
    }

    public function down(): void
    {
        // Sengaja tidak didekripsi kembali ke teks polos.
    }
};
