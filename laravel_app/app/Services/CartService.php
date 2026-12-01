<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Cart guest disimpan di session, cart member di DB; saat login keduanya
 * di-merge — qty dijumlah, dibatasi stok (docs/business-rules.md §2).
 *
 * Hanya variant_id + qty yang disimpan. Harga SELALU di-resolve dari DB
 * saat dibaca — jangan pernah menyimpan harga di cart.
 */
class CartService
{
    private const SESSION_KEY = 'cart';

    public function __construct(private Request $request) {}

    public function add(ProductVariant $variant, int $qty): void
    {
        $this->assertAvailable($variant);

        $current = $this->rawItems()[$variant->id] ?? 0;
        $this->put($variant->id, min($current + $qty, $variant->stock));
    }

    public function updateQty(ProductVariant $variant, int $qty): void
    {
        $this->assertAvailable($variant);

        $this->put($variant->id, min($qty, $variant->stock));
    }

    public function remove(ProductVariant $variant): void
    {
        $this->forget($variant->id);
    }

    /**
     * Merge cart session (guest) ke cart DB milik user — dipanggil saat
     * login/registrasi via listener event Login.
     */
    public function mergeSessionIntoUser(User $user): void
    {
        $sessionItems = $this->request->session()->get(self::SESSION_KEY, []);

        if ($sessionItems === []) {
            return;
        }

        $cart = Cart::query()->firstOrCreate(['user_id' => $user->id]);

        foreach ($sessionItems as $variantId => $qty) {
            $variant = ProductVariant::query()->find((int) $variantId);

            if ($variant === null || ! $variant->is_active || $variant->stock < 1) {
                continue;
            }

            $item = $cart->items()->firstOrNew(['product_variant_id' => $variant->id]);
            $item->qty = min(($item->qty ?? 0) + $qty, $variant->stock);
            $item->save();
        }

        $this->request->session()->forget(self::SESSION_KEY);
    }

    /**
     * Item cart ter-resolve dari DB: harga & stok selalu segar. Varian yang
     * sudah tidak tersedia (nonaktif/terhapus) dibuang otomatis.
     *
     * @return array<int, array{variant_id: int, product_name: string, variant_name: string|null, slug: string, price: int, qty: int, stock: int, line_total: int, image: array{url: string, alt: string|null}|null}>
     */
    public function items(): array
    {
        $raw = $this->rawItems();

        if ($raw === []) {
            return [];
        }

        $variants = ProductVariant::query()
            ->whereIn('id', array_keys($raw))
            ->where('is_active', true)
            ->whereHas('product', fn ($query) => $query->where('is_active', true))
            ->with('product.images')
            ->get();

        foreach (array_diff(array_keys($raw), $variants->modelKeys()) as $unavailableId) {
            $this->forget((int) $unavailableId);
        }

        return $variants
            ->map(fn (ProductVariant $variant) => $this->resolveItem($variant, $raw[$variant->id]))
            ->values()
            ->all();
    }

    /**
     * @return array{variant_id: int, product_name: string, variant_name: string|null, slug: string, price: int, qty: int, stock: int, line_total: int, image: array{url: string, alt: string|null}|null}
     */
    private function resolveItem(ProductVariant $variant, int $qty): array
    {
        $image = $variant->product->images->first();

        return [
            'variant_id' => $variant->id,
            'product_name' => $variant->product->name,
            'variant_name' => $variant->name,
            'slug' => $variant->product->slug,
            'price' => $variant->price,
            'qty' => $qty,
            'stock' => $variant->stock,
            'line_total' => $variant->price * $qty,
            'image' => $image === null ? null : [
                'url' => Storage::disk('public')->url($image->path),
                'alt' => $image->alt,
            ],
        ];
    }

    /**
     * Pasangan variant_id => qty saat ini (session guest / DB member) — dipakai
     * checkout. Validasi ketersediaan & penguncian stok dilakukan OrderService
     * di dalam transaksi, jadi di sini sengaja tidak difilter.
     *
     * @return array<int, int>
     */
    public function quantities(): array
    {
        return $this->rawItems();
    }

    /**
     * Berat total cart (gram) = Σ(weight_grams × qty). Untuk hitung ongkir.
     */
    public function totalWeightGrams(): int
    {
        $raw = $this->rawItems();

        if ($raw === []) {
            return 0;
        }

        return (int) ProductVariant::query()
            ->whereIn('id', array_keys($raw))
            ->get()
            ->sum(fn (ProductVariant $variant): int => $variant->weight_grams * ($raw[$variant->id] ?? 0));
    }

    /**
     * Kosongkan cart — dipanggil setelah pesanan berhasil dibuat.
     */
    public function clear(): void
    {
        $user = $this->user();

        if ($user !== null) {
            $this->userCart($user)?->items()->delete();

            return;
        }

        $this->request->session()->forget(self::SESSION_KEY);
    }

    /**
     * Bentuk data untuk shared prop Inertia (drawer di semua halaman).
     *
     * @return array{items: array<int, array<string, mixed>>, count: int, subtotal: int}
     */
    public function toArray(): array
    {
        $items = $this->items();

        return [
            'items' => $items,
            'count' => (int) array_sum(array_column($items, 'qty')),
            'subtotal' => (int) array_sum(array_column($items, 'line_total')),
        ];
    }

    private function assertAvailable(ProductVariant $variant): void
    {
        if (! $variant->is_active || ! $variant->product->is_active) {
            throw ValidationException::withMessages([
                'product_variant_id' => 'Produk ini sudah tidak tersedia.',
            ]);
        }

        if ($variant->stock < 1) {
            throw ValidationException::withMessages([
                'qty' => 'Stok produk ini sedang habis.',
            ]);
        }
    }

    private function user(): ?User
    {
        $user = $this->request->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * @return array<int, int> variant_id => qty
     */
    private function rawItems(): array
    {
        $user = $this->user();

        if ($user !== null) {
            // Query langsung (bukan properti relasi) agar tidak men-cache
            // relasi "cart" null pada instance User di tengah request
            return $this->userCart($user)?->items()->pluck('qty', 'product_variant_id')->all() ?? [];
        }

        return $this->request->session()->get(self::SESSION_KEY, []);
    }

    private function userCart(User $user): ?Cart
    {
        return Cart::query()->where('user_id', $user->id)->first();
    }

    private function put(int $variantId, int $qty): void
    {
        if ($qty < 1) {
            $this->forget($variantId);

            return;
        }

        $user = $this->user();

        if ($user !== null) {
            $cart = Cart::query()->firstOrCreate(['user_id' => $user->id]);
            $cart->items()->updateOrCreate(
                ['product_variant_id' => $variantId],
                ['qty' => $qty]
            );

            return;
        }

        $items = $this->request->session()->get(self::SESSION_KEY, []);
        $items[$variantId] = $qty;
        $this->request->session()->put(self::SESSION_KEY, $items);
    }

    private function forget(int $variantId): void
    {
        $user = $this->user();

        if ($user !== null) {
            $this->userCart($user)?->items()->where('product_variant_id', $variantId)->delete();

            return;
        }

        $items = $this->request->session()->get(self::SESSION_KEY, []);
        unset($items[$variantId]);
        $this->request->session()->put(self::SESSION_KEY, $items);
    }
}
