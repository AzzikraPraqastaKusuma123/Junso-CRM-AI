<?php

namespace App\Services\Assistant;

use App\Enums\UserRole;
use Illuminate\Support\Str;

/**
 * Penjaga topik Asisten AI: hanya membantu soal data, fitur, dan strategi bisnis Junso.
 *
 * Lapis pertama berjalan sebelum model AI dipanggil, sehingga pertanyaan yang jelas di luar
 * dasbor langsung ditolak tanpa memakai token. Pertanyaan yang samar tetap diteruskan ke AI,
 * yang dibatasi oleh aturan BATAS TOPIK di system prompt.
 */
final class TopicGuard
{
    /** Kata yang menandakan pertanyaan seputar bisnis Junso dan CRM. */
    private const DOMAIN = '/\b(junso|crm|dasbor|dashboard|toko|produk|sku|varian|stok|gudang|restock|po|pesanan|order|omzet|penjualan|jualan|terjual|laba|hpp|margin|harga jual|promo|diskon|voucher|bundling|bundle|tiktok|shopee|tokopedia|marketplace|seller|website|junso\.id|meta|instagram|ig|facebook|fb|threads|reels|whatsapp|wa|grup|live|host|siaran|konten|video|views|view|viewer|penonton|fyp|algoritma|hook|caption|hashtag|posting|post|upload|jadwal|affiliate|afiliasi|kreator|creator|kol|sampel|sample|pelanggan|customer|pembeli|member|skin club|retur|return|komplain|ulasan|review|qc|paket|resi|kurir|pengiriman|iklan|ads|roas|ctr|cvr|konversi|engagement|interaksi|target|rekap|analisis|analitik|insight|strategi|kampanye|campaign|brand|merek|skincare|jerawat|kulit|wajah|muka|rambut|kusam|berminyak|serum|toner|cleanser|sunscreen|sun shield|pomade|hair cream|grooming|not|karyawan|api|token|sinkron|sync|webhook|login|kuota|alert|backup|accurate|erp|keuangan toko|payout|escrow)\b/u';

    /** Topik yang jelas di luar dasbor. Hanya ditolak bila tidak ada kata bisnis Junso sama sekali. */
    private const OFF_TOPIC = '/\b(resep|memasak|masakan|politik|pemilu|pilpres|pilkada|presiden|capres|cawapres|partai|dpr|agama|ibadah|zodiak|horoskop|ramalan|primbon|togel|judi|slot gacor|taruhan|sepak bola|sepakbola|liga|piala dunia|skor bola|cuaca|gempa|lirik|lagu|film|drakor|anime|game|gim|mobile legends|pr sekolah|tugas sekolah|ujian sekolah|skripsi|makalah|matematika|fisika|kimia|biologi|sejarah|puisi|pantun|cerpen|novel|terjemahkan|translate|python|javascript|java|bitcoin|crypto|kripto|saham|forex|pinjol|pacar|jodoh|gebetan|diet|obat|penyakit|dokter|gejala|hukum pidana|artis|selebriti|gosip|wisata|liburan|tiket pesawat|hotel)\b/u';

    public const REFUSAL = 'Maaf, saya hanya membantu soal data, fitur, dan strategi bisnis Junso di CRM ini, jadi pertanyaan itu di luar tugas saya.';

    public static function isOffTopic(string $message): bool
    {
        $text = Str::lower(Str::ascii(trim($message)));
        if (mb_strlen($text) < 4) {
            return false;
        }

        return preg_match(self::OFF_TOPIC, $text) === 1 && preg_match(self::DOMAIN, $text) !== 1;
    }

    /**
     * Jawaban penolakan dengan bentuk yang sama seperti jawaban asisten biasa.
     *
     * @return array{reply: string, blocks: list<array<string, mixed>>, suggestions: list<string>, link: null, context: array<string, mixed>, engine: string}
     */
    public static function refusal(UserRole $role): array
    {
        $suggestions = match ($role) {
            UserRole::Owner => ['Ringkasan penjualan 7 hari semua kanal', 'Video TikTok mana yang views-nya turun dan kenapa?', 'Produk apa yang perlu restock minggu ini?'],
            UserRole::Karyawan => ['Kenapa views video TikTok kita turun?', 'Jam LIVE mana yang paling ramai?', 'Ide hook untuk produk terlaris'],
            UserRole::Administrator => ['Status koneksi semua API', 'Ada alert gangguan yang terbuka?', 'Sisa kuota token AI hari ini'],
        };

        return [
            'reply' => self::REFUSAL.' Silakan tanyakan seputar penjualan, stok, LIVE, konten, affiliate, marketplace, atau sistem CRM. Contohnya: "'.$suggestions[0].'" atau "'.$suggestions[1].'".',
            'blocks' => [],
            'suggestions' => $suggestions,
            'link' => null,
            'context' => [],
            'engine' => 'guard',
        ];
    }

    /** Aturan batas topik untuk semua system prompt asisten. */
    public static function promptRule(): string
    {
        return <<<'RULE'

BATAS TOPIK (WAJIB, BERLAKU UNTUK SEMUA JAWABAN):
- Kamu HANYA membantu hal yang berkaitan dengan bisnis Junso dan CRM ini: data penjualan, produk, stok, pesanan, pelanggan, LIVE, konten, affiliate, iklan, TikTok Shop, Shopee, website junso.id, Meta, grup WA, NOT dan tugas tim, sistem CRM, serta strategi dan algoritma platform sejauh dipakai untuk toko Junso.
- Ide konten, caption, hook, skrip LIVE, dan balasan pelanggan tetap boleh selama untuk produk dan brand Junso.
- Pertanyaan di luar itu, misalnya berita, politik, agama, pelajaran sekolah, resep, hiburan, kesehatan pribadi, coding umum, atau keuangan pribadi: tolak dengan sopan dalam satu kalimat, lalu tawarkan dua contoh pertanyaan seputar data Junso. Jangan menjawab sebagian dan jangan memberi pengetahuan umum di luar dasbor.
- Sapaan dan ucapan terima kasih boleh dibalas singkat, lalu tawarkan bantuan seputar data Junso.
RULE;
    }
}
