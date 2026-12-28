<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Studio Editor AI di dalam CRM: proyek video dan kunci connector Claude Desktop.
     * Hanya tabel baru. File video mentah tetap di browser komputer pengguna, bukan di hosting.
     */
    public function up(): void
    {
        // Token jembatan untuk editor terpisah tidak dipakai lagi sejak Studio ada di dalam CRM.
        Schema::dropIfExists('editor_access_tokens');

        Schema::create('studio_projects', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('aspect', 8)->default('9:16');
            // Susunan proyek: lapisan, klip, teks, dan daftar media.
            $table->longText('data')->nullable();
            // Asal proyek, misalnya skrip Tim AI Marketing: adegan, caption, dan produk.
            $table->longText('meta')->nullable();
            $table->unsignedBigInteger('crm_job_id')->nullable();
            $table->unsignedTinyInteger('crm_konten')->nullable();
            $table->decimal('duration', 8, 2)->default(0);
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
            $table->index(['user_id', 'updated_at']);
            $table->index(['user_id', 'crm_job_id', 'crm_konten']);
        });

        // Satu kunci per akun. Hanya hash-nya yang disimpan; kunci asli tampil sekali saat dibuat.
        Schema::create('studio_claude_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('key_hash', 64)->unique();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_claude_keys');
        Schema::dropIfExists('studio_projects');
    }
};
