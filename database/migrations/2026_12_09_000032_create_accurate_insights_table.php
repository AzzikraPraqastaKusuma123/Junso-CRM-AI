<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hasil analisis AI atas data impor Accurate. Disimpan supaya Owner bisa
 * membuka ulang tanpa memanggil AI lagi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accurate_insights', function (Blueprint $table): void {
            $table->id();
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->string('period_label', 60);
            $table->json('facts');
            $table->longText('content');
            $table->string('model', 80)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accurate_insights');
    }
};
