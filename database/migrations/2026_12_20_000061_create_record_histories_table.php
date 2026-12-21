<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Riwayat per baris data: siapa membuat, mengubah, dan menghapus. */
    public function up(): void
    {
        Schema::create('record_histories', function (Blueprint $table): void {
            $table->id();
            $table->string('auditable_type', 40);
            $table->unsignedBigInteger('auditable_id');
            $table->string('label', 200)->nullable();
            $table->string('event', 10);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            // Nama disimpan agar tetap terbaca walau akunnya dihapus.
            $table->string('actor_name', 120)->nullable();
            $table->string('route', 80)->nullable();
            $table->json('changes')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['auditable_type', 'auditable_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('record_histories');
    }
};
