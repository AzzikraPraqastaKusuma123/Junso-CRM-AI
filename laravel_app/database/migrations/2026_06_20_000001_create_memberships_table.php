<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memberships', function (Blueprint $table) {
            $table->id();
            // Satu keanggotaan per akun (tier VIP opsional di atas akun biasa).
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();

            // Nomor & tipe kartu. member_no diisi saat admin mengaktifkan.
            $table->string('member_no')->nullable()->unique();
            $table->string('tier')->default('VIP');

            // pending → active → expired ; atau pending → rejected
            $table->string('status')->default('pending');

            // Kontak & alamat untuk pengiriman benefit (wajib di form).
            $table->string('phone');
            $table->text('address');

            // Data survei — semua opsional.
            $table->string('skin_type')->nullable();
            $table->json('goals')->nullable();
            $table->string('interest')->nullable();
            $table->date('birthdate')->nullable();

            // Masa berlaku diisi saat aktivasi (started_at .. expires_at).
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('expires_at')->nullable();

            // Jejak aktivasi/penolakan oleh admin.
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('admin_note')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memberships');
    }
};
