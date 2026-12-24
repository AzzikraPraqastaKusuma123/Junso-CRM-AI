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
