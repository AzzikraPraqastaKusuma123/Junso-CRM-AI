<?php

namespace App\Enums;

/**
 * Izin "ubah data" per bagian. Melihat halaman tetap mengikuti peran;
 * mengubah data butuh izin yang diberikan Administrator (Owner juga).
 */
enum Permission: string
{
    case ProductsEdit = 'products.edit';
    case StockManage = 'stock.manage';
    case OrdersManage = 'orders.manage';
    case WarehouseManage = 'warehouse.manage';
    case SalesManage = 'sales.manage';
    case FinanceManage = 'finance.manage';
    case AffiliateFormsEdit = 'affiliate_forms.edit';
    case OrdersEventInput = 'orders.event_input';
    case AiMarketingRun = 'ai_marketing.run';
    case LiveScheduleManage = 'live_schedule.manage';
    case ContentPlannerManage = 'content_planner.manage';
    case ScheduleManage = 'schedule.manage';
    case AffiliateAutoChat = 'affiliate.auto_chat';
    case AttendanceManage = 'attendance.manage';
    case AttendanceReview = 'attendance.review';
    case AttendanceView = 'attendance.view';
    case ActivityViewAll = 'activity.view_all';

    public function label(): string
    {
        return match ($this) {
            self::ProductsEdit => 'Ubah produk dan harga jual',
            self::StockManage => 'Koreksi dan kirim stok',
            self::OrdersManage => 'Proses pesanan',
            self::WarehouseManage => 'Gudang: PO dan stok opname',
            self::SalesManage => 'Live dan konten',
            self::FinanceManage => 'Keuangan: biaya dan HPP',
            self::AffiliateFormsEdit => 'Ubah formulir affiliate',
            self::OrdersEventInput => 'Input penjualan event',
            self::AiMarketingRun => 'Jalankan Tim AI Marketing',
            self::LiveScheduleManage => 'Buat jadwal host live',
            self::ContentPlannerManage => 'Buat jadwal konten',
            self::ScheduleManage => 'Atur jadwal Minggu Ini & Timeline',
            self::AffiliateAutoChat => 'Auto-Chat dan AI Inbox Affiliate',
            self::AttendanceManage => 'Kelola Kontrol Absensi',
            self::AttendanceReview => 'Review absensi tim',
            self::AttendanceView => 'Lihat absensi tim',
            self::ActivityViewAll => 'Lihat semua Riwayat Aktivitas',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::ProductsEdit => 'Tambah/ubah produk, harga jual, stok minimum, dan tautan toko online.',
            self::StockManage => 'Koreksi stok manual, input barang & stok gudang fisik, impor Excel gudang, pindah gudang, dan kirim stok ke website/marketplace (tanpa HPP).',
            self::OrdersManage => 'Kirim pesanan, sinkron pesanan, input dan impor pesanan manual.',
            self::WarehouseManage => 'Buat/terima/batalkan PO dan jalankan stok opname.',
            self::SalesManage => 'Catat, ubah, impor, dan hapus data Live dan konten.',
            self::FinanceManage => 'Catat/hapus biaya operasional dan ubah HPP produk.',
            self::AffiliateFormsEdit => 'Buat, ubah pertanyaan/isi, dan aktif/nonaktifkan formulir pendaftaran affiliate. Hapus formulir tetap khusus Owner/Admin.',
            self::OrdersEventInput => 'Catat penjualan Event / Acara Offline dari HP atau laptop. Stok gudang langsung terpotong. Hanya kanal Event, kanal lain tetap lewat izin Proses pesanan.',
            self::LiveScheduleManage => 'Membuat dan mengubah Jadwal Host Live di NOT: jadwal per jam, shift bulanan, dan daftar crew. Nama penginput tercatat di setiap jadwal.',
            self::ContentPlannerManage => 'Membuat, mengubah, menyetujui, mengimpor Excel, dan menghapus Jadwal Konten serta Content Planner di NOT. Tanpa izin ini, karyawan tetap bisa melihat semua jadwal.',
            self::ScheduleManage => 'Menambah dan mengubah data jadwal tanggal serta jam pada tab Minggu Ini dan Timeline di NOT. Tanpa izin ini, karyawan tetap bisa melihat jadwal dan menandai tugas miliknya selesai.',
            self::AiMarketingRun => 'Mulai pekerjaan Tim AI Marketing dan melihat hasil pekerjaan sendiri. Hasil yang lolos pemeriksaan langsung dikirim ke NOT untuk orang yang dipilih.',
            self::AffiliateAutoChat => 'Mengatur data penawaran, template outreach, aturan AI Auto-Reply, simulasi, dan menjalankan antrean Auto-Chat ke kreator TikTok Affiliate. Administrator dan Owner sudah punya akses otomatis.',
            self::AttendanceManage => 'Mengatur lokasi kantor dan zona GPS, jam kerja, hari libur, aturan foto AI, serta koreksi manual absensi yang tercatat di Riwayat Aktivitas.',
            self::AttendanceReview => 'Melihat absensi tim, lalu menyetujui atau menolak foto absen yang perlu dicek serta pengajuan izin, sakit, cuti, dan dinas luar. Owner sudah bisa lewat perannya.',
            self::AttendanceView => 'Hanya melihat absensi semua karyawan: rekap harian, Story, foto, peta, dan riwayat bulanan. Tidak bisa menyetujui, menolak, atau mengubah absen.',
            self::ActivityViewAll => 'Melihat aktivitas semua karyawan di Riwayat Aktivitas seperti Owner. Catatan biaya, PO, dan koreksi absensi tetap tersembunyi.',
        };
    }

    /** Peran yang boleh diberi izin ini. */
    public function eligibleRoles(): array
    {
        return match ($this) {
            self::ProductsEdit => [UserRole::Owner, UserRole::Karyawan, UserRole::Administrator],
            self::FinanceManage => [UserRole::Owner],
            // Sudah otomatis untuk semua Karyawan lewat perannya, jadi tidak perlu diberikan lagi.
            self::AffiliateFormsEdit => [],
            // Owner sudah bisa lewat perannya; izin ini untuk Karyawan yang jaga booth.
            self::OrdersEventInput => [UserRole::Karyawan],
            // Owner dan Administrator sudah bisa lewat perannya; izin ini untuk Karyawan.
            self::AiMarketingRun => [UserRole::Karyawan],
            // Owner sudah bisa lewat perannya; izin ini untuk Karyawan yang ditunjuk membuat jadwal.
            self::LiveScheduleManage => [UserRole::Karyawan],
            self::ContentPlannerManage => [UserRole::Karyawan],
            self::ScheduleManage => [UserRole::Karyawan],
            self::AffiliateAutoChat => [UserRole::Karyawan],
            // Administrator sudah memegang Kontrol Absensi lewat perannya.
            self::AttendanceManage => [UserRole::Owner, UserRole::Karyawan],
            // Owner sudah bisa review lewat perannya; izin ini untuk staf HR yang ditunjuk.
            self::AttendanceReview => [UserRole::Karyawan],
            // Izin lihat saja untuk Karyawan yang ditunjuk Admin; Owner sudah melihat semua lewat perannya.
            self::AttendanceView => [UserRole::Karyawan],
            self::ActivityViewAll => [UserRole::Karyawan],
            default => [UserRole::Owner, UserRole::Karyawan],
        };
    }

    public function eligibleFor(UserRole $role): bool
    {
        return in_array($role, $this->eligibleRoles(), true);
    }

    /** @return list<self> */
    public static function forRole(UserRole $role): array
    {
        return array_values(array_filter(self::cases(), fn (self $p): bool => $p->eligibleFor($role)));
    }

    /**
     * Izin awal saat fitur dipasang, sama dengan hak sebelumnya agar
     * pekerjaan tidak terhenti. Administrator bisa mencabutnya kapan saja.
     *
     * @return list<self>
     */
    public static function legacyDefaults(UserRole $role): array
    {
        return match ($role) {
            // Kelola Kontrol Absensi baru diberikan Administrator bila diperlukan, tidak otomatis.
            UserRole::Owner => array_values(array_filter(self::forRole(UserRole::Owner), fn (self $p): bool => $p !== self::AttendanceManage)),
            UserRole::Karyawan => [self::StockManage, self::OrdersManage, self::WarehouseManage, self::SalesManage],
            UserRole::Administrator => [],
        };
    }

    /** Cari izin dari kata-kata bebas (untuk chat asisten). */
    public static function guess(string $text): ?self
    {
        $t = mb_strtolower($text);

        return match (true) {
            (bool) preg_match('/\b(auto\s*chat|autochat|auto\s*reply|balas\s*otomatis|outreach\s*kreator|inbox\s*kreator)\b/u', $t) => self::AffiliateAutoChat,
            (bool) preg_match('/\b(absen|absensi|kehadiran|presensi)\b/u', $t) => self::AttendanceReview,
            (bool) preg_match('/\b(event|acara|booth|bazar|bazaar)\b/u', $t) => self::OrdersEventInput,
            (bool) preg_match('/\b(tim ai|ai marketing|agent ai|agen ai)\b/u', $t) => self::AiMarketingRun,
            (bool) preg_match('/\bjadwal\b.*\b(live|host)\b|\b(host|live)\b.*\bjadwal\b|\bshift\b/u', $t) => self::LiveScheduleManage,
            (bool) preg_match('/\bjadwal\b.*\b(konten|posting|planner)\b|\b(konten|posting|planner)\b.*\bjadwal\b|\bcontent planner\b|\bkalender posting\b/u', $t) => self::ContentPlannerManage,
            (bool) preg_match('/\b(minggu ini|timeline|atur jadwal|jadwal mingguan)\b/u', $t) => self::ScheduleManage,
            (bool) preg_match('/\b(harga|produk|sku|katalog)\b/u', $t) => self::ProductsEdit,
            (bool) preg_match('/\b(keuangan|biaya|hpp|modal)\b/u', $t) => self::FinanceManage,
            (bool) preg_match('/\b(po|opname|gudang|purchase)\b/u', $t) => self::WarehouseManage,
            (bool) preg_match('/\b(pesanan|order|kirim paket|resi)\b/u', $t) => self::OrdersManage,
            (bool) preg_match('/\b(live|konten|video)\b/u', $t) => self::SalesManage,
            (bool) preg_match('/\b(stok|stock)\b/u', $t) => self::StockManage,
            default => null,
        };
    }
}
