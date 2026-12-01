<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Testimoni pelanggan (before/after) yang dikelola admin. Tampil di home &
 * halaman Club: bila lebih dari 3 entri aktif, storefront menjadikannya slider.
 * Dua foto per testimoni (before & after) disimpan di disk publik (WebP).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('testimonials', function (Blueprint $table) {
            $table->id();
            // Nama/handle pelanggan (mis. "fahrisetiawan").
            $table->string('author', 120);
            // Caption produk kecil di bawah foto (mis. "setelah rutin pakai ...").
            $table->string('product_caption', 200)->nullable();
            // Kutipan testimoni.
            $table->text('quote');
            // Foto before & after (disimpan WebP, rasio 3:4). Opsional dulu —
            // admin bisa seed teks lebih dahulu lalu mengunggah foto belakangan.
            $table->string('before_path')->nullable();
            $table->string('after_path')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('testimonials');
    }
};
