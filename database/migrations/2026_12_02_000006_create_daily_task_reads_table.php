<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_task_reads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('daily_task_id')->constrained('daily_tasks')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('last_read_message_id')->nullable();
            $table->timestamps();

            $table->unique(['daily_task_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_task_reads');
    }
};
