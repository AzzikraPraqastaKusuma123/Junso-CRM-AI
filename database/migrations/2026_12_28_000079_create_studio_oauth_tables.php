<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Login OAuth untuk connector Claude ke Studio Editor AI.
| Akun Claude biasa menyambung lewat tombol Connect: pengguna masuk ke CRM lalu klik Izinkan.
| Semua kode dan token hanya disimpan sebagai hash SHA-256.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_oauth_clients', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('name', 120);
            $table->json('redirect_uris');
            $table->timestamps();
        });

        Schema::create('studio_oauth_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('code_hash', 64)->unique();
            $table->string('client_id', 64);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('redirect_uri');
            $table->string('code_challenge', 128);
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        Schema::create('studio_oauth_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('client_id', 64);
            $table->string('access_hash', 64)->unique();
            $table->timestamp('access_expires_at');
            $table->string('refresh_hash', 64)->unique();
            $table->string('previous_refresh_hash', 64)->nullable()->index();
            $table->timestamp('refresh_expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'refresh_expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_oauth_tokens');
        Schema::dropIfExists('studio_oauth_codes');
        Schema::dropIfExists('studio_oauth_clients');
    }
};
