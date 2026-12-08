<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ringkasan mingguan NOT & chat (dibuat otomatis tiap Senin, disimpan permanen).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weekly_recaps', function (Blueprint $table): void {
            $table->id();
            $table->date('week_start')->unique();
            $table->date('week_end');
            $table->text('summary');
            $table->json('facts');
            $table->string('engine', 20)->default('rules');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weekly_recaps');
    }
};
