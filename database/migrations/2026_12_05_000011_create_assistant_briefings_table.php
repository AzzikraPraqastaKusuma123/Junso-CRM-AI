<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Update harian asisten: satu ringkasan per peran per tanggal (WIB).
        Schema::create('assistant_briefings', function (Blueprint $table): void {
            $table->id();
            $table->string('role', 20);
            $table->date('briefing_date');
            $table->text('reply');
            $table->json('blocks')->nullable();
            $table->json('suggestions')->nullable();
            $table->string('engine', 20)->default('rules');
            $table->timestamps();

            $table->unique(['role', 'briefing_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_briefings');
    }
};
