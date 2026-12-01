<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Halaman statis kustom yang dikelola admin (CMS sederhana). Terpisah dari
 * halaman informasi hardcoded (Shop\PageController) — ini bisa ditambah admin
 * dengan URL kustom di root (mis. /daftar, /kebijakan-kami) dan tidak muncul
 * di navigasi. Konten disusun dari blok terstruktur (heading/paragraf/gambar/
 * tombol) yang disimpan sebagai JSON.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pages', function (Blueprint $table) {
            $table->id();
            $table->string('title', 150);
            $table->string('slug', 150)->unique();
            // Banner image opsional (disimpan di disk publik, dioptimasi WebP).
            $table->string('banner_path')->nullable();
            // Blok konten terstruktur: [{type, ...}] — lihat PageService.
            $table->json('blocks');
            $table->string('meta_title')->nullable();
            $table->string('meta_description', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pages');
    }
};
