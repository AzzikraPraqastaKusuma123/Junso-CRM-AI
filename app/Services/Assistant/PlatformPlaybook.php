<?php

namespace App\Services\Assistant;

use App\Models\ContentPost;
use App\Models\LiveSession;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Buku panduan strategi platform dan diagnosa views untuk Asisten AI.
 *
 * Panduan memisahkan tegas FAKTA RESMI dari platform dan PRAKTIK yang belum dikonfirmasi platform,
 * supaya Asisten tidak mengarang bobot algoritma. Diagnosa views hanya memakai data Junso sendiri
 * dan tidak pernah memuat angka uang.
 */
final class PlatformPlaybook
{
    public const TOPICS = ['tiktok_video', 'tiktok_live', 'tiktok_shop', 'shopee', 'instagram_meta', 'affiliate'];

    /** @return array<string, mixed> */
    public function guide(string $topic): array
    {
        $common = [
            'aturan_pakai' => 'Sebut mana fakta resmi dan mana praktik. Platform tidak membuka bobot pastinya, jadi jangan menyebut persentase bobot. Selalu cocokkan dengan data Junso lewat diagnosa_views_konten atau alat data lain sebelum memberi saran.',
            'dilarang_untuk_menaikkan_views' => [
                'Membeli views, likes, followers, atau komentar, dan memakai bot. Melanggar aturan platform dan bisa membuat akun atau toko kena penalti.',
                'Pesanan palsu atau ulasan palsu untuk menaikkan peringkat produk.',
                'Mengunggah ulang konten orang lain tanpa izin atau konten yang tidak orisinal.',
                'Klaim kosmetik berlebihan: menyembuhkan, hasil instan atau pasti, testimoni karangan. Wajib patuh BPOM.',
            ],
        ];

        $guide = match ($topic) {
            'tiktok_video' => [
                'fakta_resmi' => [
                    'Rekomendasi For You disusun bertahap: sistem memilih calon video, memperkirakan seberapa besar kemungkinan penonton berinteraksi, lalu mengurutkannya. Hanya video yang lolos moderasi yang bisa direkomendasikan.',
                    'Sinyal utama berasal dari interaksi penonton: video yang disukai dan dibagikan, akun yang diikuti, komentar, dan apakah video ditonton sampai habis.',
                    'Informasi video ikut dipakai: caption, suara, dan hashtag. Bahasa, negara, dan jenis perangkat juga dipakai tetapi bobotnya lebih kecil.',
                    'Jumlah pengikut dan riwayat video yang pernah viral bukan faktor langsung. Akun kecil tetap bisa masuk For You.',
                    'Sistem sengaja menyelang-nyeling konten supaya tidak monoton, jadi video beruntun dari kreator atau suara yang sama dibatasi.',
                ],
                'praktik_terbaik' => [
                    'Tiga detik pertama menentukan apakah penonton bertahan: tampilkan masalah kulit atau hasil yang bisa dilihat di awal, bukan logo.',
                    'Durasi menyesuaikan isi: lebih baik pendek dan ditonton habis daripada panjang dan ditinggal. Bandingkan durasi pemenang di data Junso.',
                    'Ajak interaksi yang wajar di akhir, misalnya tanya jenis kulit penonton, supaya komentar dan share naik.',
                    'Uji satu variabel per eksperimen: hook, durasi, jam posting, atau pilar. Jangan ubah semuanya sekaligus.',
                    'Jam posting terbaik diambil dari data Junso sendiri, bukan jam universal.',
                ],
                'metrik_dibaca' => ['views', 'rata-rata tonton dan tonton habis bila tersedia', 'like, komentar, dan share per 1.000 views', 'klik produk per 1.000 views', 'pesanan per 1.000 views'],
                'sumber' => ['https://newsroom.tiktok.com/en-us/how-tiktok-recommends-videos-for-you/', 'https://www.tiktok.com/transparency/recommendation-system/'],
            ],
            'tiktok_live' => [
                'fakta_resmi' => [
                    'TikTok Shop menyediakan analitik LIVE resmi: penonton, tayangan, lama tonton, interaksi, klik produk, dan pesanan per sesi. CRM membaca data ini lewat API resmi.',
                ],
                'praktik_terbaik' => [
                    'Baca corong LIVE berurutan: tayangan, masuk ruangan, lama tonton, interaksi, klik produk, checkout. Perbaiki bagian yang paling bocor dulu.',
                    'Menit-menit awal menentukan: buka dengan alasan kuat untuk bertahan, misalnya demo langsung atau promo terbatas waktu.',
                    'Pin produk hero saat penonton paling ramai, dan ulangi ajakan beli dengan bahasa natural.',
                    'Jadwal LIVE yang konsisten membantu penonton tetap datang. Pilih jam dari data Junso: jam dengan penonton dan pesanan tertinggi.',
                    'Bandingkan host hanya pada jam dan durasi yang setara.',
                ],
                'metrik_dibaca' => ['penonton unik', 'tingkat masuk ruangan', 'rata-rata lama tonton', 'komentar per penonton', 'klik produk', 'pesanan per jam'],
                'sumber' => ['Analitik LIVE TikTok Shop Partner API yang sudah tersambung di CRM'],
            ],
            'tiktok_shop' => [
                'fakta_resmi' => [
                    'TikTok Shop menyediakan analitik resmi performa toko dan per produk: tayangan halaman, pengunjung, klik, konversi, dan pesanan. CRM membacanya lewat API resmi.',
                    'Kinerja layanan toko, misalnya kecepatan kirim, pembatalan, dan respons chat, dinilai platform di Seller Center. Cek skornya langsung di Seller Center.',
                ],
                'praktik_terbaik' => [
                    'Judul produk memuat kata kunci yang dicari pembeli, foto pertama jelas, dan varian lengkap.',
                    'Sebelum menyalahkan konten, periksa harga akhir, stok, dan ongkir di halaman produk.',
                    'Produk dengan banyak klik tetapi konversi rendah biasanya bermasalah di halaman produk atau harga, bukan di trafik.',
                ],
                'metrik_dibaca' => ['pengunjung produk', 'CTR', 'konversi pengunjung ke pesanan', 'pembatalan dan retur'],
                'sumber' => ['Analitik TikTok Shop Partner API yang sudah tersambung di CRM'],
            ],
            'shopee' => [
                'fakta_resmi' => [
                    'Shopee tidak membuka bobot urutan pencarian.',
                    'Shopee punya sistem poin penalti untuk penjual: keterlambatan kirim, pesanan tidak terpenuhi, dan pelanggaran listing bisa menambah poin dan mengurangi hak toko. Ambang batasnya berbeda per negara dan bisa berubah, jadi cek Kesehatan Akun di Seller Centre.',
                    'CRM membaca performa toko Shopee lewat API resmi kesehatan akun.',
                ],
                'praktik_terbaik' => [
                    'Kata kunci utama di awal judul, atribut produk diisi lengkap supaya tidak hilang saat pembeli memakai filter.',
                    'Jumlah terjual, ulasan baik, dan rasio klik disebut panduan penjual sebagai pendorong peringkat. Ini praktik, bukan aturan resmi.',
                    'Jaga kecepatan kirim, rendahkan pembatalan, dan balas chat cepat. Ini juga menghindari poin penalti.',
                ],
                'metrik_dibaca' => ['kesehatan akun dan poin penalti', 'keterlambatan kirim', 'pembatalan', 'ulasan', 'pesanan per produk'],
                'sumber' => ['Seller Education Hub dan menu Kesehatan Akun di Seller Centre Shopee', 'https://www.relevantaudience.com/ecommerce-marketing/how-shopee-algorithm-works-product-not-ranking/'],
            ],
            'instagram_meta' => [
                'fakta_resmi' => [
                    'Instagram tidak memakai satu algoritma. Feed, Stories, Explore, dan Reels punya sistem peringkat masing-masing.',
                    'Untuk Reels, Instagram memperkirakan kemungkinan penonton menonton sampai habis, menyukai, membagikan, dan membuka halaman audio.',
                    'Instagram menyebut lama tonton, likes, dan kiriman atau share sebagai sinyal terpenting. Pantau rata-rata lama tonton, likes per jangkauan, dan share per jangkauan.',
                    'Instagram memprioritaskan konten orisinal dibanding unggahan ulang.',
                ],
                'praktik_terbaik' => [
                    'Nilai konten Meta dari tujuannya: jangkauan dan perhatian untuk awareness, simpan dan share untuk edukasi, klik untuk konversi. Jangan menilai semuanya dari penjualan langsung.',
                    'Konten edukasi skincare pria yang layak disimpan dan dibagikan cocok untuk menaikkan share per jangkauan.',
                ],
                'metrik_dibaca' => ['jangkauan', 'rata-rata lama tonton Reels', 'likes per jangkauan', 'share per jangkauan', 'simpan'],
                'sumber' => ['https://about.instagram.com/blog/announcements/instagram-ranking-explained', 'https://transparency.meta.com/features/explaining-ranking/ig-reels-chaining/'],
            ],
            'affiliate' => [
                'fakta_resmi' => [
                    'Penjualan affiliate TikTok Shop tercatat resmi per pesanan dan per kreator, dan CRM membacanya lewat API resmi.',
                ],
                'praktik_terbaik' => [
                    'Ikuti tahapan: undangan, balasan, sampel diterima, unggahan aktif, klik, pesanan valid. Jawaban "iya" belum berarti penjualan.',
                    'Jangan menilai kreator dari jumlah pengikut saja. Lihat terjual 30 hari, rata-rata views, dan kecocokan niche.',
                    'Beri brief singkat yang patuh BPOM dan biarkan kreator memakai gaya bahasanya sendiri.',
                ],
                'metrik_dibaca' => ['kreator aktif', 'unggahan per kreator', 'klik tracking link', 'pesanan valid', 'skor penyaring affiliate'],
                'sumber' => ['Data affiliate TikTok Shop dan Penyaring Affiliate AI di CRM'],
            ],
            default => throw new InvalidArgumentException('Topik tidak dikenal. Pilih: '.implode(', ', self::TOPICS).'.'),
        };

        return ['topik' => $topic, ...$guide, ...$common];
    }

    /**
     * Diagnosa views konten atau LIVE dari data Junso: bandingkan seperempat teratas dengan seperempat terbawah.
     *
     * @return array<string, mixed>
     */
    public function diagnoseViews(string $type, int $days, ?string $accountType = null): array
    {
        $days = max(7, min(90, $days));

        return $type === 'live' ? $this->diagnoseLive($days) : $this->diagnoseVideos($days, $accountType);
    }

    /** @return array<string, mixed> */
    private function diagnoseVideos(int $days, ?string $accountType): array
    {
        $posts = ContentPost::query()
            ->where('posted_at', '>=', now()->subDays($days))
            ->whereNotNull('views')
            ->when(in_array($accountType, ['official', 'affiliate'], true), fn ($q) => $q->where('account_type', $accountType))
            ->get(['title', 'platform', 'account_type', 'pillar', 'posted_at', 'duration_seconds', 'views', 'likes', 'comments', 'shares', 'product_clicks', 'orders_count']);

        if ($posts->count() < 8) {
            return ['tersedia' => false, 'pesan' => "Baru {$posts->count()} video dalam {$days} hari. Butuh minimal 8 video supaya perbandingannya bermakna."];
        }

        $sorted = $posts->sortByDesc('views')->values();
        $quarter = max(2, intdiv($sorted->count(), 4));
        $top = $sorted->take($quarter);
        $bottom = $sorted->reverse()->take($quarter)->values();

        $profile = fn (Collection $g): array => [
            'jumlah_video' => $g->count(),
            'median_views' => $this->median($g->pluck('views')),
            'median_durasi_detik' => $this->median($g->pluck('duration_seconds')->filter()),
            'interaksi_per_1000_views' => $this->perThousand($g->sum(fn ($p) => (int) $p->likes + (int) $p->comments + (int) $p->shares), $g->sum('views')),
            'share_per_1000_views' => $this->perThousand($g->sum('shares'), $g->sum('views')),
            'komentar_per_1000_views' => $this->perThousand($g->sum('comments'), $g->sum('views')),
            'klik_produk_per_1000_views' => $this->perThousand($g->sum('product_clicks'), $g->sum('views')),
            'pesanan_per_1000_views' => $this->perThousand($g->sum('orders_count'), $g->sum('views')),
            'jam_posting_terbanyak_wib' => $g->countBy(fn ($p) => (int) $p->posted_at?->timezone('Asia/Jakarta')->format('G'))->sortDesc()->keys()->take(3)->map(fn ($h) => sprintf('%02d.00', $h))->values()->all(),
            'pilar_terbanyak' => $g->pluck('pillar')->filter()->countBy()->sortDesc()->keys()->take(3)->values()->all(),
        ];

        $byHour = $posts->groupBy(fn ($p) => (int) $p->posted_at?->timezone('Asia/Jakarta')->format('G'))
            ->filter(fn (Collection $g) => $g->count() >= 2)
            ->map(fn (Collection $g, int $h) => ['jam_wib' => sprintf('%02d.00', $h), 'video' => $g->count(), 'median_views' => $this->median($g->pluck('views'))])
            ->sortByDesc('median_views')->values()->take(5)->all();

        $byPillar = $posts->filter(fn ($p) => filled($p->pillar))->groupBy('pillar')
            ->filter(fn (Collection $g) => $g->count() >= 2)
            ->map(fn (Collection $g, string $pillar) => ['pilar' => $pillar, 'video' => $g->count(), 'median_views' => $this->median($g->pluck('views')), 'share_per_1000_views' => $this->perThousand($g->sum('shares'), $g->sum('views'))])
            ->sortByDesc('median_views')->values()->take(6)->all();

        $durationBands = $posts->filter(fn ($p) => (int) $p->duration_seconds > 0)
            ->groupBy(fn ($p) => match (true) {
                $p->duration_seconds <= 15 => 'sampai 15 detik',
                $p->duration_seconds <= 30 => '16 sampai 30 detik',
                $p->duration_seconds <= 60 => '31 sampai 60 detik',
                default => 'lebih dari 60 detik',
            })
            ->map(fn (Collection $g, string $band) => ['durasi' => $band, 'video' => $g->count(), 'median_views' => $this->median($g->pluck('views'))])
            ->sortByDesc('median_views')->values()->all();

        $list = fn (Collection $g) => $g->take(5)->map(fn ($p) => [
            'judul' => mb_substr((string) $p->title, 0, 80),
            'akun' => $p->account_type,
            'views' => (int) $p->views,
            'durasi_detik' => $p->duration_seconds,
            'pilar' => $p->pillar,
            'tanggal_wib' => $p->posted_at?->timezone('Asia/Jakarta')->format('d-m H:i'),
        ])->values()->all();

        return [
            'tersedia' => true,
            'periode_hari' => $days,
            'jenis_akun' => $accountType ?? 'semua',
            'total_video' => $posts->count(),
            'seperempat_teratas' => $profile($top),
            'seperempat_terbawah' => $profile($bottom),
            'jam_posting_terbaik_menurut_data' => $byHour,
            'pilar_terbaik' => $byPillar,
            'durasi_terbaik' => $durationBands,
            'video_views_tertinggi' => $list($top),
            'video_views_terendah' => $list($bottom),
            'cara_membaca' => 'Bandingkan profil teratas dan terbawah. Perbedaan besar pada durasi, jam, pilar, atau interaksi per 1.000 views adalah petunjuk penyebab. Ini korelasi dari data Junso, bukan bukti sebab-akibat; usulkan uji satu variabel untuk memastikan.',
        ];
    }

    /** @return array<string, mixed> */
    private function diagnoseLive(int $days): array
    {
        $sessions = LiveSession::query()
            ->where('started_at', '>=', now()->subDays($days))
            ->where('is_live', false)
            ->get(['host_name', 'platform', 'started_at', 'ended_at', 'views_total', 'viewers_total', 'unique_viewers', 'peak_viewers', 'avg_watch_seconds', 'enter_room_rate_pct', 'comments_count', 'shares_count', 'product_clicks', 'products_pinned', 'orders_count', 'units_sold']);

        if ($sessions->count() < 6) {
            return ['tersedia' => false, 'pesan' => "Baru {$sessions->count()} sesi LIVE dalam {$days} hari. Butuh minimal 6 sesi supaya perbandingannya bermakna."];
        }

        $reach = fn ($s): int => (int) ($s->unique_viewers ?: ($s->views_total ?: $s->viewers_total));
        $sorted = $sessions->sortByDesc($reach)->values();
        $quarter = max(2, intdiv($sorted->count(), 4));
        $top = $sorted->take($quarter);
        $bottom = $sorted->reverse()->take($quarter)->values();

        $minutes = fn ($s): ?int => $s->started_at && $s->ended_at ? (int) round($s->started_at->diffInMinutes($s->ended_at)) : null;
        $profile = fn (Collection $g): array => [
            'jumlah_sesi' => $g->count(),
            'median_penonton' => $this->median($g->map($reach)),
            'median_puncak_penonton' => $this->median($g->pluck('peak_viewers')->filter()),
            'median_lama_tonton_detik' => $this->median($g->pluck('avg_watch_seconds')->filter()),
            'median_tingkat_masuk_ruangan_pct' => $this->median($g->pluck('enter_room_rate_pct')->filter()),
            'median_durasi_menit' => $this->median($g->map($minutes)->filter()),
            'komentar_per_100_penonton' => $this->perHundred($g->sum('comments_count'), $g->sum($reach)),
            'klik_produk_per_100_penonton' => $this->perHundred($g->sum('product_clicks'), $g->sum($reach)),
            'pesanan_per_100_penonton' => $this->perHundred($g->sum('orders_count'), $g->sum($reach)),
            'jam_mulai_terbanyak_wib' => $g->countBy(fn ($s) => (int) $s->started_at?->timezone('Asia/Jakarta')->format('G'))->sortDesc()->keys()->take(3)->map(fn ($h) => sprintf('%02d.00', $h))->values()->all(),
            'host_terbanyak' => $g->pluck('host_name')->filter()->countBy()->sortDesc()->keys()->take(3)->values()->all(),
        ];

        $byHour = $sessions->groupBy(fn ($s) => (int) $s->started_at?->timezone('Asia/Jakarta')->format('G'))
            ->filter(fn (Collection $g) => $g->count() >= 2)
            ->map(fn (Collection $g, int $h) => ['jam_mulai_wib' => sprintf('%02d.00', $h), 'sesi' => $g->count(), 'median_penonton' => $this->median($g->map($reach)), 'median_lama_tonton_detik' => $this->median($g->pluck('avg_watch_seconds')->filter())])
            ->sortByDesc('median_penonton')->values()->take(5)->all();

        return [
            'tersedia' => true,
            'periode_hari' => $days,
            'total_sesi' => $sessions->count(),
            'seperempat_teratas' => $profile($top),
            'seperempat_terbawah' => $profile($bottom),
            'jam_mulai_terbaik_menurut_data' => $byHour,
            'cara_membaca' => 'Bandingkan profil teratas dan terbawah: lama tonton dan tingkat masuk ruangan yang rendah berarti pembukaan atau thumbnail LIVE kurang menarik; penonton ramai tapi klik produk rendah berarti produk kurang sering dipin atau ajakan beli lemah. Ini korelasi, usulkan uji satu variabel.',
        ];
    }

    private function median(Collection $values): ?float
    {
        $v = $values->filter(fn ($x) => $x !== null)->map(fn ($x) => (float) $x)->sort()->values();
        if ($v->isEmpty()) {
            return null;
        }
        $mid = intdiv($v->count(), 2);

        return round($v->count() % 2 ? $v[$mid] : ($v[$mid - 1] + $v[$mid]) / 2, 1);
    }

    private function perThousand(int|float $part, int|float $whole): ?float
    {
        return $whole > 0 ? round($part * 1000 / $whole, 1) : null;
    }

    private function perHundred(int|float $part, int|float $whole): ?float
    {
        return $whole > 0 ? round($part * 100 / $whole, 1) : null;
    }
}
