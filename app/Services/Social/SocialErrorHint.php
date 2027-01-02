<?php

namespace App\Services\Social;

/**
 * Menerjemahkan penolakan Meta dan Threads yang paling sering menjadi langkah perbaikan
 * berbahasa Indonesia, supaya petugas tahu apa yang harus dilakukan tanpa membaca pesan teknis.
 */
class SocialErrorHint
{
    public const APP_BLOCKED_HINT = 'Meta memblokir seluruh aplikasi Meta CRM, jadi Facebook, Instagram, dan Threads semuanya ditolak. Ini tidak bisa diperbaiki dari CRM. Login ke facebook.com dan developers.facebook.com dengan akun pemilik aplikasi, selesaikan permintaan Konfirmasi akun atau Confirm account bila muncul, lalu buka aplikasi CRM dan selesaikan semua peringatan di Alerts dan Dashboard, termasuk Data Use Checkup atau verifikasi akun developer bila diminta. Setelah itu klik Cek izin, lalu sambungkan ulang Meta dan Threads dari Setelan API di server hosting. Jangan membuat aplikasi baru, mengganti token, atau mengulang login berkali-kali sebelum peringatannya selesai. Selama blokir, CRM otomatis menjeda panggilan ke Meta supaya tidak diperparah.';

    /** Meta memblokir aplikasinya sendiri, bukan hanya satu izin atau satu akun. */
    public static function isAppBlocked(string $message): bool
    {
        $m = strtolower($message);

        return str_contains($m, 'api access blocked') || str_contains($m, 'cannot call api for app') || str_contains($m, '/5258005]');
    }

    /** Penolakan yang berarti sambungan perlu diperbaiki Administrator, bukan gangguan sesaat. */
    public static function isConnectionProblem(string $message): bool
    {
        $m = strtolower($message);

        return self::isAppBlocked($message)
            || preg_match('/\[(meta|threads) 190\b/', $m) === 1
            || str_contains($m, "impersonating a user's page")
            || str_contains($m, 'error validating access token')
            || str_contains($m, 'session has been invalidated')
            || str_contains($m, 'has not authorized application');
    }

    /** Langkah perbaikan untuk pesan error dari Meta atau Threads, atau null bila tidak dikenali. */
    public static function for(string $message): ?string
    {
        $m = strtolower($message);

        if (self::isAppBlocked($message)) {
            return self::APP_BLOCKED_HINT;
        }

        if (str_contains($m, "impersonating a user's page") || str_contains($m, 'impersonating a page')) {
            return 'Meta menolak token Halaman ini. Klik Cek izin Meta di Setelan API: bila aplikasi Meta diblokir, buka blokirnya dulu di developers.facebook.com. Bila tidak, sambungkan ulang Meta dari server hosting, klik Edit akses, centang Halaman dan akun Instagram Junso, lalu nyalakan semua izin.';
        }

        if (str_contains($m, 'session has been invalidated') || str_contains($m, 'session has expired') || str_contains($m, 'error validating access token') || str_contains($m, 'has not authorized application')) {
            return 'Login Meta sudah habis atau dicabut. Sambungkan ulang dari Setelan API di server hosting.';
        }

        if (str_contains($m, 'requires') && str_contains($m, 'permission')) {
            return 'Aplikasi Meta belum punya izin yang dibutuhkan. Sambungkan ulang dan nyalakan semua izin, atau tambahkan izin itu di dashboard Meta for Developers.';
        }

        return null;
    }

    /** Untuk tampilan: pesan error tersimpan ditambah langkah perbaikan, termasuk error lama. */
    public static function display(?string $message): ?string
    {
        if ($message === null || $message === '' || str_contains($message, ' Solusi: ')) {
            return $message;
        }

        return self::withHint($message);
    }

    /** Pesan asli ditambah langkah perbaikan bila dikenali. */
    public static function withHint(string $message): string
    {
        $hint = self::for($message);

        return $hint === null ? $message : $message.' Solusi: '.$hint;
    }
}
