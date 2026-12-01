<?php

use Database\Seeders\VoucherSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Lewati di environment testing agar unit/feature test tetap bersih dan cepat
        if (app()->environment('testing')) {
            return;
        }

        if (! class_exists(VoucherSeeder::class)) {
            require_once database_path('seeders/VoucherSeeder.php');
        }

        (new VoucherSeeder)->run();
    }

    public function down(): void
    {
        // Data awal tidak dihapus otomatis saat rollback demi menjaga riwayat
    }
};
