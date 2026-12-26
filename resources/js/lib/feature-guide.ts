/**
 * Katalog semua fitur untuk Pusat Panduan, dikelompokkan seperti menu dan disaring per peran.
 * Halaman yang tidak ada di menu sebuah peran tidak ditampilkan untuk peran itu.
 */

import {
    Activity,
    AlertTriangle,
    BarChart3,
    Bell,
    Bot,
    Boxes,
    Calculator,
    CalendarClock,
    CalendarDays,
    ClipboardCheck,
    ClipboardList,
    Compass,
    DatabaseBackup,
    FileSpreadsheet,
    Globe,
    Handshake,
    KeyRound,
    LayoutGrid,
    LibraryBig,
    LifeBuoy,
    MessageSquare,
    PackageCheck,
    PenSquare,
    Radio,
    Search,
    Settings,
    ShieldCheck,
    ShoppingBag,
    Smartphone,
    Sparkles,
    Store,
    Terminal,
    TrendingUp,
    UserPlus,
    Users,
    Video,
    type LucideIcon,
} from "lucide-react";
import type { TourRole } from "@/lib/page-tours";

export type GuideFeature = {
    key: string;
    name: string;
    /** Halaman fiturnya. Kosong untuk alat yang ada di setiap halaman. */
    href?: string | Partial<Record<TourRole, string>>;
    icon: LucideIcon;
    roles: TourRole[];
    summary: string | Partial<Record<TourRole, string>>;
    points: string[];
};

export type GuideCategory = {
    key: string;
    title: string;
    description: string;
    tone: string;
    features: GuideFeature[];
};

const ALL: TourRole[] = ["owner", "administrator", "karyawan"];
const OK: TourRole[] = ["owner", "karyawan"];

export const GUIDE_CATEGORIES: GuideCategory[] = [
    {
        key: "mulai",
        title: "Mulai hari",
        description: "Tempat pertama yang dibuka setiap pagi.",
        tone: "bg-blue-50 text-blue-700",
        features: [
            {
                key: "beranda",
                name: "Beranda",
                href: {
                    owner: "/owner",
                    administrator: "/admin",
                    karyawan: "/karyawan",
                },
                icon: LayoutGrid,
                roles: ALL,
                summary: {
                    owner: "Ringkasan bisnis hari ini dalam satu layar: omzet, pesanan, stok kritis, tugas tim, dan saran AI.",
                    administrator:
                        "Kontrol Sistem: kesehatan koneksi toko, alert, pemakaian token AI, dan tugas pemeliharaan.",
                    karyawan:
                        "Daftar kerja Anda hari ini: NOT dari Owner, tugas yang perlu dikerjakan, dan pintasan halaman.",
                },
                points: [
                    "Lihat angka penting hari ini tanpa membuka banyak halaman",
                    "Kartu berwarna menandai hal yang perlu ditindak",
                    "Klik kartu untuk langsung ke halaman detailnya",
                ],
            },
            {
                key: "not",
                name: "NOT dan Tugas",
                href: "/tasks",
                icon: ClipboardCheck,
                roles: OK,
                summary: {
                    owner: "Kirim NOT atau tugas ke tim, pantau progres, lalu ACC yang selesai atau minta revisi.",
                    karyawan:
                        "Semua NOT dan tugas untuk Anda, lengkap dengan ruang chat per tugas.",
                },
                points: [
                    "Setiap NOT punya ruang chat sendiri, bisa kirim foto, file, dan link video",
                    "Aktifkan Note supaya arahan penting tersimpan di tab Note",
                    "Not Timeline menyatukan tugas, jadwal LIVE, konten, dan upload",
                    "Upload Konten: kalender, persetujuan, Media Library, dan Analitik",
                ],
            },
            {
                key: "update-tim",
                name: "Update Tim",
                href: "/update-tim",
                icon: MessageSquare,
                roles: ["administrator"],
                summary: "Kabar dan pengumuman untuk seluruh tim.",
                points: [
                    "Baca dan balas kabar tim",
                    "Lampirkan file bila perlu",
                ],
            },
            {
                key: "riwayat",
                name: "Riwayat Aktivitas",
                href: "/riwayat-aktivitas",
                icon: Activity,
                roles: ALL,
                summary: "Catatan siapa melakukan apa dan kapan di CRM.",
                points: [
                    "Telusuri perubahan data per orang, modul, atau tanggal",
                    "Klik kabar untuk membuka halaman asalnya",
                ],
            },
        ],
    },
    {
        key: "penjualan",
        title: "Penjualan dan pelanggan",
        description:
            "Pesanan dari semua toko, chat pembeli, dan data pelanggan.",
        tone: "bg-emerald-50 text-emerald-700",
        features: [
            {
                key: "pesanan",
                name: "Pesanan",
                href: "/orders",
                icon: ShoppingBag,
                roles: OK,
                summary:
                    "Semua pesanan dari junso.id, TikTok Shop, Shopee, dan acara offline dalam satu daftar.",
                points: [
                    "Saring per toko, status, atau tanggal",
                    "Angka di menu menunjukkan pesanan yang siap dikirim",
                    "Buka pesanan untuk melihat produk, ongkir, dan riwayat status",
                ],
            },
            {
                key: "acara",
                name: "Acara Offline",
                href: "/orders?channel=offline_event",
                icon: CalendarDays,
                roles: ["owner"],
                summary:
                    "Pesanan dari bazar dan event dicatat terpisah supaya stok dan laporan tetap rapi.",
                points: [
                    "Catat penjualan di lokasi acara",
                    "Bandingkan hasil antar acara",
                ],
            },
            {
                key: "web-chat",
                name: "Chat Website",
                href: "/web-chat",
                icon: MessageSquare,
                roles: ALL,
                summary:
                    "Percakapan pengunjung junso.id. Bot menjawab otomatis memakai katalog dan Pusat Pengetahuan.",
                points: [
                    "Ambil alih saat bot minta bantuan",
                    "Angka merah di menu berarti ada pembeli menunggu",
                ],
            },
            {
                key: "website-admin",
                name: "Admin Website",
                href: "/website-admin",
                icon: Globe,
                roles: ["owner", "administrator"],
                summary:
                    "Panel admin junso.id dari CRM: verifikasi transfer, produk, voucher, member, dan halaman.",
                points: [
                    "Tab Pesanan langsung menampilkan transfer yang menunggu verifikasi",
                    "Ubah produk, foto, varian, voucher, dan testimoni",
                    "Semua perubahan tercatat di Riwayat Aktivitas",
                ],
            },
            {
                key: "wa",
                name: "Bot Grup WA",
                href: "/admin/wa-groups",
                icon: Bot,
                roles: ["owner", "administrator"],
                summary: "Bot menjawab pertanyaan di grup komunitas WhatsApp.",
                points: [
                    "Setujui grup baru sebelum bot boleh menjawab",
                    "Jadwalkan pengumuman, termasuk draf otomatis dari jadwal LIVE",
                    "Anggota cukup mengetik #promo, #stok, atau #cekpesanan",
                ],
            },
            {
                key: "pengetahuan",
                name: "Pusat Pengetahuan",
                href: "/pengetahuan",
                icon: LibraryBig,
                roles: ["owner", "administrator"],
                summary:
                    "Tulis info toko sekali, lalu Chat Website, bot WA, dan AI asisten memakainya untuk menjawab.",
                points: [
                    "Isi Publik boleh dibaca pelanggan, isi Internal hanya untuk tim",
                    "Matikan entri yang sudah tidak berlaku",
                ],
            },
            {
                key: "pelanggan",
                name: "Pelanggan",
                href: "/customers",
                icon: Users,
                roles: OK,
                summary:
                    "Data pelanggan dari semua toko dengan segmen belanja dan member Skin Club.",
                points: [
                    "Temukan pelanggan yang lama tidak belanja untuk diajak kembali",
                    "Lihat riwayat belanja per pelanggan",
                ],
            },
            {
                key: "analisis",
                name: "Analisis Penjualan",
                href: "/sales-analytics",
                icon: BarChart3,
                roles: OK,
                summary:
                    "Grafik penjualan per toko, per produk, dan per periode.",
                points: [
                    "Bandingkan minggu atau bulan untuk melihat tren",
                    "Temukan produk yang naik atau turun",
                ],
            },
        ],
    },
    {
        key: "marketing",
        title: "Marketing dan konten",
        description: "LIVE, konten video, kreator affiliate, dan tim AI.",
        tone: "bg-pink-50 text-pink-700",
        features: [
            {
                key: "tim-ai",
                name: "Tim AI Marketing",
                href: "/ai-marketing",
                icon: Sparkles,
                roles: ALL,
                summary:
                    "Tim agen AI untuk ide konten, naskah, caption, dan analisis video.",
                points: [
                    "Pilih agen dan beri arahan",
                    "Simpan hasil yang bagus untuk dipakai tim",
                ],
            },
            {
                key: "live",
                name: "LIVE dan Konten",
                href: "/live",
                icon: Video,
                roles: ALL,
                summary:
                    "Jadwal LIVE, performa LIVE, dan konten video TikTok serta Shopee.",
                points: [
                    "Lihat jam LIVE terbaik dan konten yang paling banyak menghasilkan pesanan",
                    "Rekap Host untuk membandingkan hasil tiap host",
                ],
            },
            {
                key: "affiliate",
                name: "Affiliate",
                href: "/affiliates",
                icon: UserPlus,
                roles: ALL,
                summary:
                    "Kreator affiliate, tautan pelacak, klik, pesanan, dan komisi.",
                points: [
                    "Pantau kreator yang paling menghasilkan",
                    "Lihat komisi per kreator",
                ],
            },
            {
                key: "affiliate-form",
                name: "Form Affiliate",
                href: "/affiliates/forms",
                icon: FileSpreadsheet,
                roles: ALL,
                summary: "Formulir pendaftaran kreator affiliate baru.",
                points: [
                    "Bagikan tautan formulir ke kreator",
                    "Lihat pendaftar yang masuk",
                ],
            },
            {
                key: "affiliate-auto-chat",
                name: "Auto-Chat Kreator",
                href: "/affiliates/auto-chat",
                icon: Sparkles,
                roles: ["owner", "administrator"],
                summary:
                    "Otomasi pesan outreach dan balasan AI untuk kreator TikTok Affiliate.",
                points: [
                    "Atur template outreach dan persetujuan pengiriman pesan",
                    "Pantau riwayat percakapan dan status balasan kreator",
                ],
            },
        ],
    },
    {
        key: "agen",
        title: "Agen AI SOP",
        description:
            "Agen AI yang membantu pekerjaan rutin. Agen hanya memberi draf, keputusan tetap di tim.",
        tone: "bg-violet-50 text-violet-700",
        features: [
            {
                key: "agen-marketplace",
                name: "Analisis Marketplace",
                href: "/agen/marketplace",
                icon: TrendingUp,
                roles: ALL,
                summary:
                    "Data Seller Center per produk dicocokkan dengan pesanan CRM, lalu agen memberi satu hambatan dan satu saran uji.",
                points: [
                    "Unggah ekspor Analisis Produk dari Seller Center",
                    "Unduh laporan CSV untuk dibahas",
                ],
            },
            {
                key: "agen-operasional",
                name: "Operasional dan Affiliate",
                href: "/agen/operasional",
                icon: Handshake,
                roles: ALL,
                summary:
                    "Catat kontak kreator, respons, form, dan follow-up tanpa terhitung dua kali.",
                points: [
                    "AI menyeleksi pendaftar dari screenshot dan memberi skor",
                    "Minta draf pesan follow-up, lalu kirim sendiri",
                ],
            },
            {
                key: "agen-qc",
                name: "QC dan Komplain",
                href: "/agen/qc",
                icon: PackageCheck,
                roles: ALL,
                summary: "Paket wajib lolos QC sebelum diserahkan ke kurir.",
                points: [
                    "Scan resi dan produk dengan kamera HP",
                    "Peringatan otomatis menjelang cutoff kurir",
                    "Catat komplain per SKU dan batch",
                ],
            },
            {
                key: "agen-konten",
                name: "Asisten Konten",
                href: "/agen/konten",
                icon: PenSquare,
                roles: ALL,
                summary:
                    "Agen membuat draf brief, ide, dan rundown. Tim menyetujui, menjadwalkan, lalu menandai tayang.",
                points: [
                    "Pilih jenis draf, platform, dan topik",
                    "Status draf maju satu langkah demi satu langkah",
                ],
            },
            {
                key: "agen-jadwal",
                name: "Jadwal AI",
                href: "/agen/jadwal",
                icon: CalendarClock,
                roles: ALL,
                summary:
                    "Unggah konten sekali, AI menulis caption dan memilih jam tayang tiap platform.",
                points: [
                    "Video, foto, carousel, atau teks saja",
                    "Tim menyetujui per platform sebelum diposting",
                    "Pengumuman LIVE otomatis 3 jam, 30 menit, dan saat mulai",
                ],
            },
        ],
    },
    {
        key: "gudang",
        title: "Gudang dan toko",
        description: "Stok, harga di tiap toko, dan pergerakan barang.",
        tone: "bg-amber-50 text-amber-700",
        features: [
            {
                key: "stok",
                name: "Stok Gudang",
                href: "/inventory",
                icon: Boxes,
                roles: ALL,
                summary: {
                    owner: "Stok semua produk, stok aman, dan harga di tiap toko. Owner juga melihat HPP dan nilai stok.",
                    administrator:
                        "Produk, stok, dan pemetaan SKU ke tiap toko online.",
                    karyawan:
                        "Cek stok produk, stok di toko online, dan produk yang hampir habis.",
                },
                points: [
                    "Angka merah di menu berarti ada stok menipis",
                    "Perubahan stok mengikuti izin akun Anda",
                ],
            },
            {
                key: "toko-promo",
                name: "Toko dan Promo",
                href: "/inventory?tab=toko",
                icon: Store,
                roles: ["owner", "administrator"],
                summary: "Harga dan promo produk di tiap toko online.",
                points: [
                    "Bandingkan harga antar toko",
                    "Pantau promo yang sedang berjalan",
                ],
            },
            {
                key: "gudang",
                name: "Gudang dan Acara",
                href: "/warehouse",
                icon: ClipboardList,
                roles: OK,
                summary:
                    "Barang masuk dari maklon, barang keluar untuk acara, dan riwayat pergerakan stok.",
                points: [
                    "Catat barang masuk dan keluar",
                    "Telusuri riwayat pergerakan per produk",
                ],
            },
        ],
    },
    {
        key: "keuangan",
        title: "Keuangan dan kontrol",
        description: "Khusus Owner.",
        tone: "bg-teal-50 text-teal-700",
        features: [
            {
                key: "finance",
                name: "Keuangan",
                href: "/finance",
                icon: Calculator,
                roles: ["owner"],
                summary:
                    "Omzet bersih, potongan marketplace, HPP, biaya iklan, dan laba.",
                points: [
                    "Laba sudah dipotong biaya TikTok Ads dan Meta Ads",
                    "Tarik biaya Meta Ads dengan tombol sinkron",
                ],
            },
            {
                key: "accurate",
                name: "Laporan Akuntansi",
                href: "/accurate",
                icon: FileSpreadsheet,
                roles: ["owner"],
                summary:
                    "Data dari Accurate dan analisis AI atas laporan akuntansi.",
                points: ["Baca ringkasan laporan dari AI"],
            },
            {
                key: "audit",
                name: "Audit Login",
                href: "/owner/audit",
                icon: ShieldCheck,
                roles: ["owner"],
                summary:
                    "Riwayat login tim: siapa, kapan, dan dari perangkat apa.",
                points: ["Cek login yang mencurigakan"],
            },
        ],
    },
    {
        key: "sistem",
        title: "Sistem dan keamanan",
        description:
            "Khusus Administrator: koneksi, kunci API, akun, dan cadangan.",
        tone: "bg-slate-100 text-slate-700",
        features: [
            {
                key: "alerts",
                name: "Alert Sistem",
                href: "/admin/alerts",
                icon: AlertTriangle,
                roles: ["administrator"],
                summary:
                    "Gangguan koneksi dan peringatan sistem yang perlu ditindak.",
                points: ["Setiap alert berisi langkah perbaikannya"],
            },
            {
                key: "laporan-asisten",
                name: "Laporan Asisten",
                href: "/admin/assistant-reports",
                icon: LifeBuoy,
                roles: ["administrator"],
                summary:
                    "Laporan tim tentang jawaban AI asisten yang kurang tepat.",
                points: ["Balas dan perbaiki jawaban AI dari sini"],
            },
            {
                key: "channels",
                name: "Toko Online",
                href: "/channels",
                icon: Radio,
                roles: ["administrator"],
                summary:
                    "Sambungkan dan cek koneksi junso.id, TikTok Shop, dan Shopee.",
                points: ["Sambungkan ulang bila kunci login kedaluwarsa"],
            },
            {
                key: "tokens",
                name: "Monitor Token dan AI",
                href: "/admin/tokens",
                icon: KeyRound,
                roles: ["administrator"],
                summary:
                    "Masa berlaku kunci login toko dan pemakaian token AI per hari, fitur, dan model.",
                points: ["Pantau kunci yang hampir kedaluwarsa"],
            },
            {
                key: "logs",
                name: "Log Sinkron dan Log Run",
                href: "/sync-logs",
                icon: Terminal,
                roles: ["administrator"],
                summary: "Catatan proses otomatis dan sinkron.",
                points: ["Pakai saat menelusuri gangguan"],
            },
            {
                key: "users",
                name: "Akun Tim",
                href: "/users",
                icon: Users,
                roles: ["administrator"],
                summary:
                    "Buat akun tim, atur peran dan izin, serta nonaktifkan akun yang tidak dipakai.",
                points: [
                    "Akun baru otomatis mendapat penjelasan lengkap saat login pertama",
                    "Tangani permintaan izin dan lupa kata sandi",
                ],
            },
            {
                key: "settings",
                name: "Setelan API",
                href: "/settings",
                icon: Settings,
                roles: ["administrator"],
                summary: "Kunci API toko online, AI, notifikasi, dan bot.",
                points: [
                    "Kunci rahasia tidak pernah ditampilkan ulang, isi hanya bila ingin mengganti",
                ],
            },
            {
                key: "backup",
                name: "Backup Data",
                href: "/admin/backups",
                icon: DatabaseBackup,
                roles: ["administrator"],
                summary: "Cadangan data CRM.",
                points: ["Buat cadangan baru atau unduh yang ada"],
            },
        ],
    },
    {
        key: "alat",
        title: "Ada di setiap halaman",
        description: "Alat yang selalu tersedia, di komputer maupun HP.",
        tone: "bg-indigo-50 text-indigo-700",
        features: [
            {
                key: "cari",
                name: "Cari cepat",
                icon: Search,
                roles: ALL,
                summary:
                    "Cari pesanan, produk, pelanggan, atau loncat ke halaman mana pun.",
                points: ["Tekan Ctrl + K dari mana saja"],
            },
            {
                key: "lonceng",
                name: "Lonceng notifikasi",
                icon: Bell,
                roles: ALL,
                summary: "Kabar baru untuk Anda dari semua modul.",
                points: [
                    "Klik kabar untuk membuka halamannya",
                    "Angka merah berarti ada yang belum dibaca",
                ],
            },
            {
                key: "asisten",
                name: "AI asisten",
                icon: Sparkles,
                roles: ALL,
                summary:
                    "Tanya data, SOP, atau minta dibuatkan file. Tombolnya di pojok kanan bawah.",
                points: [
                    "Aksi penting selalu tampil sebagai kartu yang harus Anda ACC dulu",
                    "Di HP bisa bicara lewat tombol mikrofon",
                ],
            },
            {
                key: "panduan",
                name: "Panduan",
                icon: Compass,
                roles: ALL,
                summary:
                    "Pusat Panduan ini, tur per halaman, dan catatan Yang baru.",
                points: ["Buka kapan saja dari tombol Panduan di bilah atas"],
            },
            {
                key: "aplikasi-hp",
                name: "Aplikasi HP CRM Junso",
                icon: Smartphone,
                roles: ALL,
                summary:
                    "Semua fitur website di HP Android, dengan notifikasi yang bergetar dan bisa dibalas.",
                points: [
                    "Notifikasi menyebut sumbernya: Grup NOT, Chat pribadi, modul, atau Peringatan sistem",
                    "Tombol Balas dan Tandai dibaca langsung dari notifikasi",
                    "Aplikasi menawarkan pembaruan sendiri saat ada versi baru",
                ],
            },
        ],
    },
];

export function featureHref(
    feature: GuideFeature,
    role: TourRole,
): string | null {
    if (!feature.href) return null;
    return typeof feature.href === "string"
        ? feature.href
        : (feature.href[role] ?? null);
}

export function featureSummary(feature: GuideFeature, role: TourRole): string {
    if (typeof feature.summary === "string") return feature.summary;
    return feature.summary[role] ?? Object.values(feature.summary)[0] ?? "";
}

export function categoriesFor(role: TourRole): GuideCategory[] {
    return GUIDE_CATEGORIES.map((c) => ({
        ...c,
        features: c.features.filter((f) => f.roles.includes(role)),
    })).filter((c) => c.features.length > 0);
}

/** Langkah pertama yang disarankan untuk akun baru, sesuai peran. */
export const FIRST_STEPS: Record<
    TourRole,
    { title: string; body: string; href?: string }[]
> = {
    owner: [
        {
            title: "Buka Beranda setiap pagi",
            body: "Omzet, pesanan, stok kritis, dan tugas tim hari ini.",
            href: "/owner",
        },
        {
            title: "Kirim NOT pertama ke tim",
            body: "Tugas, arahan, atau catatan, lengkap dengan ruang chat.",
            href: "/tasks",
        },
        {
            title: "Cek Keuangan",
            body: "Laba bersih yang sudah dipotong potongan marketplace dan biaya iklan.",
            href: "/finance",
        },
    ],
    administrator: [
        {
            title: "Cek Kontrol Sistem",
            body: "Koneksi toko, alert, dan pemakaian token AI.",
            href: "/admin",
        },
        {
            title: "Rapikan Akun Tim",
            body: "Peran dan izin setiap orang, serta permintaan yang menunggu.",
            href: "/users",
        },
        {
            title: "Pastikan Toko Online tersambung",
            body: "Sambungkan ulang toko yang kuncinya kedaluwarsa.",
            href: "/channels",
        },
    ],
    karyawan: [
        {
            title: "Buka Beranda",
            body: "Daftar kerja dan NOT untuk Anda hari ini.",
            href: "/karyawan",
        },
        {
            title: "Kerjakan NOT",
            body: "Balas di ruang chat, lampirkan bukti, lalu tandai selesai.",
            href: "/tasks",
        },
        {
            title: "Pasang aplikasi HP",
            body: "Notifikasi NOT bergetar di HP dan bisa langsung dibalas. Unduh dan cara pasangnya ada di halaman Unduh Aplikasi.",
            href: "/unduh-aplikasi",
        },
    ],
};
