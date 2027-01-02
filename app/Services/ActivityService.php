<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Push\WebPushService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

use function Illuminate\Support\defer;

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
        'orders.bulk-ship' => ['Pesanan', '/orders', 'Memproses kirim pesanan massal'],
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
        'ai-marketing.store' => ['Tim AI Marketing', '/ai-marketing', 'Membuat job Tim AI Marketing'],
        // Gudang
        'warehouse.stock.input' => ['Gudang', '/warehouse', 'Input stok masuk gudang'],
        'warehouse.stock.opening' => ['Gudang', '/warehouse', 'Mencatat stok awal gudang'],
        'warehouse.stock.transfer' => ['Gudang', '/warehouse', 'Transfer stok antar lokasi'],
        'warehouse.stock.items.store' => ['Gudang', '/warehouse', 'Menambah item gudang'],
        'warehouse.stock.import-accurate' => ['Gudang', '/warehouse', 'Mengimpor stok dari Accurate'],
        'warehouse.checkouts.store' => ['Gudang', '/warehouse', 'Membuat checkout stok keluar'],
        'warehouse.checkouts.complete' => ['Gudang', '/warehouse', 'Menyelesaikan checkout stok'],
        'warehouse.checkouts.cancel' => ['Gudang', '/warehouse', 'Membatalkan checkout stok'],
        // Acara offline
        'warehouse.events.store' => ['Acara Offline', '/warehouse', 'Membuat acara booth'],
        'warehouse.events.stock' => ['Acara Offline', '/warehouse', 'Menambah stok acara booth'],
        'warehouse.events.start' => ['Acara Offline', '/warehouse', 'Memulai acara booth'],
        'warehouse.events.close' => ['Acara Offline', '/warehouse', 'Menutup acara booth'],
        // Pesanan tambahan
        'orders.update' => ['Pesanan', '/orders', 'Mengubah data pesanan'],
        'orders.event.store' => ['Pesanan', '/orders', 'Menambah pesanan acara offline'],
        'inventory.listings.remap' => ['Produk', '/inventory', 'Memetakan ulang listing produk'],
        // Keuangan tambahan
        'finance.accurate.import' => ['Keuangan', '/finance', 'Mengimpor mutasi bank Accurate', true, 'Memperbarui data keuangan'],
        'finance.reconcile-tiktok' => ['Keuangan', '/finance', 'Rekonsiliasi TikTok', true, 'Memperbarui data keuangan'],
        'finance.reconcile-shopee' => ['Keuangan', '/finance', 'Rekonsiliasi Shopee', true, 'Memperbarui data keuangan'],
        // Affiliate
        'affiliates.forms.store' => ['Affiliate', '/affiliates/forms', 'Membuat formulir affiliate'],
        'affiliates.forms.update' => ['Affiliate', '/affiliates/forms', 'Mengubah formulir affiliate'],
        'affiliates.forms.toggle' => ['Affiliate', '/affiliates/forms', 'Mengubah status formulir affiliate'],
        'affiliates.forms.destroy' => ['Affiliate', '/affiliates/forms', 'Menghapus formulir affiliate'],
        'affiliates.submissions.update' => ['Affiliate', '/affiliates', 'Mengubah data submission affiliate'],
        'affiliates.submissions.destroy' => ['Affiliate', '/affiliates', 'Menghapus submission affiliate'],
        'affiliates.tracking-links.store' => ['Affiliate', '/affiliates', 'Membuat tracking link'],
        'affiliates.tracking-links.toggle' => ['Affiliate', '/affiliates', 'Mengubah status tracking link'],
        'affiliates.tracking-links.destroy' => ['Affiliate', '/affiliates', 'Menghapus tracking link'],
        // Rencana konten
        'tasks.content-planner.items.store' => ['Rencana Konten', '/tasks', 'Membuat item rencana konten'],
        'tasks.content-planner.items.update' => ['Rencana Konten', '/tasks', 'Mengubah item rencana konten'],
        'tasks.content-planner.items.status' => ['Rencana Konten', '/tasks', 'Mengubah status rencana konten'],
        'tasks.content-planner.items.destroy' => ['Rencana Konten', '/tasks', 'Menghapus item rencana konten'],
        'tasks.content-planner.import' => ['Rencana Konten', '/tasks', 'Mengimpor rencana konten'],
        'tasks.content-planner.social.posts.store' => ['Social Posting', '/tasks', 'Menjadwalkan postingan social'],
        'tasks.content-planner.social.posts.update' => ['Social Posting', '/tasks', 'Mengubah postingan social'],
        'tasks.content-planner.social.posts.cancel' => ['Social Posting', '/tasks', 'Membatalkan postingan social'],
        // Jadwal live host
        'tasks.host-live.slots.store' => ['Jadwal Live', '/tasks', 'Menambah slot jadwal live'],
        'tasks.host-live.slots.update' => ['Jadwal Live', '/tasks', 'Mengubah slot jadwal live'],
        'tasks.host-live.slots.destroy' => ['Jadwal Live', '/tasks', 'Menghapus slot jadwal live'],
        'tasks.host-live.shifts' => ['Jadwal Live', '/tasks', 'Mengatur shift live'],
        'tasks.host-live.copy-day' => ['Jadwal Live', '/tasks', 'Menyalin jadwal live'],
        'tasks.host-live.crews.store' => ['Jadwal Live', '/tasks', 'Menambah crew live'],
        'tasks.host-live.crews.update' => ['Jadwal Live', '/tasks', 'Mengubah crew live'],
        // Jadwal NOT
        'tasks.schedule.store' => ['NOT', '/tasks', 'Menjadwalkan NOT'],
        'tasks.schedule' => ['NOT', '/tasks', 'Mengubah jadwal NOT'],
        // Live monitor
        'live.schedules.store' => ['Live dan Konten', '/live', 'Membuat jadwal live monitor'],
        'live.schedules.cancel' => ['Live dan Konten', '/live', 'Membatalkan jadwal live monitor'],
        // Panel admin junso.id di CRM.
        'website-admin.orders.accept' => ['Website junso.id', '/website-admin', 'Menerima pembayaran pesanan website'],
        'website-admin.orders.reject' => ['Website junso.id', '/website-admin', 'Menolak pembayaran pesanan website'],
        'website-admin.orders.complete' => ['Website junso.id', '/website-admin', 'Menandai selesai pesanan website'],
        'website-admin.orders.cancel' => ['Website junso.id', '/website-admin', 'Membatalkan pesanan website'],
        'website-admin.members.points' => ['Website junso.id', '/website-admin?tab=member', 'Menyesuaikan poin member website'],
        'website-admin.memberships.activate' => ['Website junso.id', '/website-admin?tab=skin-club', 'Mengaktifkan Skin Club'],
        'website-admin.memberships.reject' => ['Website junso.id', '/website-admin?tab=skin-club', 'Menolak pendaftaran Skin Club'],
        'website-admin.vouchers.store' => ['Website junso.id', '/website-admin?tab=voucher', 'Membuat batch voucher'],
        'website-admin.vouchers.update' => ['Website junso.id', '/website-admin?tab=voucher', 'Mengubah batch voucher'],
        'website-admin.vouchers.destroy' => ['Website junso.id', '/website-admin?tab=voucher', 'Menghapus batch voucher'],
        'website-admin.vouchers.codes.store' => ['Website junso.id', '/website-admin?tab=voucher', 'Menambah kode voucher'],
        'website-admin.vouchers.codes.destroy' => ['Website junso.id', '/website-admin?tab=voucher', 'Menghapus kode voucher'],
        'admin.wa-groups.reply' => ['Grup WA', '/admin/wa-groups', 'Membalas pesan di grup WA'],
        'admin.wa-groups.update' => ['Grup WA', '/admin/wa-groups', 'Mengubah izin atau mode bot di grup WA'],
        'admin.wa-groups.config' => ['Grup WA', '/admin/wa-groups', 'Mengubah pengaturan bot grup WA'],
        'admin.wa-groups.announcements.store' => ['Grup WA', '/admin/wa-groups', 'Menjadwalkan pengumuman grup WA'],
        'admin.wa-groups.announcements.cancel' => ['Grup WA', '/admin/wa-groups', 'Membatalkan pengumuman grup WA'],
        'knowledge.store' => ['Pengetahuan', '/pengetahuan', 'Menambah pengetahuan toko'],
        'knowledge.update' => ['Pengetahuan', '/pengetahuan', 'Mengubah pengetahuan toko'],
        'knowledge.destroy' => ['Pengetahuan', '/pengetahuan', 'Menghapus pengetahuan toko'],
        'website-admin.products.store' => ['Website junso.id', '/website-admin?tab=produk', 'Membuat produk website'],
        'website-admin.products.update' => ['Website junso.id', '/website-admin?tab=produk', 'Mengubah produk website'],
        'website-admin.products.destroy' => ['Website junso.id', '/website-admin?tab=produk', 'Menghapus produk website'],
        'website-admin.testimonials.store' => ['Website junso.id', '/website-admin?tab=testimoni', 'Membuat testimoni website'],
        'website-admin.testimonials.update' => ['Website junso.id', '/website-admin?tab=testimoni', 'Mengubah testimoni website'],
        'website-admin.testimonials.destroy' => ['Website junso.id', '/website-admin?tab=testimoni', 'Menghapus testimoni website'],
        'website-admin.pages.store' => ['Website junso.id', '/website-admin?tab=halaman', 'Membuat halaman website'],
        'website-admin.pages.update' => ['Website junso.id', '/website-admin?tab=halaman', 'Mengubah halaman website'],
        'website-admin.pages.destroy' => ['Website junso.id', '/website-admin?tab=halaman', 'Menghapus halaman website'],
        'website-admin.settings.update' => ['Website junso.id', '/website-admin?tab=pengaturan', 'Mengubah pengaturan toko website'],
        'website-admin.settings.branding' => ['Website junso.id', '/website-admin?tab=pengaturan', 'Mengubah branding website'],
        'website-admin.settings.banners' => ['Website junso.id', '/website-admin?tab=pengaturan', 'Mengubah banner depan website'],
        // Kontrol Absensi
        'attendance.settings.update' => ['Absensi', '/absensi?tab=kontrol', 'Mengubah aturan absensi'],
        'attendance.locations.store' => ['Absensi', '/absensi?tab=kontrol', 'Menambah lokasi kantor absensi'],
        'attendance.locations.update' => ['Absensi', '/absensi?tab=kontrol', 'Mengubah lokasi kantor absensi'],
        'attendance.locations.destroy' => ['Absensi', '/absensi?tab=kontrol', 'Menghapus lokasi kantor absensi'],
        'attendance.holidays.store' => ['Absensi', '/absensi?tab=kontrol', 'Menambah hari libur kantor'],
        'attendance.holidays.destroy' => ['Absensi', '/absensi?tab=kontrol', 'Menghapus hari libur kantor'],
    ];

    /** Rute input manual yang perubahannya boleh dicatat per baris data. Sinkron otomatis dikecualikan. */
    public function isRecordableRoute(?string $name): bool
    {
        if ($name === null || $name === '' || preg_match('/sync|recalculate|push-all/', $name) === 1) {
            return false;
        }

        return isset(self::ROUTES[$name])
            || in_array($name, [...self::ADMIN_ONLY, 'account.profile'], true);
    }

    /** Jenis aksi diturunkan dari nama rute untuk badge Baru/Edit/Hapus. */
    public static function kindOf(?string $action): string
    {
        if ($action === null || $action === '') {
            return 'lain';
        }

        foreach (['.destroy', '.cancel', '.close', '.end', '.disconnect', '.remove', 'bulk-destroy'] as $needle) {
            if (str_contains($action, $needle)) {
                return 'hapus';
            }
        }

        if (
            str_ends_with($action, '.store')
            || str_contains($action, '.import')
            || in_array($action, ['warehouse.stock.input', 'warehouse.stock.opening', 'warehouse.stock.transfer', 'orders.import-csv', 'orders.incoming'], true)
        ) {
            return 'baru';
        }

        foreach (['.update', '.status', '.toggle', '.remap', '.pin', '.hide', '.schedule', '.adjust', '.price', '.stock', '.receive', '.approve', '.submit', '.start', '.push', '.ship', '.link-skus', '.decide', '.resolve', '.recalculate', 'shifts', 'copy-day'] as $needle) {
            if (str_contains($action, $needle)) {
                return 'edit';
            }
        }

        return 'lain';
    }

    /** Rute khusus Administrator: notifikasi hanya dikirim ke Administrator lain. */
    private const ADMIN_ONLY = [
        'users.store',
        'users.update',
        'users.destroy',
        'users.reset-password',
        'settings.update',
        'channels.update',
    ];

    /** Rute khusus Owner: notifikasi keuangan, kontrol absensi, dan admin website hanya untuk Owner. */
    private const OWNER_ONLY = [
        'finance.expenses.store',
        'finance.expenses.destroy',
        'finance.sku-costs.update',
        'finance.accurate.import',
        'finance.reconcile-tiktok',
        'finance.reconcile-shopee',
        'attendance.settings.update',
        'attendance.locations.store',
        'attendance.locations.update',
        'attendance.locations.destroy',
        'attendance.holidays.store',
        'attendance.holidays.destroy',
    ];

    /** Modul penting yang langsung mendorong notifikasi Web Push ke layar HP/browser saat ada kejadian baru. */
    private const PUSH_MODULES = [
        'Asisten AI',
        'Asisten',
        'Live dan Konten',
        'LIVE',
        'Inbox CS Pembeli',
        'Chat Website',
        'Pesanan',
        'Stok',
        'Produk',
        'Gudang',
        'Toko Online',
        'Website junso.id',
        'Grup WA',
        'QC',
        'QC Pesanan',
        'QC dan Komplain',
        'Affiliate',
        'Rencana Konten',
        'Jadwal Live',
        'Social Posting',
        'Upload Konten',
        'Tim AI Marketing',
        'Studio Editor AI',
        'Akses',
        'Akun Tim',
        'Koneksi API',
        'Sistem',
        'Peringatan',
        'Aplikasi Android',
        'Absensi',
    ];

    /** Aksi sinkronisasi massal atau yang sudah dikirim NotPushNotifier agar tidak dobel/spam. */
    private const PUSH_SKIP_PREFIXES = [
        'not.assistant.',
        'tasks.',
        'orders.sync-all',
        'sales-analytics.sync-live',
        'customers.recalculate-rfm',
    ];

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
            $event = ActivityEvent::query()->create([
                'actor_id' => $actor?->id,
                'module' => $module,
                'action' => $action,
                'message' => mb_substr($message, 0, 1000),
                'public_message' => $publicMessage !== null ? mb_substr($publicMessage, 0, 1000) : null,
                'link' => $link,
                'target_user_id' => $targetUser?->id,
                'target_role' => $targetRole?->value,
            ]);

            $this->scheduleWebPush($event);

            return $event;
        } catch (Throwable) {
            return null; // Notifikasi tidak boleh menggagalkan perubahan datanya.
        }
    }

    private function scheduleWebPush(ActivityEvent $event): void
    {
        if (! in_array($event->module, self::PUSH_MODULES, true)) {
            return;
        }
        $action = (string) ($event->action ?? '');
        foreach (self::PUSH_SKIP_PREFIXES as $prefix) {
            if ($action !== '' && str_starts_with($action, $prefix)) {
                return;
            }
        }

        $eventId = (int) $event->id;
        defer(function () use ($eventId): void {
            try {
                if (! Schema::hasTable('push_subscriptions') || ! PushSubscription::query()->exists()) {
                    return;
                }
                $ev = ActivityEvent::query()->find($eventId);
                if ($ev === null) {
                    return;
                }
                $query = User::query()
                    ->where('is_active', true)
                    ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value, UserRole::Administrator->value])
                    ->whereExists(fn ($q) => $q->selectRaw('1')->from('push_subscriptions')->whereColumn('push_subscriptions.user_id', 'users.id'));

                if ($ev->actor_id !== null) {
                    $query->where('id', '!=', (int) $ev->actor_id);
                }
                if ($ev->target_user_id !== null) {
                    $query->where('id', (int) $ev->target_user_id);
                } elseif ($ev->target_role !== null) {
                    $query->where('role', $ev->target_role);
                }

                $recipients = $query->get(['id', 'role']);
                if ($recipients->isEmpty()) {
                    return;
                }

                $push = app(WebPushService::class);
                $ownerIds = [];
                $adminIds = [];
                $otherIds = [];
                foreach ($recipients as $u) {
                    if ($u->userRole() === UserRole::Owner) {
                        $ownerIds[] = (int) $u->id;
                    } elseif ($u->userRole() === UserRole::Administrator) {
                        $adminIds[] = (int) $u->id;
                    } else {
                        $otherIds[] = (int) $u->id;
                    }
                }

                $url = is_string($ev->link) && (str_starts_with($ev->link, '/') || str_starts_with($ev->link, '#'))
                    ? $ev->link
                    : '/riwayat-aktivitas';

                // Pisahkan notifikasi Web Push sesuai ruang kerja tiap peran:
                // - Admin hanya menerima push teknis/sistem atau yang ditujukan khusus padanya.
                // - Owner tidak menerima push teknis khusus Admin (Koneksi API, Setelan, Akun Tim).
                // - Karyawan tidak menerima push khusus Admin maupun keuangan/website Owner.
                $isTargetedToAdmin = $ev->target_role === UserRole::Administrator->value || $ev->target_user_id !== null;
                $isAdminAllowedModule = in_array($ev->module, ActivityEvent::ADMIN_BELL_MODULES, true);
                $isAdminOnlyModule = in_array($ev->module, ActivityEvent::ADMIN_ONLY_MODULES, true);
                $isOwnerOnlyModule = in_array($ev->module, ActivityEvent::OWNER_ONLY_MODULES, true);
                $isAdminOnlyUrl = str_starts_with($url, '/settings')
                    || str_starts_with($url, '/users')
                    || str_starts_with($url, '/admin');
                $isOwnerOnlyUrl = str_starts_with($url, '/website-admin')
                    || str_starts_with($url, '/finance')
                    || $isAdminOnlyUrl;

                if ($ownerIds !== [] && ! $isAdminOnlyModule) {
                    $ownerBody = ActivityEvent::sanitizeForNonAdmin((string) $ev->message);
                    $push->sendToUsers($ownerIds, [
                        'title' => ActivityEvent::sanitizeForNonAdmin((string) $ev->module),
                        'body' => Str::limit($ownerBody, 160),
                        'url' => $isAdminOnlyUrl ? '/riwayat-aktivitas' : $url,
                        'tag' => 'act-'.$ev->id,
                    ]);
                }
                if ($adminIds !== [] && ($isTargetedToAdmin || $isAdminAllowedModule)) {
                    $push->sendToUsers($adminIds, [
                        'title' => $ev->module,
                        'body' => Str::limit((string) ($ev->public_message ?: $ev->message), 160),
                        'url' => $url,
                        'tag' => 'act-'.$ev->id,
                    ]);
                }
                if ($otherIds !== [] && ! $isAdminOnlyModule && ! $isOwnerOnlyModule) {
                    $staffUrl = $isOwnerOnlyUrl ? '/riwayat-aktivitas' : $url;
                    $staffBody = ActivityEvent::sanitizeForNonAdmin((string) ($ev->public_message ?: $ev->message));
                    $push->sendToUsers($otherIds, [
                        'title' => ActivityEvent::sanitizeForNonAdmin((string) $ev->module),
                        'body' => Str::limit($staffBody, 160),
                        'url' => $staffUrl,
                        'tag' => 'act-'.$ev->id,
                    ]);
                }
            } catch (Throwable) {
                // Jangan pernah mengganggu respons utama.
            }
        });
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
            $meta = self::ROUTES[$name] ?? null;
            $module = $meta[0] ?? 'Akun Tim';
            $link = $meta[1] ?? '/users';
            $default = $meta[2] ?? 'Memperbarui akun tim';
            $this->record($user, $module, $this->describe($request, $default), null, $link, null, UserRole::Administrator, $name);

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

        $targetRole = in_array($name, self::OWNER_ONLY, true) || str_starts_with($name, 'website-admin.')
            ? UserRole::Owner
            : null;

        $this->record($user, $module, $message, $public, $request->attributes->get('activity_link', $link), null, $targetRole, $name);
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
                'module' => $e->moduleFor($user),
                'action' => $e->action,
                'message' => $e->messageFor($user),
                'actor' => str_starts_with((string) $e->action, 'not.assistant.')
                    ? 'Asisten Junso'
                    : ($e->actor?->name ?? 'Sistem'),
                'actor_role' => $e->actor?->userRole()->label(),
                'link' => $this->linkFor($user, $e->link),
                'unread' => $e->id > (int) $user->activity_seen_id,
                'created_at' => $e->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /**
     * Log riwayat lengkap untuk halaman Riwayat Aktivitas, dengan filter + halaman.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function paginatedLog(User $user, array $filters, int $perPage = 30): array
    {
        $query = ActivityEvent::query()->auditFor($user)->with('actor:id,name,role');

        $module = $filters['module'] ?? null;
        if (is_string($module) && $module !== '') {
            $query->where('module', $module);
        }

        $actorId = $filters['actor_id'] ?? null;
        if (is_numeric($actorId)) {
            $query->where('actor_id', (int) $actorId);
        }

        $kind = is_string($filters['kind'] ?? null) ? $filters['kind'] : '';
        if (in_array($kind, ['baru', 'edit', 'hapus'], true)) {
            $this->applyKindFilter($query, $kind);
        }

        $q = $filters['q'] ?? null;
        if (is_string($q) && trim($q) !== '') {
            $term = '%'.trim($q).'%';
            $query->where(function (Builder $w) use ($term): void {
                $w->where('message', 'like', $term)
                    ->orWhere('public_message', 'like', $term)
                    ->orWhere('module', 'like', $term)
                    ->orWhereHas('actor', fn (Builder $a) => $a->where('name', 'like', $term));
            });
        }

        $from = $filters['from'] ?? null;
        if (is_string($from) && $from !== '') {
            try {
                $query->where('created_at', '>=', \Illuminate\Support\Carbon::parse($from)->startOfDay());
            } catch (Throwable) {
            }
        }
        $to = $filters['to'] ?? null;
        if (is_string($to) && $to !== '') {
            try {
                $query->where('created_at', '<=', \Illuminate\Support\Carbon::parse($to)->endOfDay());
            } catch (Throwable) {
            }
        }

        $page = $query->latest('id')->paginate($perPage)->withQueryString();
        $page->through(fn (ActivityEvent $e): array => [
            'id' => $e->id,
            'kind' => self::kindOf($e->action),
            'module' => $e->moduleFor($user),
            'message' => $e->messageFor($user),
            'actor' => str_starts_with((string) $e->action, 'not.assistant.')
                ? 'Asisten Junso'
                : ($e->actor?->name ?? 'Sistem'),
            'actor_role' => $e->actor?->userRole()->label(),
            'link' => $this->linkFor($user, $e->link),
            'created_at' => $e->created_at?->toIso8601String(),
        ]);

        $scoped = ActivityEvent::query()->auditFor($user);
        $modules = (clone $scoped)->whereNotNull('module')->distinct()->orderBy('module')->pluck('module')->all();
        $actorIds = (clone $scoped)->whereNotNull('actor_id')->distinct()->pluck('actor_id')->all();
        $actors = User::query()->whereIn('id', $actorIds)->orderBy('name')->get(['id', 'name', 'role'])
            ->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name, 'role' => $u->userRole()->label()])
            ->all();

        return ['events' => $page, 'modules' => $modules, 'actors' => $actors];
    }

    /** @var array<string, bool> */
    private array $linkAccessCache = [];

    /**
     * Link catatan aktivitas hanya ditampilkan bila peran pembaca boleh membuka halamannya,
     * supaya misalnya Administrator tidak diarahkan ke halaman khusus Owner lalu mendapat 403.
     */
    private function linkFor(User $viewer, ?string $link): ?string
    {
        $link = trim((string) $link);
        if ($link === '') {
            return null;
        }

        $path = (string) (parse_url($link, PHP_URL_PATH) ?: '/');
        $role = $viewer->userRole()->value;
        $key = $role.'|'.$path;

        if (! array_key_exists($key, $this->linkAccessCache)) {
            try {
                $route = app('router')->getRoutes()->match(Request::create($path, 'GET'));
                $allowed = true;
                foreach ($route->gatherMiddleware() as $middleware) {
                    if (is_string($middleware) && str_starts_with($middleware, 'role:')
                        && ! in_array($role, explode(',', substr($middleware, 5)), true)) {
                        $allowed = false;
                        break;
                    }
                }
                $this->linkAccessCache[$key] = $allowed;
            } catch (Throwable) {
                // Halaman tidak ada lagi: jangan tampilkan link yang rusak.
                $this->linkAccessCache[$key] = false;
            }
        }

        return $this->linkAccessCache[$key] ? $link : null;
    }

    /** Terjemahkan jenis Baru/Edit/Hapus ke pola nama rute untuk filter SQL. */
    private function applyKindFilter(Builder $query, string $kind): void
    {
        $hapus = static function (Builder $w): void {
            foreach (['%.destroy', '%.cancel', '%.close', '%.end', '%.disconnect', '%.remove', '%bulk-destroy%'] as $p) {
                $w->orWhere('action', 'like', $p);
            }
        };
        $baru = static function (Builder $w): void {
            $w->where('action', 'like', '%.store')
                ->orWhere('action', 'like', '%import%')
                ->orWhereIn('action', ['warehouse.stock.input', 'warehouse.stock.opening', 'warehouse.stock.transfer', 'orders.import-csv']);
        };

        if ($kind === 'hapus') {
            $query->where($hapus);

            return;
        }

        $query->whereNot($hapus);

        if ($kind === 'baru') {
            $query->where($baru);

            return;
        }

        // edit = bukan hapus, bukan baru.
        $query->whereNot($baru);
    }
}
