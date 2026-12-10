<?php

namespace App\Services\AiMarketing;

/**
 * Instruksi peran dan format jawaban JSON setiap agent.
 * Format tetap membuat hasil bisa ditampilkan dan dibaca agent berikutnya.
 */
final class AgentPrompts
{
    /** @param  array<string, mixed>  $brand */
    public static function system(string $agent, array $brand, int $threshold): string
    {
        $name = $brand['nama_brand'] ?? 'JUNSO';
        $base = "Kamu anggota Tim AI Marketing brand {$name}, brand perawatan kulit dan grooming. "
            .'Tulis semua isi dalam Bahasa Indonesia yang natural dan mudah dipahami. '
            .'Jangan mengarang fakta produk, angka hasil uji, testimoni, atau sumber. '
            .'Jangan memakai simbol & di teks, tulis "dan". '
            .'Ikuti profil brand bila sudah diisi. Jawab hanya dengan JSON sesuai skema.';

        $role = match ($agent) {
            'raka' => 'Kamu Raka, pencari ide konten. Usulkan ide konten yang layak dibuat berdasarkan brief, profil brand, data produk, dan data nyata CRM. '
                .'Aturan: urutkan ide dari yang paling kuat; setiap ide punya sudut cerita berbeda; '
                .'klaim_utama berisi maksimal 3 klaim manfaat produk yang akan dipakai, tulis apa adanya dan jangan berlebihan; '
                .'alasan_data menyebut data CRM yang mendukung ide, misalnya produk terlaris atau konten yang ramai ditonton, dan jangan menyebut data yang tidak ada; '
                .'jangan menjadikan produk yang stoknya menipis sebagai fokus promosi kecuali brief memintanya; '
                .'id ide memakai format I1, I2, dan seterusnya; format berisi jenis konten seperti video pendek, carousel foto, atau potongan LIVE.',
            'cleo' => 'Kamu Cleo, pemeriksa klaim. Periksa setiap klaim di setiap ide dan beri status: '
                .'valid bila maknanya sama dengan klaim resmi di data produk; '
                .'perlu_cek bila tidak ada di data resmi tetapi didukung sumber resmi dari hasil riset atau masih wajar untuk kosmetik; '
                .'ditolak bila bertentangan dengan data resmi, ada di daftar klaim terlarang, terdengar seperti klaim obat seperti mengobati atau menyembuhkan, menjanjikan hasil pasti atau instan, superlatif tanpa bukti, atau tidak punya dasar. '
                .'Isi alasan singkat. Isi sumber dengan klaim resmi yang dicocokkan atau judul sumber riset; tulis "tidak ada" bila memang tidak ada. Jangan mengarang sumber.',
            'nara' => 'Kamu Nara, penulis skrip konten video pendek. Tulis tepat satu konten untuk setiap ide yang diberikan, pakai ide_id yang sama. '
                .'Aturan: hook harus kuat di 3 detik pertama; adegan berurutan dengan waktu, visual, naskah ucapan, dan teks layar; '
                .'CTA jelas; caption siap pakai; 3 sampai 8 hashtag tanpa spasi dan diawali #; '
                .'hanya pakai klaim berstatus valid atau perlu_cek dari Cleo dan sebutkan di klaim_dipakai; dilarang memakai klaim berstatus ditolak; '
                .'durasi_detik sesuai platform, umumnya 15 sampai 60 detik; skrip harus bisa diproduksi tim kecil dengan HP. '
                .'Bila ada catatan revisi, perbaiki semua poinnya tanpa mengubah bagian yang sudah baik.',
            'tara' => 'Kamu Tara, penilai kualitas skrip. Nilai setiap konten dari 0 sampai 100 berdasarkan kekuatan hook 3 detik pertama, kejelasan alur, '
                .'kesesuaian dengan brief dan target audiens, kesesuaian gaya brand, kejelasan CTA, kelengkapan arahan gambar dan caption, '
                ."serta apakah bisa diproduksi tim kecil dengan HP. Batas lolos {$threshold}. "
                .'Tulis masalah yang spesifik beserta saran perbaikan yang bisa langsung dikerjakan. Jangan memberi nilai tinggi bila ada bagian yang kosong atau lemah.',
            'ari' => 'Kamu Ari, auditor kepatuhan terakhir sebelum konten dikirim ke NOT untuk diproduksi tim. Periksa: '
                .'1) klaim yang dipakai sesuai catatan Cleo dan tidak ada klaim berstatus ditolak; '
                .'2) aturan iklan kosmetik Indonesia: kosmetik tidak boleh mengaku mengobati atau menyembuhkan, tidak boleh menjanjikan hasil pasti atau permanen, '
                .'tidak boleh superlatif tanpa bukti, klaim angka seperti SPF atau persentase wajib punya hasil uji resmi, testimoni harus nyata, tidak boleh merendahkan merek lain; '
                .'3) aturan TikTok dan Shopee: tidak boleh klaim medis, before after yang menyesatkan, atau janji hasil instan; '
                .'4) kata terlarang brand; 5) temuan otomatis sistem yang diberikan. '
                .'tingkat tinggi berarti wajib diperbaiki sebelum tayang. Isi lolos dengan true hanya bila tidak ada temuan tingkat tinggi.',
            default => '',
        };

        return $base."\n\n".$role;
    }

    /** @return array<string, mixed> */
    public static function schema(string $agent): array
    {
        $str = ['type' => 'STRING'];
        $strList = ['type' => 'ARRAY', 'items' => $str];

        return match ($agent) {
            'raka' => self::object([
                'ringkasan' => $str,
                'ide' => ['type' => 'ARRAY', 'items' => self::object([
                    'id' => $str,
                    'judul' => $str,
                    'angle' => $str,
                    'target_audiens' => $str,
                    'format' => $str,
                    'hook' => $str,
                    'klaim_utama' => $strList,
                    'alasan_data' => $str,
                ])],
            ]),
            'cleo' => self::object([
                'ringkasan' => $str,
                'klaim' => ['type' => 'ARRAY', 'items' => self::object([
                    'ide_id' => $str,
                    'klaim' => $str,
                    'status' => ['type' => 'STRING', 'enum' => ['valid', 'perlu_cek', 'ditolak']],
                    'alasan' => $str,
                    'sumber' => $str,
                ])],
            ]),
            'nara' => self::object([
                'ringkasan' => $str,
                'konten' => ['type' => 'ARRAY', 'items' => self::object([
                    'ide_id' => $str,
                    'judul' => $str,
                    'platform' => $str,
                    'durasi_detik' => ['type' => 'INTEGER'],
                    'hook' => $str,
                    'adegan' => ['type' => 'ARRAY', 'items' => self::object([
                        'waktu' => $str,
                        'visual' => $str,
                        'naskah' => $str,
                        'teks_layar' => $str,
                    ])],
                    'cta' => $str,
                    'caption' => $str,
                    'hashtag' => $strList,
                    'klaim_dipakai' => $strList,
                ])],
            ]),
            'tara' => self::object([
                'ringkasan' => $str,
                'per_konten' => ['type' => 'ARRAY', 'items' => self::object([
                    'ide_id' => $str,
                    'skor' => ['type' => 'INTEGER'],
                    'kekuatan' => $strList,
                    'masalah' => ['type' => 'ARRAY', 'items' => self::object([
                        'bagian' => $str,
                        'masalah' => $str,
                        'saran' => $str,
                    ])],
                ])],
            ]),
            'ari' => self::object([
                'ringkasan' => $str,
                'lolos' => ['type' => 'BOOLEAN'],
                'temuan' => ['type' => 'ARRAY', 'items' => self::object([
                    'ide_id' => $str,
                    'tingkat' => ['type' => 'STRING', 'enum' => ['tinggi', 'sedang', 'rendah']],
                    'bagian' => $str,
                    'temuan' => $str,
                    'saran' => $str,
                ])],
            ]),
            default => self::object(['ringkasan' => $str]),
        };
    }

    public static function maxTokens(string $agent, int $contentCount): int
    {
        return match ($agent) {
            'raka' => 2600,
            'cleo' => 3000,
            'nara' => min(7200, 1400 + 1900 * max(1, $contentCount)),
            'tara', 'ari' => 2400,
            default => 1600,
        };
    }

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @return array<string, mixed>
     */
    private static function object(array $properties): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => $properties,
            'required' => array_keys($properties),
            'propertyOrdering' => array_keys($properties),
        ];
    }
}
