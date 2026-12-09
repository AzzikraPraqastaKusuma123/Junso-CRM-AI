<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Izin baru "Ubah formulir affiliate" (affiliate_forms.edit): Karyawan yang sudah ada
 * langsung diberi izin ini. Administrator bisa mencabutnya per user di menu Pengguna.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        foreach (DB::table('users')->where('role', 'karyawan')->pluck('id') as $userId) {
            $exists = DB::table('user_permissions')
                ->where('user_id', $userId)
                ->where('permission', 'affiliate_forms.edit')
                ->exists();
            if (! $exists) {
                DB::table('user_permissions')->insert([
                    'user_id' => $userId,
                    'permission' => 'affiliate_forms.edit',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('user_permissions')->where('permission', 'affiliate_forms.edit')->delete();
    }
};
