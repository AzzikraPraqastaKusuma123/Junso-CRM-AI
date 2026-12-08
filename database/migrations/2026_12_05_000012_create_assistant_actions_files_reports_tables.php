<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // File di chat asisten: unggahan pengguna & file buatan asisten (Excel/Word/CSV).
        Schema::create('assistant_files', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20); // upload | generated
            $table->string('path');
            $table->string('name', 200);
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->timestamps();
        });

        // Usulan aksi dari asisten. Tidak ada yang dijalankan sebelum pengguna menekan ACC.
        Schema::create('assistant_actions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 40); // send_note | review_task | report_admin
            $table->json('payload');
            $table->string('status', 20)->default('pending'); // pending | approved | cancelled | failed
            $table->json('result')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();
        });

        // Laporan masalah asisten ke Administrator.
        Schema::create('assistant_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('message');
            $table->json('transcript')->nullable();
            $table->string('page', 300)->nullable();
            $table->string('status', 20)->default('open'); // open | resolved
            $table->text('admin_note')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('user_seen_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_reports');
        Schema::dropIfExists('assistant_actions');
        Schema::dropIfExists('assistant_files');
    }
};
