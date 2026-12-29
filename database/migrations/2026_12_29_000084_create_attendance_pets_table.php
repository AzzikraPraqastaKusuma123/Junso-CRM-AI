<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel ringan hewan peliharaan disiplin (1 baris per karyawan).
 * Poin dan koin dihitung langsung dari attendance_records sehingga tidak menambah tabel log berat.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attendance_pets')) {
            return;
        }

        Schema::create('attendance_pets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('species', 20)->default('cat');
            $table->string('pet_name', 40)->default('Moci');
            $table->string('accessory', 20)->default('none');
            $table->json('unlocked_accessories')->nullable();
            $table->unsignedInteger('coins_spent')->default(0);
            $table->date('last_fed_date')->nullable();
            $table->unsignedSmallInteger('feed_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_pets');
    }
};
