<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Token akses Studio Editor AI per pengguna. Dibuat otomatis saat masuk dari CRM,
     * hanya hash-nya yang disimpan, kedaluwarsa 30 hari, dan ikut mati bila akun dinonaktifkan.
     */
    public function up(): void
    {
        Schema::create('editor_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('editor_access_tokens');
    }
};
