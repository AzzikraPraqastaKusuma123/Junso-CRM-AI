<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Meta hanya menyimpan satu persetujuan per akun Facebook per aplikasi. Login dari CRM lokal
 * dengan aplikasi Meta yang sama menimpa pilihan Halaman dan izin di hosting, sehingga
 * posting otomatis di hosting gagal. Di server lokal, login harus dikonfirmasi lebih dulu.
 */
class LocalConnectGuard
{
    public static function blocks(Request $request): bool
    {
        if (PlatformCallGuard::active()) {
            return true;
        }

        return app()->environment('local') && ! $request->boolean('confirm_local');
    }

    public static function message(string $platform): string
    {
        if (PlatformCallGuard::active()) {
            return "Ini CRM lokal, bukan hosting. Menyambungkan {$platform} dari sini ditolak supaya sambungan di crm.junso.id tidak tertimpa. Sambungkan dari crm.junso.id, atau isi CRM_BLOCK_PLATFORM_API=false di .env lokal bila memakai aplikasi uji terpisah.";
        }

        return "Ini CRM lokal, bukan hosting. Menyambungkan {$platform} di sini dengan aplikasi Meta yang sama akan menimpa pilihan Halaman dan izin di crm.junso.id, sehingga posting otomatis di hosting gagal. Sambungkan dari crm.junso.id, atau pakai aplikasi Meta terpisah untuk lokal lalu klik tombol sambungkan di Setelan API dan setujui peringatannya.";
    }
}
