<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Throwable;

/**
 * Catatan perubahan data untuk lonceng notifikasi. Setiap perubahan oleh
 * pengguna dikirim ke semua pengguna lain; angka keuangan disamarkan untuk
 * peran selain Owner lewat public_message.
 */
class ActivityService
{
    /**
     * Rute yang mengubah data → [modul, tautan, uraian bawaan, rahasia keuangan?].
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3?: bool, 4?: string}>
     */
    public const ROUTES = [
        'inventory.skus.store' => ['Produk', '/inventory', 'Menambah produk baru'],
        'inventory.skus.update' => ['Produk', '/inventory', 'Mengubah data produk'],
        'inventory.accurate.import' => ['Produk', '/inventory', 'Mengimpor data produk dari Accurate'],
        'inventory.listings.store' => ['Produk', '/inventory', 'Menautkan produk ke toko online'],
        'inventory.listings.toggle' => ['Produk', '/inventory', 'Mengubah sinkron stok toko online'],
        'inventory.skus.adjust' => ['Stok', '/inventory', 'Mengoreksi stok'],
        'inventory.skus.push' => ['Stok', '/inventory', 'Mengirim stok ke toko online'],
        'inventory.push-all-web' => ['Stok', '/inventory', 'Mengirim semua stok ke website'],
        'inventory.storefront.listings.stock' => ['Toko Online', '/inventory?tab=toko', 'Memperbarui stok listing toko online'],
        'inventory.storefront.listings.price' => ['Toko Online', '/inventory?tab=toko', 'Memperbarui harga produk toko online'],
        'inventory.storefront.promotions.store' => ['Promo', '/inventory?tab=toko', 'Membuat promo toko online'],
        'inventory.storefront.promotions.push' => ['Promo', '/inventory?tab=toko', 'Mengirim promo ke toko online'],
        'inventory.storefront.promotions.end' => ['Promo', '/inventory?tab=toko', 'Mengakhiri promo toko online'],
        'orders.ship' => ['Pesanan', '/orders', 'Memproses pengiriman pesanan'],
        'orders.sync-all' => ['Pesanan', '/orders', 'Menyinkronkan pesanan'],
        'orders.manual.store' => ['Pesanan', '/orders', 'Menambah pesanan manual'],
        'orders.import-csv' => ['Pesanan', '/orders', 'Mengimpor pesanan dari CSV'],
        'orders.channels.link-skus' => ['Pesanan', '/orders', 'Menautkan SKU pesanan'],
        'warehouse.po.store' => ['Gudang', '/warehouse', 'Membuat Purchase Order'],
        'warehouse.po.cancel' => ['Gudang', '/warehouse', 'Membatalkan Purchase Order'],
        'warehouse.po.receive' => ['Gudang', '/warehouse', 'Menerima barang PO'],
        'warehouse.opname.store' => ['Gudang', '/warehouse', 'Membuat sesi stok opname'],
        'warehouse.opname.submit' => ['Gudang', '/warehouse', 'Menyetor hasil stok opname'],
        'warehouse.opname.approve' => ['Gudang', '/warehouse', 'Menyetujui stok opname'],
        'sales-analytics.import' => ['Live dan Konten', '/sales-analytics', 'Mengimpor data Live/konten'],
        'sales-analytics.sync-live' => ['Live dan Konten', '/sales-analytics', 'Menyinkronkan data Live'],
        'sales-analytics.live.store' => ['Live dan Konten', '/sales-analytics', 'Mencatat sesi Live'],
        'sales-analytics.live.update' => ['Live dan Konten', '/sales-analytics', 'Mengubah sesi Live'],
        'sales-analytics.live.destroy' => ['Live dan Konten', '/sales-analytics', 'Menghapus sesi Live'],
        'sales-analytics.content.store' => ['Live dan Konten', '/sales-analytics', 'Mencatat konten'],
        'sales-analytics.content.update' => ['Live dan Konten', '/sales-analytics', 'Mengubah konten'],
        'sales-analytics.content.destroy' => ['Live dan Konten', '/sales-analytics', 'Menghapus konten'],
        'sales-analytics.tasks.store' => ['NOT', '/tasks', 'Membuat NOT dari analisis'],
        'finance.expenses.store' => ['Keuangan', '/finance', 'Mencatat biaya', true, 'Memperbarui data keuangan'],
        'finance.expenses.destroy' => ['Keuangan', '/finance', 'Menghapus catatan biaya', true, 'Memperbarui data keuangan'],
        'finance.sku-costs.update' => ['Keuangan', '/finance', 'Mengubah HPP produk', true, 'Memperbarui HPP produk'],
        'tasks.store' => ['NOT', '/tasks', 'Membuat NOT baru'],
        'tasks.status' => ['NOT', '/tasks', 'Mengubah status NOT'],
        'tasks.destroy' => ['NOT', '/tasks', 'Menghapus NOT'],
        'tasks.repeat-today' => ['NOT', '/tasks', 'Mengulang NOT untuk hari ini'],
        'customers.recalculate-rfm' => ['Pelanggan', '/customers', 'Menghitung ulang segmen pelanggan'],
        'settings.update' => ['Setelan', '/settings', 'Memperbarui Setelan API'],
        'channels.update' => ['Toko Online', '/channels', 'Mengubah setelan toko online'],
        'channels.push-stock' => ['Stok', '/channels', 'Mengirim stok ke toko online'],
        'assistant.actions.approve' => ['Asisten', '/tasks', 'Menjalankan usulan asisten'],
        'ai-marketing.brand.update' => ['Tim AI Marketing', '/ai-marketing', 'Memperbarui profil brand Tim AI Marketing'],
        'ai-marketing.products.update' => ['Tim AI Marketing', '/ai-marketing', 'Memperbarui data klaim produk'],
        'ai-marketing.settings.update' => ['Tim AI Marketing', '/ai-marketing', 'Memperbarui pengaturan Tim AI Marketing'],
    ];

    /** Akun tim hanya diberitahukan ke Administrator lain. */
    private const ADMIN_ONLY = ['users.store', 'users.update', 'users.destroy', 'users.reset-password'];

    public function record(
        ?User $actor,
        string $module,
        string $message,
        ?string $publicMessage = null,
        ?string $link = null,
        ?User $targetUser = null,
        ?UserRole $targetRole = null,
        ?string $action = null,
    ): ?ActivityEvent {
        try {
            return ActivityEvent::query()->create([
                'actor_id' => $actor?->id,
                'module' => $module,
                'action' => $action,
                'message' => mb_substr($message, 0, 1000),
                'public_message' => $publicMessage !== null ? mb_substr($publicMessage, 0, 1000) : null,
                'link' => $link,
                'target_user_id' => $targetUser?->id,
                'target_role' => $targetRole?->value,
            ]);
        } catch (Throwable) {
            return null; // Notifikasi tidak boleh menggagalkan perubahan datanya.
        }
    }

    /** Dipanggil middleware setelah permintaan ubah data berhasil. */
    public function recordFromRequest(Request $request): void
    {
        $user = $request->user();
        $name = $request->route()?->getName();
        if ($user === null || $name === null || $request->attributes->get('activity_skip') === true) {
            return;
        }

        if (in_array($name, self::ADMIN_ONLY, true)) {
            $this->record($user, 'Akun Tim', $this->describe($request, 'Memperbarui akun tim'), null, '/users', null, UserRole::Administrator, $name);

            return;
        }

        $meta = self::ROUTES[$name] ?? null;
        if ($meta === null) {
            return;
        }

        [$module, $link, $default] = $meta;
        $sensitive = $meta[3] ?? false;
        $message = $this->describe($request, $default);
        $public = $request->attributes->get('activity_public');
        if ($public === null && $sensitive) {
            $public = $meta[4] ?? $default;
        }

        $this->record($user, $module, $message, $public, $request->attributes->get('activity_link', $link), null, null, $name);
    }

    private function describe(Request $request, string $default): string
    {
        $custom = $request->attributes->get('activity_message');
        if (is_string($custom) && $custom !== '') {
            return $custom;
        }

        // Pakai pesan sukses yang di-flash oleh permintaan ini saja (bukan sisa sebelumnya).
        $flash = $request->hasSession() && in_array('success', (array) $request->session()->get('_flash.new', []), true)
            ? $request->session()->get('success')
            : null;

        return is_string($flash) && $flash !== '' ? $flash : $default;
    }

    /**
     * Notifikasi untuk satu pengguna (maks. $limit terbaru) + jumlah belum dibaca.
     *
     * @return array{unread: int, items: list<array<string, mixed>>}
     */
    public function feedFor(User $user, int $limit = 15): array
    {
        $events = ActivityEvent::query()
            ->visibleTo($user)
            ->with('actor:id,name,role')
            ->latest('id')
            ->limit($limit)
            ->get();

        $unread = ActivityEvent::query()
            ->visibleTo($user)
            ->where('id', '>', (int) $user->activity_seen_id)
            ->count();

        return [
            'unread' => $unread,
            'items' => $events->map(fn (ActivityEvent $e): array => [
                'id' => $e->id,
                'module' => $e->module,
                'message' => $e->messageFor($user),
                'actor' => $e->actor?->name ?? 'Sistem',
                'actor_role' => $e->actor?->userRole()->label(),
                'link' => $e->link,
                'unread' => $e->id > (int) $user->activity_seen_id,
                'created_at' => $e->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
