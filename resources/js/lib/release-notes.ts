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
        version: "2026.12.30",
        date: "30 Desember 2026",
        title: "Asisten Junso lebih pintar soal marketing",
        summary:
            "Pesan ke Asisten Junso sekarang bisa sampai 8.000 huruf, jawabannya lebih panjang dan lebih dalam, dan Asisten bisa menjelaskan ilmu marketing umum walau tidak ada di dasbor.",
        items: [
            {
                tag: "Lebih baik",
                title: "Pesan panjang sampai 8.000 huruf",
                body: "Tempel brand guideline, brand values, brief, skrip, atau hasil riset sekaligus. Asisten membaca semuanya, merangkum intinya, lalu mengerjakan permintaan Anda. Penghitung huruf muncul di bawah kolom ketik saat pesan sudah panjang.",
            },
            {
                tag: "Baru",
                title: "Ilmu marketing di luar dasbor",
                body: "Tanyakan teori dan strategi marketing, branding, copywriting, psikologi konsumen, riset kompetitor, tren media sosial, iklan digital, atau LIVE selling. Asisten menjawab sebagai pakar dengan kerangka yang jelas lalu menghubungkannya ke Junso. Angka Junso tetap diambil dari data asli.",
                roles: ["owner", "karyawan"],
            },
            {
                tag: "Perbaikan",
                title: "Asisten tidak gagal lagi saat membaca data",
                body: "Kadang Asisten gagal menjawab saat memakai alat data tanpa isian. Sekarang sudah diperbaiki.",
            },
        ],
    },
    {
        version: "2026.12.29",
        date: "29 Desember 2026",
        title: "Analisis Link konten video di AI Marketing",
        summary:
            "Tempel link video dari TikTok, Instagram, Facebook, YouTube, Shopee Video, atau Threads. AI membedah hook, alur, CTA, dan alasan performanya, lalu memberi 3 saran dan ide versi baru.",
        items: [
            {
                tag: "Baru",
                title: "Tab Analisis Link",
                body: "Semua akun bisa memakainya. Buka AI Marketing lalu pilih tab Analisis Link. Tempel sampai 5 link sekaligus. Konten Junso dibandingkan dengan rata-rata akun selama 90 hari. AI menonton video penuh untuk YouTube publik, konten Instagram dan Facebook milik Junso, dan rekaman layar yang dipasang. Konten TikTok dan Shopee Junso dibaca dari sampul, caption, dan angka. Konten akun lain juga bisa dianalisis: TikTok dibaca dari halaman publik lengkap dengan angka, komentar, dan video penuh. Instagram akun bisnis atau kreator dibaca lewat akun Instagram Junso. YouTube memakai kunci YouTube Data API di Setelan API untuk angka dan komentar. Facebook, Threads, dan Shopee dibaca dari sampul dan caption. Bila halaman tidak terbaca, AI meminta rekaman layar.",
                href: "/ai-marketing?tab=link",
            },
            {
                tag: "Baru",
                title: "Konten terbaik dan terlemah minggu ini",
                body: "Tiga konten Junso dengan views tertinggi dan tiga terendah tampil dengan tombol Analisis. AI hanya berjalan saat tombol ditekan, dengan jatah 30 analisis per orang per hari.",
                href: "/ai-marketing?tab=link",
            },
            {
                tag: "Baru",
                title: "Buat versi baru dari analisis",
                body: "Dari hasil analisis, tekan Buat versi baru supaya brief Tim AI terbuka dengan catatan kekuatan konten, hook, dan ide versi baru yang sudah terisi.",
                href: "/ai-marketing?tab=link",
            },
        ],
    },
    {
        version: "2026.12.28",
        date: "28 Desember 2026",
        title: "Absensi karyawan dengan zona kantor dan skor bukti foto",
        summary:
            "Karyawan kini absen masuk dan pulang dari CRM atau aplikasi HP. Jam diambil dari server. Berada di dalam radius kantor PT Bangun Prima Makmur memberi skor bukti 60%, dan foto yang memperlihatkan tulisan PT Bangun Prima Makmur menjadikannya 100%.",
        items: [
            {
                tag: "Baru",
                title: "Absen masuk dan pulang",
                body: "Buka menu Absensi, tekan Absen Masuk, lalu foto tulisan PT Bangun Prima Makmur di pintu kantor langsung dari kamera. Jam absen memakai jam server WIB, jadi tidak bisa diubah dari HP. Izin, sakit, cuti, dan dinas luar diajukan dari halaman yang sama.",
                roles: ["karyawan"],
                href: "/absensi",
            },
            {
                tag: "Baru",
                title: "Skor bukti kehadiran 60% dan 100%",
                body: "Lokasi di dalam radius kantor memberi 60%. AI membaca tulisan di foto, lalu server mencocokkannya dengan PT Bangun Prima Makmur untuk menambah 40% menjadi 100%. Karyawan melihat kantor tujuan, jarak dari posisinya lewat tombol Cek posisi saya, dan skor buktinya. Kamera langsung terbuka saat Absen Masuk, dan peta menampilkan titik kantor, lingkaran merah radius absen, dan titik karyawan untuk karyawan maupun Owner. Admin bisa menggeser pin kantor di peta dan mengatur besar radius di Kontrol.",
                href: "/absensi",
            },
            {
                tag: "Baru",
                title: "Absensi Tim dan antrean review",
                body: "Papan kehadiran hari ini, antrean foto atau lokasi yang perlu dicek, persetujuan pengajuan, skor disiplin bulanan, pola keterlambatan, analisis AI, dan ekspor CSV.",
                roles: ["owner", "administrator"],
                href: "/absensi?tab=tim",
            },
            {
                tag: "Baru",
                title: "Kontrol Absensi untuk Admin",
                body: "Atur lokasi kantor dan radius zona, foto patokan, jam kerja, hari libur, jadwal khusus per karyawan, batas skor AI, IP Wi-Fi kantor, dan koreksi manual yang tercatat di riwayat.",
                roles: ["administrator"],
                href: "/absensi?tab=kontrol",
            },
            {
                tag: "Baru",
                title: "Peta langsung, story absensi, dan akumulasi",
                body: "Owner melihat titik karyawan di peta secara langsung sejak absen masuk sampai absen pulang, hijau di dalam radius dan merah di luar. Setiap karyawan punya story absensi harian: jam masuk, foto, keluar dan kembali ke zona, sampai pulang. Akumulasi bulanan dan tahunan menghitung telat, total menit telat, alpha, izin, sakit, cuti, dan dinas luar.",
                roles: ["owner", "administrator"],
                href: "/absensi?tab=tim",
            },
            {
                tag: "Baru",
                title: "Tanda merah dan peringatan telat",
                body: "Lewat jam 09.00 tercatat telat. Bila 30 menit setelah jam masuk belum absen, menu Absensi menyala merah dan karyawan serta Owner mendapat notifikasi. Telat lebih dari 5 kali dalam sebulan memunculkan peringatan dengan ringkasan AI untuk Owner.",
                href: "/absensi",
            },
            {
                tag: "Baru",
                title: "Absen di depan ruko Lion Parcel R-9",
                body: "Bila tulisan PT Bangun Prima Makmur tidak terlihat, foto di depan ruko juga sah. Minimal 2 dari 3 tanda harus terbaca persis dengan letak yang sama seperti foto contoh: tulisan LION PARCEL PERMATA KOTA, nomor 08118181828, dan papan R-9. Nilainya sama 100% seperti tulisan PT, wajah tetap wajib. Foto patokan sekarang bisa sampai 8, untuk pintu kantor dan depan ruko.",
                href: "/absensi",
            },
            {
                tag: "Baru",
                title: "Story absensi di Akun Tim",
                body: "Setiap karyawan di Akun Tim punya tombol Story. Isinya linimasa hari terpilih dan rekap absen datang dan pulang setiap hari dalam sebulan, lengkap dengan hari, tanggal, lama kerja, dan status telat, izin, atau alpha. Foto datang dan foto pulang tampil di setiap hari, termasuk saat telat dengan bingkai kuning, dan bisa diperbesar.",
                roles: ["administrator"],
                href: "/users",
            },
            {
                tag: "Baru",
                title: "Pop up Aktifkan lokasi GPS",
                body: "Bila GPS di HP mati atau izin lokasi belum diberikan, halaman Absensi langsung memunculkan pop up dengan langkah singkat dan tombol Aktifkan lokasi GPS. Di aplikasi CRM Junso 1.3.7 tombol itu membuka pengaturan Lokasi atau izin aplikasi. Setelah lokasi menyala, pop up tertutup sendiri. Selama titik lokasi kerja wajib dibagikan, pop up yang sama muncul di halaman lain bila GPS dimatikan.",
                roles: ["karyawan"],
                href: "/absensi",
            },
            {
                tag: "Baru",
                title: "Anti titip absen",
                body: "Satu akun memakai satu HP absen. HP pertama yang dipakai absen otomatis terdaftar, dan absen dari HP lain dicek Owner. Absen kantor pertama yang sah menjadi foto acuan wajah, lalu AI mencocokkan wajah di setiap absen. Saat kamera terbuka muncul gerakan acak, misalnya acungkan jempol, jadi foto dari layar atau foto lama tidak bisa dipakai.",
                href: "/absensi",
            },
            {
                tag: "Baru",
                title: "Ajukan jam pulang yang lupa",
                body: "Lupa absen pulang? Di halaman Absensi muncul kartu untuk mengajukan jam pulang 3 hari terakhir dengan alasan. Owner tinggal setujui atau tolak di tab Tim, dan jam pulangnya langsung tersimpan.",
                roles: ["karyawan", "owner"],
                href: "/absensi",
            },
            {
                tag: "Baru",
                title: "Notifikasi absen pulang di luar zona dan keluar kantor",
                body: "Absen pulang di luar zona kantor tetap tersimpan, tapi Owner langsung mendapat notifikasi di web dan aplikasi HP. Owner juga dikabari bila karyawan berada di luar zona lebih dari 30 menit, bila lokasi dari aplikasi HP tidak terkirim lebih dari 30 menit, dan bila ada lokasi palsu. Total menit di luar zona dan lokasi mati tampil di Story.",
                roles: ["owner", "administrator"],
                href: "/absensi?tab=tim",
            },
            {
                tag: "Baru",
                title: "Aturan anti kecurangan di Kontrol",
                body: "Admin bisa mengatur lokasi palsu langsung ditolak, absen wajib lewat aplikasi HP, batas Dinas Luar atau WFH per bulan, dan batas menit notifikasi. Daftar HP absen dan foto acuan wajah per karyawan bisa direset dari Kontrol.",
                roles: ["administrator"],
                href: "/absensi?tab=kontrol",
            },
            {
                tag: "Lebih baik",
                title: "Wajah dan tulisan kantor wajib terlihat",
                body: "Foto Absen Masuk di kantor sekarang wajib selfie dengan wajah terlihat jelas dan tulisan PT Bangun Prima Makmur di belakang. Kamera depan langsung terbuka. Bila AI tidak melihat wajah, tulisan belum terbaca persis, tempatnya beda dengan foto patokan, atau foto diambil dari layar, absen ditolak dan karyawan foto ulang. Setelah 3 kali ditolak, foto berikutnya dikirim ke Owner untuk dicek. Bila AI sedang tidak bisa dipakai, foto juga dicek Owner.",
                href: "/absensi",
            },
            {
                tag: "Baru",
                title: "Kotak pembaca tulisan di kamera absen",
                body: "Saat Absen Masuk, kamera langsung membaca tulisan PT Bangun Prima Makmur di HP. Kotak mengikuti letak tulisan, kata yang terbaca menyala satu per satu, dan kotak berubah hijau bila tulisan dan tata letaknya sama dengan pintu kantor, termasuk baris General Contractor di bawahnya. Foto tidak dikirim ke mana pun selama dibaca, dan keputusan sah tetap dari pemeriksaan server.",
                roles: ["karyawan"],
                href: "/absensi",
            },
            {
                tag: "Lebih baik",
                title: "Pengajuan langsung ke Owner dan AI lebih ketat",
                body: "Izin, sakit, cuti, dan dinas luar kini hanya disetujui Owner, dan sakit wajib melampirkan foto atau PDF surat sakit. AI kini mewajibkan tulisan PT Bangun Prima Makmur terbaca utuh dan foto sama tempatnya dengan foto patokan pintu kantor. Owner bisa membandingkan foto absen dengan foto patokan.",
                href: "/absensi",
            },
            {
                tag: "Lebih baik",
                title: "Aplikasi HP Android v1.3.6 (Notifikasi Semua Modul dan GPS Absensi)",
                body: "Semua notifikasi CRM — tidak hanya NOT, tetapi juga Absensi, Pesanan, Stok, Affiliate, Chat Website, LIVE, Asisten AI, Studio Editor AI, Bot Grup WA, dan Peringatan Sistem — kini tampil langsung sebagai popup di layar HP Android dengan kategori terpisah, ditambah pembacaan GPS langsung dan deteksi lokasi palsu untuk Absensi. Versi 1.3.6 membagikan lokasi kerja ke peta Owner sampai absen pulang, tetap berjalan saat layar HP terkunci dengan notifikasi yang selalu terlihat.",
                href: "/unduh-aplikasi",
            },
        ],
    },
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
