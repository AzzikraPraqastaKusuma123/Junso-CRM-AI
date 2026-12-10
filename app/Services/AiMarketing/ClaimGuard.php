<?php

namespace App\Services\AiMarketing;

/**
 * Penanda klaim berisiko tanpa AI. Pemeriksaan ini selalu sama hasilnya,
 * jadi menjadi pagar terakhir bila AI lengah.
 *
 * tinggi: wajib diperbaiki, konten tidak boleh lolos.
 * sedang: boleh dipakai hanya bila ada bukti resmi, manusia wajib mengecek.
 */
final class ClaimGuard
{
    /** @var list<array{0: string, 1: string, 2: string}> */
    private const RULES = [
        ['/\b(menyembuhkan|mengobati|penyembuh|sembuh)\b/iu', 'tinggi', 'Klaim pengobatan. Kosmetik tidak boleh mengaku mengobati atau menyembuhkan.'],
        ['/\b(obat|terapi)\b/iu', 'tinggi', 'Kata obat atau terapi membuat kosmetik terbaca sebagai obat.'],
        ['/\bpermanen\b/iu', 'tinggi', 'Menjanjikan hasil permanen.'],
        ['/\b100\s?%/iu', 'tinggi', 'Angka 100% adalah janji mutlak yang sulit dibuktikan.'],
        ['/\b(dijamin|garansi|pasti berhasil)\b/iu', 'tinggi', 'Menjanjikan hasil pasti.'],
        ['/\b(tanpa|bebas|nol) efek samping\b/iu', 'tinggi', 'Klaim tanpa efek samping tidak boleh dipakai.'],
        ['/\baman untuk semua\b/iu', 'tinggi', 'Tidak ada produk yang pasti aman untuk semua orang.'],
        ['/\b(terbukti|teruji klinis|uji klinis|klinis)\b/iu', 'sedang', 'Klaim terbukti atau klinis wajib punya hasil uji resmi.'],
        ['/(#\s?1\b|\bnomor\s?1\b|\bno\.?\s?1\b|\bterbaik\b|\bpaling (ampuh|efektif|bagus|manjur)\b)/iu', 'sedang', 'Klaim superlatif wajib punya data pembanding resmi.'],
        ['/\b(instan|seketika|dalam\s+\d+\s*(jam|hari|malam|minggu))\b/iu', 'sedang', 'Klaim waktu hasil wajib punya hasil uji resmi.'],
        ['/\b(rekomendasi dokter|direkomendasikan dokter|dokter kulit|dermatolog\w*)\b/iu', 'sedang', 'Menyebut dokter atau dermatolog wajib punya bukti tertulis.'],
    ];

    /**
     * @param  list<string>  $forbidden  kata terlarang brand dan klaim terlarang produk
     * @return list<array{phrase: string, level: string, reason: string}>
     */
    public function scan(string $text, array $forbidden = []): array
    {
        $found = [];

        foreach (self::RULES as [$pattern, $level, $reason]) {
            if (preg_match_all($pattern, $text, $m) > 0) {
                foreach (array_unique(array_map('mb_strtolower', $m[0])) as $phrase) {
                    $found[$level.'|'.$phrase] = ['phrase' => trim($phrase), 'level' => $level, 'reason' => $reason];
                }
            }
        }

        foreach ($forbidden as $word) {
            $word = trim($word);
            if ($word !== '' && mb_stripos($text, $word) !== false) {
                $found['tinggi|'.mb_strtolower($word)] = [
                    'phrase' => $word,
                    'level' => 'tinggi',
                    'reason' => 'Ada di daftar kata atau klaim terlarang.',
                ];
            }
        }

        return array_values($found);
    }

    /** @param  list<array{level: string}>  $findings */
    public static function hasHigh(array $findings): bool
    {
        foreach ($findings as $f) {
            if ($f['level'] === 'tinggi') {
                return true;
            }
        }

        return false;
    }
}
