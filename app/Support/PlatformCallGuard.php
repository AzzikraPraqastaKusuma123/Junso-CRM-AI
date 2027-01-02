<?php

namespace App\Support;

use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\ConnectionException;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * CRM lokal memakai salinan database hosting, termasuk token asli perusahaan. Tanpa pengaman,
 * membuka CRM lokal bisa memperbarui token Shopee yang hanya sekali pakai, memposting ke akun
 * resmi, mengirim WhatsApp ke pelanggan, atau mengubah stok toko. Pengaman ini menolak panggilan
 * ke akun perusahaan dari server lokal, kecuali CRM_BLOCK_PLATFORM_API=false di .env lokal.
 */
class PlatformCallGuard
{
    /**
     * Alamat yang memakai akun atau token perusahaan. Kunci adalah akhiran host,
     * nilai adalah awalan path yang ditolak; kosong berarti semua path.
     *
     * @var array<string, string>
     */
    public const BLOCKED = [
        'graph.facebook.com' => '',
        'rupload.facebook.com' => '',
        'graph.instagram.com' => '',
        'graph.threads.net' => '',
        'open.tiktokapis.com' => '',
        'business-api.tiktok.com' => '',
        'open-api.tiktokglobalshop.com' => '',
        'auth.tiktok-shops.com' => '',
        'services.tiktokshop.com' => '',
        'partner.shopeemobile.com' => '',
        'partner.test-stable.shopeemobile.com' => '',
        'accurate.id' => '',
        'sheets.googleapis.com' => '',
        'oauth2.googleapis.com' => '',
        'wablas.com' => '',
        'api.fonnte.com' => '',
        'api.telegram.org' => '',
        'api.biteship.com' => '',
        'fcm.googleapis.com' => '',
        'push.services.mozilla.com' => '',
        'notify.windows.com' => '',
        'push.apple.com' => '',
        'junso.id' => '/api/',
    ];

    public static function active(): bool
    {
        return (bool) config('services.platform_guard.enabled');
    }

    public static function blocks(string $host, string $path = '/'): bool
    {
        if (! self::active()) {
            return false;
        }

        $host = strtolower(trim($host, '.'));
        foreach (self::BLOCKED as $suffix => $prefix) {
            if (($host === $suffix || str_ends_with($host, '.'.$suffix)) && ($prefix === '' || str_starts_with($path, $prefix))) {
                return true;
            }
        }

        return false;
    }

    public static function message(string $host = ''): string
    {
        $target = $host !== '' ? " ke {$host}" : '';

        return "Server lokal tidak memanggil akun perusahaan{$target} supaya token, posting, stok, dan pesan di crm.junso.id tidak terganggu. Jalankan dari crm.junso.id, atau isi CRM_BLOCK_PLATFORM_API=false di .env lokal bila memakai akun uji terpisah.";
    }

    /**
     * Syarat coba ulang untuk Http::retry: hanya koneksi yang benar-benar putus,
     * bukan panggilan yang sengaja ditolak pengaman lokal.
     */
    public static function shouldRetry(Throwable $e): bool
    {
        if (! $e instanceof ConnectionException) {
            return false;
        }
        for ($prev = $e->getPrevious(); $prev !== null; $prev = $prev->getPrevious()) {
            if ($prev instanceof PlatformCallBlocked) {
                return false;
            }
        }

        return true;
    }

    /**
     * Middleware Guzzle untuk Http::globalMiddleware. Panggilan yang ditolak dianggap koneksi gagal,
     * sehingga tidak ada token yang ditandai rusak dan tidak ada data yang berubah.
     */
    public static function middleware(): callable
    {
        return static fn (callable $handler): callable => static function (RequestInterface $request, array $options) use ($handler) {
            $uri = $request->getUri();
            if (self::blocks($uri->getHost(), $uri->getPath() ?: '/')) {
                return Create::rejectionFor(new PlatformCallBlocked(self::message($uri->getHost()), $request));
            }

            return $handler($request, $options);
        };
    }
}
