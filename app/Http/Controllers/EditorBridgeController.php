<?php

namespace App\Http\Controllers;

use App\Models\AiProductFact;
use App\Models\EditorAccessToken;
use App\Models\MasterSku;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Jembatan masuk ke Studio Editor AI (edit.junso.id).
 *
 * Alurnya seperti kode otorisasi: CRM membuat tiket acak sekali pakai yang berlaku 60 detik,
 * browser dibawa ke editor, lalu server editor menukar tiket itu ke CRM untuk mendapatkan data akun.
 * Tidak ada kunci rahasia bersama yang perlu diisi di kedua aplikasi.
 */
class EditorBridgeController extends Controller
{
    private const TICKET_TTL_SECONDS = 60;

    public function open(Request $request): Response
    {
        $ticket = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        Cache::put(self::cacheKey($ticket), (int) $request->user()->id, self::TICKET_TTL_SECONDS);

        $url = config('services.editor.url').'/masuk?ticket='.urlencode($ticket);

        // Tombol Produksi di Studio Editor dari Tim AI Marketing membawa nomor pekerjaan dan kontennya.
        $job = (int) $request->query('job', 0);
        $konten = (int) $request->query('k', 0);
        if ($job > 0 && $konten >= 0 && $konten <= 20) {
            $url .= '&next='.urlencode("/dari-tim-ai/{$job}/{$konten}");
        }

        return Inertia::location($url);
    }

    public function exchange(Request $request): JsonResponse
    {
        $ticket = (string) $request->input('ticket', '');
        if (strlen($ticket) < 40 || strlen($ticket) > 128) {
            return response()->json(['ok' => false, 'message' => 'Tiket tidak valid.'], 422);
        }

        $userId = Cache::pull(self::cacheKey($ticket));
        $user = $userId ? User::query()->find($userId) : null;
        if ($user === null || ! $user->is_active) {
            return response()->json(['ok' => false, 'message' => 'Tiket sudah dipakai, kedaluwarsa, atau akun tidak aktif.'], 401);
        }

        return response()->json([
            'ok' => true,
            'token' => EditorAccessToken::issue($user),
            'user' => [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'email' => (string) $user->email,
                'role' => $user->userRole()->value,
            ],
        ]);
    }

    /** Editor keluar: token akses dari editor itu langsung dimatikan. */
    public function revoke(Request $request): JsonResponse
    {
        $token = EditorAccessToken::resolve($request->bearerToken());
        $token?->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * Daftar produk ringkas untuk panel Produk CRM di editor.
     * Sengaja hemat: hanya kolom yang dipakai untuk konten, tanpa HPP, tanpa data pelanggan atau pesanan.
     */
    public function products(Request $request): JsonResponse
    {
        if (EditorAccessToken::resolve($request->bearerToken()) === null) {
            return response()->json(['ok' => false, 'message' => 'Sesi editor habis. Buka lagi dari CRM.'], 401);
        }

        $search = trim((string) $request->query('q', ''));
        $query = MasterSku::query()
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_substr($search, 0, 60)).'%';
                $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('product_name', 'like', $like));
            })
            ->orderByRaw('image_url is null')
            ->orderBy('name');

        $page = $query->paginate(24, ['id', 'sku', 'name', 'product_name', 'variant_name', 'category_name', 'image_url', 'price', 'stock_on_hand']);
        $factIds = AiProductFact::query()->whereIn('master_sku_id', $page->pluck('id'))->pluck('master_sku_id')->all();

        return response()->json([
            'ok' => true,
            'data' => $page->getCollection()->map(fn (MasterSku $p): array => [
                'id' => (int) $p->id,
                'sku' => (string) $p->sku,
                'name' => (string) $p->name,
                'variant' => $p->variant_name,
                'category' => $p->category_name,
                'image_url' => $p->image_url ?: null,
                'price' => (int) $p->price,
                'in_stock' => (int) $p->stock_on_hand > 0,
                'has_facts' => in_array($p->id, $factIds, true),
            ])->values(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }

    /** Satu produk beserta Fakta Produk AI-nya: BPOM, bahan, klaim resmi dan klaim terlarang. */
    public function product(Request $request, int $product): JsonResponse
    {
        if (EditorAccessToken::resolve($request->bearerToken()) === null) {
            return response()->json(['ok' => false, 'message' => 'Sesi editor habis. Buka lagi dari CRM.'], 401);
        }

        $p = MasterSku::query()->where('is_active', true)->findOrFail($product);
        $fact = AiProductFact::query()->where('master_sku_id', $p->id)->first();

        return response()->json([
            'ok' => true,
            'data' => [
                'id' => (int) $p->id,
                'sku' => (string) $p->sku,
                'name' => (string) $p->name,
                'variant' => $p->variant_name,
                'category' => $p->category_name,
                'image_url' => $p->image_url ?: null,
                'price' => (int) $p->price,
                'facts' => $fact === null ? null : [
                    'bpom' => $fact->bpom_number,
                    'ingredients' => $fact->ingredients,
                    'claims' => array_column($fact->officialClaims(), 'claim'),
                    'forbidden' => $fact->forbiddenClaims(),
                    'complete' => $fact->isComplete(),
                ],
            ],
        ]);
    }

    private static function cacheKey(string $ticket): string
    {
        return 'editor:ticket:'.hash('sha256', $ticket);
    }
}
