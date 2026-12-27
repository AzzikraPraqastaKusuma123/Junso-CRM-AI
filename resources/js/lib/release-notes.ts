/**
 * Catatan "Yang baru" untuk Pusat Panduan.
 *
 * Setiap kali versi baru diunggah ke hosting, tambahkan satu entri BARU DI PALING ATAS
 * dengan nomor versi yang berbeda. Semua akun, lama maupun baru, melihat penjelasannya
 * otomatis sekali saja setelah login. Sesudah itu hanya dibuka manual dari tombol Panduan.
 */

import type { TourRole } from "@/lib/page-tours";

export type ReleaseItem = {
    title: string;
    body: string;
    /** Kosong berarti untuk semua peran. */
    roles?: TourRole[];
    /** Halaman untuk mencoba fiturnya. */
    href?: string;
    /** Label kecil di kartu, misalnya Baru, Lebih baik, Perbaikan. */
    tag?: "Baru" | "Lebih baik" | "Perbaikan";
};

export type Release = {
    version: string;
    date: string;
    title: string;
    summary: string;
    items: ReleaseItem[];
};

export const RELEASES: Release[] = [
    {
        version: "2026.12.26",
        date: "26 Desember 2026",
        title: "Update real-time, notifikasi layar HP, dan tampilan responsif penuh",
        summary:
            "Pembaruan CRM kini otomatis terdeteksi secara real-time saat deploy, notifikasi semua modul masuk ke layar HP Android maupun browser, dan seluruh layar mobile hingga desktop dirapikan agar stabil dan fleksibel.",
        items: [
            {
                tag: "Baru",
                title: "Pembaruan otomatis penuh tanpa tombol muat ulang",
                body: "Setiap kali versi baru dipasang di server, tampilan otomatis memperbarui dirinya sendiri dalam hitungan detik tanpa banner muat ulang. Jika Anda sedang mengetik atau membuka form, pembaruan menunggu diam-diam lalu langsung aktif saat Anda selesai atau berpindah halaman.",
            },
            {
                tag: "Baru",
                title: "Notifikasi layar HP untuk semua modul (Android v1.3.2)",
                body: "Pesan NOT, Asisten Junso, laporan LIVE dan konten, pesanan baru, stok kritis, alert sistem, dan chat pembeli kini tampil langsung sebagai notifikasi popup di layar HP Android serta Web Push browser.",
                href: "/unduh-aplikasi",
            },
            {
                tag: "Lebih baik",
                title: "Tiga ruang grup otomatis di NOT",
                body: "Grup Junso, Asisten Junso (laporan LIVE dan konten otomatis), dan Masalah Teknis selalu tersedia langsung tanpa menunggu jadwal cron.",
                roles: ["owner", "karyawan"],
                href: "/tasks",
            },
            {
                tag: "Perbaikan",
                title: "Tampilan mobile, tablet, dan desktop lebih fleksibel",
                body: "Ruang chat NOT di HP kini tampil penuh tanpa terpotong bilah bawah, seluruh modal dan kalender menyesuaikan tinggi layar HP maupun mode lanskap, dan kontrol penyimpanan setelan mudah dijangkau.",
            },
            {
                tag: "Perbaikan",
                title: "Keamanan, keakuratan stok, dan performa hosting",
                body: "Validasi klaim poin marketplace diperketat, transaksi penerimaan PO, opname stok, dan inspeksi retur dikunci aman terhadap klik ganda, serta kueri ringkasan pesanan dioptimalkan agar hemat CPU di hosting.",
                roles: ["owner", "administrator"],
            },
        ],
    },
    {
        version: "2026.12.25",
        date: "25 Desember 2026",
        title: "Notifikasi HP untuk semua akun dan ikon suara",
        summary:
            "Semua akun kini menerima notifikasi chat di HP, lengkap dengan keterangan asal pesannya. Suara notifikasi HP bisa dibisukan dari ikon di bilah atas aplikasi.",
        items: [
            {
                tag: "Baru",
                title: "Administrator dapat notifikasi chat",
                body: "Pesan di Chat Semua Orang dan grup yang Anda ikuti muncul di HP. Ketuk notifikasinya untuk membuka Update Tim, atau balas langsung dari notifikasi.",
                roles: ["administrator"],
                href: "/update-tim",
            },
            {
                tag: "Lebih baik",
                title: "Asal pesan tertulis di notifikasi",
                body: "Bagian atas notifikasi HP menyebut asal pesannya, misalnya NOT · Grup, NOT · Chat pribadi, NOT · Semua Orang, atau Update Tim · Grup.",
            },
            {
                tag: "Baru",
                title: "Ikon suara notifikasi HP",
                body: "Di aplikasi Android versi 1.2.9, ketuk ikon speaker di bilah atas. Pilih Bunyi, Senyap agar notifikasi tetap muncul tanpa suara, atau Matikan agar notifikasi tidak muncul di HP itu.",
            },
            {
                tag: "Lebih baik",
                title: "Asisten AI membaca semua AI dan platform",
                body: "Asisten AI sekarang bisa membaca hasil Live Insight, Rekap Host, Penyaring Affiliate, QC, Jadwal AI, Content Planner, Laporan Konten Mingguan, Prediksi Restock, Target Penjualan, dan analitik resmi TikTok Shop dari satu chat.",
                roles: ["owner", "karyawan"],
            },
            {
                tag: "Baru",
                title: "Diagnosa views dan strategi algoritma",
                body: "Tanyakan misalnya \"kenapa views video kita turun?\" atau \"jam LIVE terbaik?\". Asisten membandingkan video atau LIVE terbaik dan terlemah dari data Junso, lalu menggabungkannya dengan panduan resmi TikTok, Shopee, dan Instagram.",
                roles: ["owner", "karyawan"],
            },
            {
                tag: "Lebih baik",
                title: "Asisten fokus ke dasbor",
                body: "Asisten AI hanya menjawab seputar data, fitur, dan strategi bisnis Junso. Pertanyaan di luar itu ditolak dengan sopan.",
            },
            {
                tag: "Baru",
                title: "Halaman unduh aplikasi Android",
                body: "Bagikan alamat crm.junso.id/unduh-aplikasi ke tim. Halaman itu berisi versi terbaru, tombol unduh, dan cara memasang. File APK hanya bisa diunduh setelah masuk. Tautannya juga ada di menu akun dan halaman masuk.",
                href: "/unduh-aplikasi",
            },
            {
                tag: "Baru",
                title: "Bot Grup WA: antrean, Butuh Admin, dan CS",
                body: "Pertanyaan yang tertahan jeda dijawab otomatis beberapa saat kemudian. Pertanyaan yang tidak bisa dijawab bot masuk kartu Butuh Admin dan diingatkan setelah 10 dan 30 menit. Owner atau Administrator bisa memilih karyawan CS, mengatur batas kirim harian, dan menyalakan mode uji. Grup kembali ke mode bot setelah admin diam 30 menit.",
                roles: ["owner", "administrator"],
                href: "/admin/wa-groups",
            },
            {
                tag: "Lebih baik",
                title: "Status koneksi API di dasbor admin",
                body: "Dasbor admin menampilkan semua koneksi platform. Koneksi yang tersambung tetapi sinkronnya gagal terus kini tertulis Sinkron Gagal, lengkap dengan kapan terakhir berhasil dan tombol Sambungkan Ulang.",
                roles: ["administrator"],
            },
            {
                tag: "Lebih baik",
                title: "Asisten AI membaca biaya iklan dan ringkasan harian TikTok Shop",
                body: "Asisten AI kini bisa menjawab tren harian TikTok Shop selama 30 hari terakhir, serta biaya iklan TikTok Ads, Meta Ads, dan Shopee Ads.",
                roles: ["owner"],
            },
        ],
    },
    {
        version: "2026.12.24",
        date: "24 Desember 2026",
        title: "Pusat Panduan, notifikasi HP, dan fitur tim baru",
        summary:
            "Pembaruan besar untuk cara kerja tim sehari-hari: semua fitur kini dijelaskan di Pusat Panduan, notifikasi HP lebih jelas, dan banyak fitur baru untuk NOT, konten, dan QC.",
        items: [
            {
                tag: "Baru",
                title: "Pusat Panduan semua fitur",
                body: "Tombol Panduan di bilah atas sekarang membuka Pusat Panduan: penjelasan setiap fitur sesuai akun Anda, tur langkah demi langkah per halaman, dan halaman Yang baru ini.",
            },
            {
                tag: "Lebih baik",
                title: "Notifikasi HP seperti WA dan Gmail",
                body: "Di aplikasi HP CRM Junso, notifikasi bergetar dan berbunyi, menyebut sumbernya seperti Grup NOT, Chat pribadi, atau nama modul, dan bisa langsung dibalas atau ditandai dibaca dari notifikasi.",
            },
            {
                tag: "Baru",
                title: "Aplikasi HP memperbarui dirinya sendiri",
                body: "Saat ada versi aplikasi HP yang lebih baru, muncul tawaran Pasang sekarang. File diperiksa keasliannya sebelum dipasang. Data dan login tetap tersimpan.",
            },
            {
                tag: "Baru",
                title: "Unggah versi aplikasi HP",
                body: "Kartu Update Aplikasi Android di Kontrol Sistem. Unggah APK baru sekali, semua HP tim mendapat tawaran pembaruan.",
                roles: ["administrator"],
                href: "/admin",
            },
            {
                tag: "Baru",
                title: "Upload Konten di NOT",
                body: "Tab Upload Konten: kalender unggahan, karyawan mengunggah konten untuk disetujui, Media Library, dan Analitik hasil unggahan. Bisa dipakai juga dari HP.",
                roles: ["owner", "karyawan"],
                href: "/tasks",
            },
            {
                tag: "Baru",
                title: "Grup NOT otomatis",
                body: "Empat grup berjalan sendiri: Laporan Harian jam 08.00, Konten dan Live realtime, Video Baru ke Content Planner, dan IT harian serta mingguan.",
                roles: ["owner", "karyawan"],
                href: "/tasks",
            },
            {
                tag: "Baru",
                title: "Jadwal AI untuk posting sosial",
                body: "Unggah video, foto, carousel, atau teks sekali. AI menulis caption dan memilih jam tayang tiap platform, tim menyetujui, lalu posting berjalan otomatis dari hosting.",
                href: "/agen/jadwal",
            },
            {
                tag: "Baru",
                title: "Seleksi pendaftar affiliate dengan AI",
                body: "Di Operasional dan Affiliate, AI membaca screenshot pendaftar lalu memberi skor. Keputusan Terima atau Tolak tetap di tangan tim.",
                href: "/agen/operasional",
            },
            {
                tag: "Baru",
                title: "Rekap Host dan laporan mingguan",
                body: "Rekap Host di halaman LIVE dan Konten, serta laporan mingguan tim di NOT.",
                roles: ["owner", "karyawan"],
                href: "/live",
            },
            {
                tag: "Lebih baik",
                title: "Scan kamera di QC",
                body: "Cek resi dan produk di QC Pesanan bisa langsung memakai kamera HP.",
                href: "/agen/qc",
            },
            {
                tag: "Lebih baik",
                title: "Laba sudah dipotong biaya iklan",
                body: "Keuangan kini menghitung biaya TikTok Ads dan Meta Ads, tanpa dihitung dua kali dengan biaya iklan yang dicatat manual. Biaya Meta Ads bisa ditarik dengan tombol sinkron.",
                roles: ["owner"],
                href: "/finance",
            },
            {
                tag: "Perbaikan",
                title: "Koneksi TikTok Shop lebih stabil",
                body: "Kunci login TikTok Shop diperbarui otomatis sebelum kedaluwarsa, dan gangguan jaringan sesaat dicoba ulang sendiri. Kalau gagal, muncul peringatan di Alert Sistem.",
                roles: ["owner", "administrator"],
            },
            {
                tag: "Perbaikan",
                title: "Tautan Riwayat Aktivitas sesuai akses",
                body: "Tautan di Riwayat Aktivitas hanya mengarah ke halaman yang boleh dibuka akun Anda, jadi tidak ada lagi halaman ditolak.",
                href: "/riwayat-aktivitas",
            },
        ],
    },
];

export const LATEST_RELEASE: Release | undefined = RELEASES[0];

export function releaseItemsFor(
    release: Release | undefined,
    role: TourRole,
): ReleaseItem[] {
    return (release?.items ?? []).filter(
        (item) => !item.roles || item.roles.includes(role),
    );
}
