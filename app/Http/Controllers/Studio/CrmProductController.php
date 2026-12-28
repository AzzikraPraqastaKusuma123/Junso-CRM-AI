<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Services\Studio\StudioCrm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Produk CRM untuk panel Produk di Studio Editor AI, dibaca langsung dari database.
 * Hasil disimpan sementara 10 menit supaya panel tetap cepat.
 */
class CrmProductController extends Controller
{
    private const CACHE_SECONDS = 600;

    private const MAX_IMAGE_BYTES = 8 * 1024 * 1024;

    private const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    public function index(Request $request, StudioCrm $crm): JsonResponse
    {
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 60);
        $page = max(1, min(100, (int) $request->query('page', 1)));

        return response()->json(Cache::remember('studio:produk:'.sha1($q.'|'.$page), self::CACHE_SECONDS, fn () => $crm->products($q, $page)));
    }

    public function show(int $product, StudioCrm $crm): JsonResponse
    {
        return response()->json(Cache::remember('studio:produk:detail:'.$product, self::CACHE_SECONDS, fn () => $crm->product($product)));
    }

    /**
     * Foto produk disajikan dari alamat CRM sendiri.
     * Tanpa ini, foto dari domain lain mengotori kanvas dan ekspor MP4 gagal.
     * Hanya host yang diizinkan yang bisa diambil, tanpa ikut pengalihan, dan hanya file gambar biasa.
     */
    public function image(Request $request): Response
    {
        $url = (string) $request->query('u', '');
        if (! self::allowedImageUrl($url)) {
            abort(404);
        }

        $name = 'studio-gambar/'.hash('sha256', $url);
        $disk = Storage::disk('local');
        if (! $disk->exists($name.'.type')) {
            try {
                $response = Http::withOptions(['allow_redirects' => false])->timeout(15)->get($url);
            } catch (Throwable) {
                abort(502, 'Foto produk tidak bisa diambil.');
            }
            $type = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
            $body = $response->body();
            if (! $response->successful() || ! isset(self::IMAGE_TYPES[$type]) || strlen($body) === 0 || strlen($body) > self::MAX_IMAGE_BYTES) {
                abort(404);
            }
            $disk->put($name, $body);
            $disk->put($name.'.type', $type);
        }

        return response()->file($disk->path($name), [
            'Content-Type' => trim((string) $disk->get($name.'.type')),
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function allowedImageUrl(string $url): bool
    {
        if (strlen($url) > 500 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }

        return $scheme === 'https' && in_array($host, (array) config('services.studio.image_hosts'), true);
    }
}
