<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Riwayat input Jadwal Host Live: siapa menambah, mengubah, atau menghapus, dan kapan. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_schedule_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 20);
            $table->string('summary', 255);
            $table->date('affected_date')->nullable()->index();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_schedule_logs');
    }
};
