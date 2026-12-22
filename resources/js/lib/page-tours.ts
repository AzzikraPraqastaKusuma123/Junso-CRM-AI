/**
 * Isi panduan per halaman dan per peran untuk tombol "Panduan".
 *
 * Tiap halaman punya pembuka sesuai peran dan langkah khusus yang menyorot
 * elemen asli. Sesudah itu panduan otomatis menyorot tombol aksi, tab, dan
 * setiap kartu di halaman beserta keterangannya, jadi halaman yang belum
 * ditulis di sini tetap punya panduan.
 */

export type TourRole = "owner" | "administrator" | "karyawan";

export type TourTarget = {
    /** Selektor CSS. Boleh beberapa, dipisah koma; yang pertama terlihat dipakai. */
    selector?: string;
    /** Atau cari elemen yang teksnya memuat kata ini. */
    text?: string;
    /** Batas pencarian teks, bawaan: isi halaman. */
    scope?: string;
};

export type TourStep = TourTarget & {
    title: string;
    body: string;
    roles?: TourRole[];
    /** "click": pengguna harus menekan elemen yang disorot untuk lanjut. */
    action?: "click";
};

export type PageTour = {
    /** Cocok bila alamat sama persis, atau diawali pola yang berakhiran "*". */
    match: string[];
    name: string;
    intro: Partial<Record<TourRole | "default", string>>;
    steps?: TourStep[];
};

const MAIN = "main";

export const PAGE_TOURS: PageTour[] = [
    {
        match: ["/owner"],
        name: "Beranda Owner",
        intro: {
            default:
                "Ringkasan bisnis hari ini dalam satu layar: omzet, pesanan, stok kritis, tugas tim, dan saran dari AI asisten. Mulai hari dari sini.",
        },
    },
    {
        match: ["/admin"],
        name: "Kontrol Sistem",
        intro: {
            default:
                "Pusat kendali Administrator: kesehatan koneksi toko, alert, pemakaian token AI, dan tugas pemeliharaan. Cek halaman ini setiap pagi.",
        },
    },
    {
        match: ["/karyawan"],
        name: "Beranda Karyawan",
        intro: {
            default:
                "Daftar kerja Anda hari ini: NOT dari Owner, tugas yang perlu dikerjakan, dan pintasan ke halaman yang paling sering dipakai.",
        },
    },
    {
        match: ["/tasks", "/tasks/*"],
        name: "NOT dan Tugas",
        intro: {
            owner: "Kirim NOT atau tugas ke tim, pantau progres, lalu ACC tugas yang sudah selesai atau minta revisi.",
            administrator:
                "Lihat dan kelola NOT tim. Administrator membantu memastikan tugas berjalan dan akun tim benar.",
            karyawan:
                "Semua NOT dan tugas untuk Anda. Buka tugas, kerjakan, lampirkan hasil, lalu tandai selesai supaya Owner bisa ACC.",
        },
    },
    {
        match: ["/orders", "/orders/*"],
        name: "Pesanan",
        intro: {
            default:
                "Semua pesanan dari website junso.id, TikTok Shop, Shopee, dan acara offline dalam satu daftar. Saring per toko, status, atau tanggal, lalu buka pesanan untuk detailnya.",
        },
        steps: [
            {
                text: "Acara Offline",
                scope: MAIN,
                title: "Pesanan acara offline",
                body: "Pesanan dari bazar atau event dicatat terpisah supaya stok dan laporan tetap rapi.",
                roles: ["owner"],
            },
        ],
    },
    {
        match: ["/website-admin"],
        name: "Admin Website",
        intro: {
            default:
                "Panel admin junso.id langsung dari CRM: verifikasi transfer, status pesanan, Skin Club, member, voucher, testimoni, halaman, produk, dan pengaturan toko. Semua perubahan tercatat di Riwayat Aktivitas.",
        },
        steps: [
            {
                selector: '[role="tablist"]',
                scope: MAIN,
                title: "Pindah bagian",
                body: "Setiap tab adalah satu bagian admin website. Tab Pesanan langsung menampilkan transfer yang menunggu verifikasi.",
            },
            {
                text: "Produk",
                scope: '[role="tablist"]',
                title: "Coba buka tab Produk",
                body: "Klik tab Produk yang disorot. Di sini Anda bisa menambah dan mengubah produk website, termasuk foto dan varian.",
                action: "click",
            },
        ],
    },
    {
        match: ["/web-chat", "/web-chat/*"],
        name: "Chat Website",
        intro: {
            default:
                "Percakapan pengunjung junso.id. Bot menjawab otomatis memakai katalog dan Pusat Pengetahuan. Bila bot minta bantuan, ambil alih dan balas langsung dari sini.",
        },
    },
    {
        match: ["/admin/wa-groups"],
        name: "Bot Grup WA",
        intro: {
            owner: "Bot menjawab pertanyaan di grup komunitas WhatsApp. Owner bisa menyetujui grup, membalas sebagai admin, menjadwalkan pengumuman, dan membaca rangkuman mingguan.",
            administrator:
                "Atur gerbang WhatsApp, kunci pengaman webhook, dan cara bot membalas. Setujui grup baru sebelum bot boleh menjawab di sana.",
        },
        steps: [
            {
                selector: '[data-tour="wa-summary"]',
                title: "Rangkuman 7 hari",
                body: "Jumlah pertanyaan, yang dijawab bot, yang butuh admin, dan produk yang paling sering ditanyakan.",
            },
            {
                selector: '[data-tour="wa-announcement-form"]',
                title: "Pengumuman terjadwal",
                body: "Tulis pengumuman, pilih grup dan waktunya. Tombol draf LIVE mengisi otomatis dari jadwal LIVE terdekat.",
            },
            {
                selector: '[data-tour="wa-commands"]',
                title: "Perintah singkat",
                body: "Anggota cukup mengetik #promo, #stok, #jadwallive, #skinclub, atau #cekpesanan. Info pesanan selalu dikirim lewat chat pribadi, tidak pernah di grup.",
            },
        ],
    },
    {
        match: ["/pengetahuan"],
        name: "Pusat Pengetahuan",
        intro: {
            default:
                "Tulis info toko sekali, lalu Chat Website, bot grup WA, dan AI asisten memakainya untuk menjawab. Isi publik boleh dibaca pelanggan, isi internal hanya untuk tim.",
        },
        steps: [
            {
                selector: '[data-tour="knowledge-add"]',
                title: "Tambah pengetahuan",
                body: "Klik tombol yang disorot untuk membuka formulir.",
                action: "click",
            },
            {
                selector: '[data-tour="knowledge-form"]',
                title: "Isi formulir",
                body: "Tulis judul berupa pertanyaan pelanggan, lalu jawaban lengkapnya. Pilih Publik bila pelanggan boleh tahu, atau Internal tim untuk SOP.",
            },
            {
                selector: '[data-tour="knowledge-list"], [data-tour="knowledge-search"]',
                title: "Daftar dan pencarian",
                body: "Semua pengetahuan tersimpan di sini. Matikan entri yang sudah tidak berlaku supaya bot tidak memakainya lagi.",
            },
        ],
    },
    {
        match: ["/agen/marketplace"],
        name: "Analisis Marketplace",
        intro: {
            default:
                "Agen untuk Neneng dan Owner. Data Seller Center per produk dicocokkan dengan pesanan di CRM, lalu agen memberi satu hambatan dan satu saran uji. Data kosong ditulis belum tersedia, bukan nol.",
        },
        steps: [
            { selector: '[data-tour="agent-menu"]', title: "Menu agen SOP", body: "Pindah cepat antara Analisis Marketplace, Operasional dan Affiliate, QC Pesanan, dan Asisten Konten." },
            { selector: '[data-tour="agent-limits"]', title: "Batas akses agen", body: "Agen hanya memberi draf dan peringatan. HPP dan data pribadi pembeli tidak pernah dikirim ke AI." },
            { selector: '[data-tour="mp-import"]', title: "Unggah Seller Center", body: "Klik untuk membuka formulir unggah ekspor Analisis Produk dari Seller Center.", action: "click" },
            { selector: '[data-tour="mp-filters"]', title: "Periode dan toko", body: "Pilih rentang tanggal dan toko yang sama dengan ekspor, lalu tekan Tampilkan." },
            { selector: '[data-tour="mp-ai"]', title: "Ringkasan agen", body: "Agen merangkum, memilih satu hambatan terbesar, dan satu uji 7 hari yang bisa diukur." },
            { selector: '[data-tour="mp-table"]', title: "Per produk", body: "Klik, pesanan dibayar, dan selesai dari Seller Center di samping angka CRM. Label Cocok menunjukkan apakah kedua sumber sama." },
            { selector: '[data-tour="mp-report"]', title: "Unduh laporan", body: "Laporan CSV untuk dibahas bersama Neneng dan Owner." },
        ],
    },
    {
        match: ["/agen/operasional"],
        name: "Operasional dan Affiliate",
        intro: {
            default:
                "Agen untuk Fikri, Elisya, dan Neneng. Satu akun kreator hanya dihitung sekali sebagai kontak pertama, lalu respons, form, dan follow-up dihitung terpisah.",
        },
        steps: [
            { selector: '[data-tour="ops-add"]', title: "Catat kontak pertama", body: "Klik untuk membuka formulir kontak kreator baru.", action: "click" },
            { selector: '[data-tour="ops-form"]', title: "Isi kontak", body: "Tulis akun kreator dan PIC. Bila akun itu sudah pernah dikontak, sistem menolak supaya tidak terhitung dua kali." },
            { selector: '[data-tour="ops-stats"]', title: "Hitungan terpisah", body: "Kontak pertama unik, respons, form, dan follow-up dihitung sendiri-sendiri. Form tanpa kontak tercatat berarti ada kontak yang lupa dicatat." },
            { selector: '[data-tour="ops-screen"]', title: "Seleksi pendaftar AI", body: "AI membaca followers dan penjualan TikTok Shop dari screenshot pendaftar. Persen dihitung rumus tetap. Prioritas membunyikan lonceng, lalu tim yang menekan Terima atau Tolak." },
            { selector: '[data-tour="ops-list"]', title: "Daftar kreator", body: "Tandai sudah membalas, catat follow-up, dan minta draf pesan. Draf tidak dikirim otomatis, salin lalu kirim sendiri." },
            { selector: '[data-tour="ops-report"]', title: "Unduh laporan", body: "Laporan CSV per periode dan per PIC." },
        ],
    },
    {
        match: ["/agen/qc"],
        name: "QC Pesanan dan Komplain",
        intro: {
            default:
                "Paket wajib lolos QC sebelum diserahkan ke kurir. Resi tidak cocok, bukti fisik kurang, atau produk gagal cek berarti Tahan QC. Hanya checker yang ditunjuk boleh meloloskan.",
        },
        steps: [
            { selector: '[data-tour="qc-add"]', title: "Paket baru", body: "Klik untuk membuka formulir paket baru.", action: "click" },
            { selector: '[data-tour="qc-form"]', title: "Data paket", body: "Isi jam masuk, batas kirim platform, cutoff kurir, SKU dan jumlah, packer, dan checker. Packer dan checker harus orang berbeda. Jangan isi nama pembeli." },
            { selector: '[data-tour="qc-alerts"]', title: "Peringatan", body: "Pesanan menjelang cutoff, serah-terima belum tercatat, dan komplain berulang. Setiap peringatan berisi alasan, PIC, dan tindak lanjut, dan dikirim ke lonceng Elisya dan Neneng." },
            { selector: '[data-tour="qc-late"]', title: "Lewat cutoff dipisah", body: "Pesanan lewat cutoff yang sudah dipacking dipisah dari yang belum dikerjakan." },
            { selector: '[data-tour="qc-actions"]', title: "Alur kerja paket", body: "Mulai packing, Cek dan scan untuk resi, batch, exp, dan foto bukti, lalu checker menekan Loloskan QC. Resi tercetak dicatat terpisah, serah-terima wajib scan resi di depan kurir." },
            { selector: '[data-tour="qc-import"]', title: "Tarik pesanan TikTok", body: "Pesanan TikTok Shop yang siap dikirim masuk antrean QC otomatis tiap 10 menit, lengkap dengan batas kirim platform dari TikTok. Tombol ini untuk menarik sekarang juga. Pesanan saat Live berlangsung ditandai TikTok Live." },
            { selector: '[data-tour="qc-demo"]', title: "Uji dummy", body: "Membuat 10 paket TikTok Live dari satu produk dengan skenario resi salah, foto kosong, resi tanpa serah-terima, dan lewat cutoff." },
            { selector: '[data-tour="qc-test"]', title: "Hasil uji", body: "Tabel yang diharapkan dan yang terjadi untuk setiap skenario. Pakai untuk demo ke Neneng dan Owner." },
            { selector: '[data-tour="qc-complaint-add"]', title: "Komplain", body: "Catat komplain per SKU dan batch. Dua komplain pada batch sama dalam 30 hari memicu peringatan." },
            { selector: '[data-tour="qc-settings"]', title: "Setelan peringatan", body: "Owner dan Administrator memilih penerima dan berapa menit sebelum cutoff peringatan dikirim.", roles: ["owner", "administrator"] },
        ],
    },
    {
        match: ["/agen/konten"],
        name: "Asisten Konten",
        intro: {
            default:
                "Agen untuk Fahmi, Fikri, Carlos, dan Neneng. Agen membuat draf brief, ide, dan rundown. Draf disetujui, dijadwalkan, lalu ditandai tayang oleh tim. Agen tidak pernah memposting.",
        },
        steps: [
            { selector: '[data-tour="content-form"]', title: "Buat draf", body: "Pilih jenis brief, ide, atau rundown, platform, dan tulis topiknya." },
            { selector: '[data-tour="content-wave"]', title: "Konten Wave", body: "Centang untuk konten Wave. Pilihan produk dikunci kosong dan agen dilarang menyebut produk." },
            { selector: '[data-tour="content-generate"]', title: "Minta draf", body: "Agen menulis draf yang bisa diedit sebelum disimpan." },
            { selector: '[data-tour="content-status"]', title: "Status terpisah", body: "Draf, disetujui, terjadwal, dan tayang dihitung terpisah. Status hanya maju satu langkah." },
            { selector: '[data-tour="content-list"]', title: "Daftar konten", body: "Owner atau pemegang izin jadwal konten menyetujui. Setelah tayang, tempel tautannya sebagai bukti." },
        ],
    },
    {
        match: ["/agen/jadwal"],
        name: "Jadwal AI",
        intro: {
            default:
                "Unggah video sekali, AI membuat caption tiap platform dan memilih tanggal serta jam tayang WIB. Tim menyetujui per platform, lalu mesin posting Content Planner yang memposting. AI tidak memposting sendiri.",
        },
        steps: [
            { selector: '[data-tour="schedule-connections"]', title: "Sambungan platform", body: "Hijau berarti siap posting. Threads disambungkan Administrator. Posting hanya berjalan dari hosting." },
            { selector: '[data-tour="schedule-kind"]', title: "Jenis postingan", body: "Video dari Content Planner, foto, carousel 2 sampai 10 foto, atau teks saja. Teks saja hanya ke Facebook dan Threads." },
            { selector: '[data-tour="schedule-form"]', title: "Pilih konten", body: "Untuk video, pilih konten dari Content Planner yang sudah APPROVED. AI menonton videonya dulu, lonceng berbunyi saat draf siap." },
            { selector: '[data-tour="schedule-video"]', title: "Unggah video sekali", body: "Satu video dipakai untuk semua platform. Maksimal 200 MB, MP4 atau MOV untuk Meta dan Threads." },
            { selector: '[data-tour="schedule-platforms"]', title: "Pilih platform", body: "TikTok, Instagram, Facebook, dan Threads. Tiap platform dapat caption dan jam sendiri." },
            { selector: '[data-tour="schedule-plans"]', title: "Periksa dan setujui", body: "Ubah caption, tanggal, atau jam bila perlu, lalu tekan Setujui dan jadwalkan per platform. Untuk TikTok pilih privasi dan centang persetujuan musik." },
            { selector: '[data-tour="schedule-live"]', title: "Pengumuman LIVE", body: "AI menulis pengumuman untuk 3 jam sebelum, 30 menit sebelum, dan saat LIVE mulai. Unggah poster untuk Instagram, pilih kanal, lalu setujui sekali." },
        ],
    },
    {
        match: ["/inventory"],
        name: "Stok Gudang",
        intro: {
            owner: "Stok semua produk, stok aman, dan harga di tiap toko. Owner juga melihat HPP dan nilai stok.",
            administrator:
                "Stok semua produk dan pemetaan SKU ke tiap toko online. Pastikan sinkron stok berjalan.",
            karyawan:
                "Cek stok produk, stok di toko online, dan produk yang hampir habis. Perubahan stok mengikuti izin akun Anda.",
        },
    },
    {
        match: ["/warehouse"],
        name: "Gudang",
        intro: {
            default:
                "Barang masuk dari maklon, barang keluar untuk acara, dan riwayat pergerakan stok gudang.",
        },
    },
    {
        match: ["/sales-analytics"],
        name: "Analisis Penjualan",
        intro: {
            default:
                "Grafik penjualan per toko, per produk, dan per periode. Bandingkan minggu atau bulan untuk melihat tren.",
        },
    },
    {
        match: ["/live", "/live/*"],
        name: "LIVE dan Konten",
        intro: {
            default:
                "Jadwal LIVE, performa LIVE, dan konten video TikTok serta Shopee. Lihat jam LIVE terbaik dan konten yang paling banyak menghasilkan pesanan.",
        },
    },
    {
        match: ["/ai-marketing", "/ai-marketing/*"],
        name: "Tim AI Marketing",
        intro: {
            default:
                "Tim agen AI untuk ide konten, naskah, caption, dan analisis video. Pilih agen, beri arahan, lalu simpan hasil yang bagus.",
        },
    },
    {
        match: ["/customers", "/customers/*"],
        name: "Pelanggan",
        intro: {
            default:
                "Data pelanggan dari semua toko dengan segmen belanja, member Skin Club, dan pelanggan yang lama tidak belanja untuk diajak kembali.",
        },
    },
    {
        match: ["/affiliates", "/affiliates/*"],
        name: "Affiliate",
        intro: {
            default:
                "Kreator affiliate, tautan pelacak, klik, pesanan, dan komisi. Halaman Form Affiliate untuk pendaftaran kreator baru.",
        },
    },
    {
        match: ["/finance", "/finance/*"],
        name: "Keuangan",
        intro: {
            owner: "Laporan keuangan khusus Owner: omzet bersih, potongan marketplace, HPP, dan laba.",
        },
    },
    {
        match: ["/accurate", "/accurate/*"],
        name: "Laporan Akuntansi",
        intro: {
            owner: "Data dari Accurate dan analisis AI atas laporan akuntansi.",
        },
    },
    {
        match: ["/riwayat-aktivitas"],
        name: "Riwayat Aktivitas",
        intro: {
            default:
                "Catatan siapa melakukan apa dan kapan di CRM. Pakai untuk menelusuri perubahan data.",
        },
    },
    {
        match: ["/update-tim"],
        name: "Update Tim",
        intro: {
            default: "Kabar dan pengumuman untuk seluruh tim.",
        },
    },
    {
        match: ["/channels", "/channels/*"],
        name: "Toko Online",
        intro: {
            default:
                "Sambungkan dan cek status koneksi website junso.id, TikTok Shop, dan Shopee. Bila kunci login kedaluwarsa, sambungkan ulang dari sini.",
        },
    },
    {
        match: ["/users", "/users/*"],
        name: "Akun Tim",
        intro: {
            default:
                "Buat akun tim, atur peran dan izin, serta nonaktifkan akun yang tidak dipakai lagi.",
        },
    },
    {
        match: ["/settings", "/settings/*"],
        name: "Setelan API",
        intro: {
            default:
                "Kunci API toko online, AI, notifikasi, dan bot. Kunci rahasia tidak pernah ditampilkan ulang; isi hanya bila ingin mengganti.",
        },
        steps: [
            {
                selector: '[data-tour="settings-ai-engine"]',
                title: "Mesin AI per tugas",
                body: "Isi model berat bila ingin analisis rumit memakai model yang lebih pintar, dan batasi token per orang supaya kuota tim tidak habis oleh satu akun.",
            },
        ],
    },
    {
        match: ["/admin/alerts"],
        name: "Alert Sistem",
        intro: { default: "Gangguan koneksi dan peringatan sistem yang perlu ditindak." },
    },
    {
        match: ["/admin/tokens"],
        name: "Monitor Token dan AI",
        intro: {
            default:
                "Masa berlaku kunci login toko dan pemakaian token AI per hari, per fitur, dan per model.",
        },
    },
    {
        match: ["/admin/backups"],
        name: "Backup Data",
        intro: { default: "Cadangan data CRM. Unduh atau buat cadangan baru." },
    },
    {
        match: ["/admin/run-logs", "/sync-logs"],
        name: "Log",
        intro: { default: "Catatan proses otomatis dan sinkron. Pakai saat menelusuri gangguan." },
    },
    {
        match: ["/admin/assistant-reports"],
        name: "Laporan Asisten",
        intro: { default: "Laporan tim tentang jawaban AI asisten yang kurang tepat. Balas dan perbaiki dari sini." },
    },
    {
        match: ["/owner/audit"],
        name: "Audit Login",
        intro: { owner: "Riwayat login tim: siapa, kapan, dan dari perangkat apa." },
    },
];

export function findTour(path: string): PageTour | null {
    const clean = path.split("?")[0].replace(/\/+$/, "") || "/";
    let best: { tour: PageTour; score: number } | null = null;
    for (const tour of PAGE_TOURS) {
        for (const m of tour.match) {
            const wildcard = m.endsWith("/*");
            const base = wildcard ? m.slice(0, -2) : m;
            const hit = wildcard
                ? clean === base || clean.startsWith(`${base}/`)
                : clean === base;
            if (hit && (!best || base.length > best.score)) {
                best = { tour, score: base.length };
            }
        }
    }
    return best?.tour ?? null;
}

/** Langkah umum: menu, cari, notifikasi, NOT, AI asisten, dan tombol panduan. */
export function commonSteps(role: TourRole): TourStep[] {
    return [
        {
            selector: 'nav[aria-label="Menu utama"], nav[aria-label="Navigasi Mobile"]',
            title: "Menu sesuai peran Anda",
            body: "Menu hanya menampilkan halaman yang boleh dibuka akun Anda.",
        },
        {
            selector: '[aria-label="Cari"], [aria-label="Cari dan loncat menu cepat"]',
            title: "Cari cepat",
            body: "Cari pesanan, produk, pelanggan, atau loncat ke halaman mana pun. Tekan Ctrl + K dari mana saja.",
        },
        {
            selector: '[aria-label^="Notifikasi"]',
            title: "Lonceng notifikasi",
            body:
                role === "karyawan"
                    ? "NOT baru, balasan, dan kabar untuk Anda muncul di sini."
                    : "Peringatan penting muncul di sini: transfer menunggu verifikasi, grup WA butuh admin, penjualan turun, dan alert sistem.",
        },
        {
            selector: '[aria-label="Buat Note"]',
            title: "Buat NOT",
            body: "Kirim NOT atau tugas ke tim dari halaman mana pun.",
            roles: ["owner"],
        },
        {
            selector: '[aria-label="Buka asisten"]',
            title: "AI asisten",
            body: "Klik tombol yang disorot untuk membuka AI asisten.",
            action: "click",
        },
        {
            selector: '[aria-label="Pertanyaan untuk asisten"]',
            title: "Tanya apa saja",
            body:
                role === "karyawan"
                    ? "Tanya stok, pesanan, SOP toko, atau minta dibuatkan file Excel. Tombol mikrofon untuk bicara bila memakai HP."
                    : "Tanya data, strategi, atau minta tindakan. Aksi seperti menerima pembayaran, membalas grup WA, atau kirim NOT selalu tampil sebagai kartu yang harus Anda ACC dulu.",
        },
        {
            selector: '[data-tour="page-tour-button"]',
            title: "Panduan kapan saja",
            body: "Tekan tombol ini di halaman mana pun untuk mengulang panduan halaman tersebut.",
        },
    ];
}
