<?php

use App\Enums\Permission;
use App\Enums\UserRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('permission', 40);
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'permission']);
        });

        Schema::create('access_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('permission', 40);
            $table->string('reason', 500)->nullable();
            $table->string('status', 16)->default('pending');
            $table->string('admin_note', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        Schema::create('activity_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('module', 40);
            $table->string('action', 80)->nullable();
            $table->text('message');
            // Versi tanpa angka keuangan untuk peran selain Owner (null = sama).
            $table->text('public_message')->nullable();
            $table->string('link', 300)->nullable();
            // Kosong = untuk semua pengguna; terisi = hanya pengguna/peran itu.
            $table->foreignId('target_user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('target_role', 20)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index('created_at');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('activity_seen_id')->default(0);
        });

        // Izin awal = hak yang sudah dipakai sebelum fitur ini ada.
        $now = now();
        foreach (DB::table('users')->get(['id', 'role']) as $user) {
            $role = UserRole::tryFrom((string) $user->role);
            if ($role === null) {
                continue;
            }
            foreach (Permission::legacyDefaults($role) as $permission) {
                DB::table('user_permissions')->insert([
                    'user_id' => $user->id,
                    'permission' => $permission->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('activity_seen_id');
        });
        Schema::dropIfExists('activity_events');
        Schema::dropIfExists('access_requests');
        Schema::dropIfExists('user_permissions');
    }
};
