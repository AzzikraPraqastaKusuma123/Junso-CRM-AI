<?php

namespace App\Services\AiMarketing;

/**
 * Lima agent AI, lalu hasil yang lolos dikirim ke NOT. Satu model Gemini memerankan
 * kelima agent; yang membedakan hanya peran, instruksi, dan format jawaban.
 */
final class AgentRoster
{
    public const ORDER = ['raka', 'cleo', 'nara', 'tara', 'ari'];

    /** @var array<string, array{name: string, role: string, question: string, does: string}> */
    public const AGENTS = [
        'raka' => [
            'name' => 'Raka',
            'role' => 'Pencari Ide',
            'question' => 'Konten apa yang layak dibuat?',
            'does' => 'Membaca brief, penjualan, stok, dan konten yang ramai ditonton, lalu mengusulkan ide beserta sudut cerita dan target penonton.',
        ],
        'cleo' => [
            'name' => 'Cleo',
            'role' => 'Pemeriksa Klaim',
            'question' => 'Apakah klaim ini benar dan boleh dipakai?',
            'does' => 'Mencocokkan setiap klaim dengan data resmi produk dan sumber resmi di internet. Ide yang klaim utamanya gagal langsung dibuang.',
        ],
        'nara' => [
            'name' => 'Nara',
            'role' => 'Penulis Skrip',
            'question' => 'Bagaimana kontennya dieksekusi?',
            'does' => 'Menulis skrip video, arahan gambar per adegan, caption, dan hashtag dari ide yang lolos.',
        ],
        'tara' => [
            'name' => 'Tara',
            'role' => 'Penilai Kualitas',
            'question' => 'Apakah skrip ini siap diproduksi?',
            'does' => 'Memberi skor dan daftar masalah. Bila skor kurang, skrip dikembalikan ke Nara untuk direvisi.',
        ],
        'ari' => [
            'name' => 'Ari',
            'role' => 'Auditor Kepatuhan',
            'question' => 'Apakah aman dikirim ke NOT?',
            'does' => 'Audit akhir: klaim sesuai catatan Cleo, patuh aturan iklan kosmetik, aturan TikTok dan Shopee, serta kata terlarang brand.',
        ],
    ];

    public static function isAgent(?string $key): bool
    {
        return $key !== null && isset(self::AGENTS[$key]);
    }

    public static function index(string $agent): int
    {
        $i = array_search($agent, self::ORDER, true);

        return $i === false ? -1 : $i;
    }

    public static function name(string $agent): string
    {
        return self::AGENTS[$agent]['name'] ?? ucfirst($agent);
    }

    /**
     * Data kartu agent untuk layar, termasuk syarat lolos yang mengikuti setelan.
     *
     * @return list<array<string, string>>
     */
    public static function forFrontend(int $threshold): array
    {
        $pass = [
            'raka' => 'Ide relevan dengan produk, brief, dan audiens',
            'cleo' => 'Setiap klaim punya sumber atau ada di data resmi',
            'nara' => 'Skrip lengkap: hook, isi, ajakan, arahan gambar, caption',
            'tara' => "Skor kualitas minimal {$threshold} dari 100",
            'ari' => 'Tidak ada klaim liar, sesuai brand dan aturan iklan',
        ];

        $out = [];
        foreach (self::ORDER as $key) {
            $out[] = ['key' => $key, ...self::AGENTS[$key], 'pass' => $pass[$key]];
        }

        return $out;
    }
}
