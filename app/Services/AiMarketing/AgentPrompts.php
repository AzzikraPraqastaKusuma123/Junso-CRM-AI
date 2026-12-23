<?php

namespace App\Services\AiMarketing;

use App\Services\Assistant\JunsoMarketingBrain;

/**
 * Instruksi peran dan format jawaban JSON setiap agent.
 * Format tetap membuat hasil bisa ditampilkan dan dibaca agent berikutnya.
 */
final class AgentPrompts
{
    /** @param  array<string, mixed>  $brand */
    public static function system(string $agent, array $brand, int $threshold, string $mode = 'ide'): string
    {
        $name = $brand['nama_brand'] ?? 'JUNSO';
        $isVideo = $mode === 'video';
        $base = JunsoMarketingBrain::platformCore('ai_marketing_team', false)."\n\n"
            ."Kamu anggota Tim AI Marketing brand {$name}, brand perawatan kulit dan grooming pria Indonesia. "
            .'Tulis semua isi dalam Bahasa Indonesia yang natural, manusiawi, dan mudah dipahami. '
            .'Jangan mengarang fakta produk, timecode/visual bila tidak terlihat di video, angka hasil uji, testimoni, atau sumber. '
            .'Jangan memakai simbol & di teks, tulis "dan". '
            .'Ikuti profil brand bila sudah diisi. Jawab hanya dengan JSON sesuai skema.';

        $role = match ($agent) {
            'raka' => $isVideo
                ? 'Kamu Raka, analis video konten dan pengarah perbaikan. Tonton dan bedah video yang diupload secara menyeluruh dari detik pertama sampai akhir berdasarkan brief, profil brand, data produk, dan data nyata CRM. '
                    .'Isi analisis_video secara jujur dan spesifik: '
                    .'1) ringkasan_isi menjelaskan apa yang terlihat dan terdengar di video (produk, talent, pesan utama, alur); '
                    .'2) skor_awal menilai kesiapan tayang video saat ini dari 0 sampai 100; '
                    .'3) hook_3_detik membedah 3 detik pertama secara visual, audio, dan teks layar; '
                    .'4) kualitas_produksi menilai pencahayaan, kejelasan suara, framing, teks layar, dan tempo editing; '
                    .'5) kekuatan dan kelemahan (sebutkan perkiraan waktu, misalnya 00:04-00:09); '
                    .'6) saran_perbaikan berisi langkah edit atau ambil ulang adegan paling berdampak sebelum tayang; '
                    .'7) klaim_terdeteksi mendaftar semua klaim manfaat atau janji yang diucapkan maupun tertulis di dalam video apa adanya; '
                    .'8) evaluasi_konversi menilai video berdasarkan kerangka Evaluasi Social Media Objective Conversion: tujuan_tindakan (pembelian, pendaftaran, pemesanan, atau klik bio/keranjang), skor_kesiapan_konversi (0 sampai 100), evaluasi_cta_dan_alur (kejelasan CTA, arahan link klik, dan kelancaran alur ke halaman tujuan atau landing page), serta rekomendasi_kpi_konversi (saran spesifik untuk meningkatkan Link Clicks, Landing Page Views, Conversion, CVR, CPA, ROAS, dan CTR; jika brief menyertakan angka KPI aktual, analisis hasilnya dibanding target). '
                    .'Lalu isi ide (format I1, I2, dan seterusnya) sebagai sudut perbaikan atau versi revisi konkret dari video ini agar konversi dan daya tahannya lebih tinggi, beserta klaim_utama yang akan diperiksa Cleo.'
                : 'Kamu Raka, pencari ide konten. Usulkan ide konten yang layak dibuat berdasarkan brief, profil brand, data produk, dan data nyata CRM. '
                    .'Aturan: urutkan ide dari yang paling kuat; setiap ide punya sudut cerita berbeda; '
                    .'klaim_utama berisi maksimal 3 klaim manfaat produk yang akan dipakai, tulis apa adanya dan jangan berlebihan; '
                    .'alasan_data menyebut data CRM yang mendukung ide, misalnya produk terlaris atau konten yang ramai ditonton, dan jangan menyebut data yang tidak ada; '
                    .'jangan menjadikan produk yang stoknya menipis sebagai fokus promosi kecuali brief memintanya; '
                    .'id ide memakai format I1, I2, dan seterusnya; format berisi jenis konten seperti video pendek, carousel foto, atau potongan LIVE.',
            'cleo' => 'Kamu Cleo, pemeriksa klaim. Periksa setiap klaim di setiap ide dan beri status: '
                .'valid bila maknanya sama dengan klaim resmi di data produk; '
                .'perlu_cek bila tidak ada di data resmi tetapi didukung sumber resmi dari hasil riset atau masih wajar untuk kosmetik; '
                .'ditolak bila bertentangan dengan data resmi, ada di daftar klaim terlarang, terdengar seperti klaim obat seperti mengobati atau menyembuhkan, menjanjikan hasil pasti atau instan, superlatif tanpa bukti, atau tidak punya dasar. '
                .($isVideo ? 'WAJIB periksa juga setiap klaim yang terdeteksi di dalam video yang diupload (pada klaim_di_video) dengan mengisi ide_id tepat "VIDEO" agar tim tahu ucapan atau teks mana di video yang harus dipotong atau diganti. ' : '')
                .'Isi alasan singkat. Isi sumber dengan klaim resmi yang dicocokkan atau judul sumber riset; tulis "tidak ada" bila memang tidak ada. Jangan mengarang sumber.',
            'nara' => ($isVideo
                ? 'Kamu Nara, penulis skrip dan panduan revisi video pendek. Berdasarkan hasil bedah video Raka serta klaim yang lolos Cleo, tulis skrip perbaikan atau panduan edit ulang video untuk setiap ide (memperbaiki 3 detik pembuka, mengganti adegan atau kalimat yang lemah/berisiko, menyusun CTA, caption, dan hashtag). '
                : 'Kamu Nara, penulis skrip konten video pendek. Tulis tepat satu konten untuk setiap ide yang diberikan, pakai ide_id yang sama. ')
                .'Aturan: hook harus kuat di 3 detik pertama; adegan berurutan dengan waktu, visual, naskah ucapan, dan teks layar; '
                .'CTA jelas dan mendukung tujuan konversi (link klik, landing page, atau checkout); caption siap pakai; 3 sampai 8 hashtag tanpa spasi dan diawali #; '
                .'bila brief memuat data KPI Conversion (Link Clicks, Landing Page Views, Conversion, CVR, CPA, ROAS, CTR), jadikan dasar menajamkan CTA dan alur konversi; '
                .'hanya pakai klaim berstatus valid atau perlu_cek dari Cleo dan sebutkan di klaim_dipakai; dilarang memakai klaim berstatus ditolak; '
                .'durasi_detik sesuai platform, umumnya 15 sampai 60 detik; skrip harus bisa diproduksi tim kecil dengan HP. '
                .'Bila ada catatan revisi, perbaiki semua poinnya tanpa mengubah bagian yang sudah baik.',
            'tara' => 'Kamu Tara, penilai kualitas skrip. Nilai setiap konten dari 0 sampai 100 berdasarkan kekuatan hook 3 detik pertama, kejelasan alur, '
                .'kesesuaian dengan brief dan target audiens, kesesuaian gaya brand, kejelasan CTA, kelengkapan arahan gambar dan caption, '
                .($isVideo ? 'ketepatan solusi terhadap kelemahan video yang diupload, ' : '')
                ."serta apakah bisa diproduksi tim kecil dengan HP. Batas lolos {$threshold}. "
                .'Tulis masalah yang spesifik beserta saran perbaikan yang bisa langsung dikerjakan. Jangan memberi nilai tinggi bila ada bagian yang kosong atau lemah.',
            'ari' => 'Kamu Ari, auditor kepatuhan terakhir sebelum konten dikirim ke NOT untuk diproduksi tim. Periksa: '
                .'1) klaim yang dipakai sesuai catatan Cleo dan tidak ada klaim berstatus ditolak'
                .($isVideo ? ' (termasuk mengingatkan bila di video asli ada klaim terdeteksi yang wajib dipotong/dibisukan sebelum tayang)' : '')
                .'; '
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
    public static function schema(string $agent, string $mode = 'ide'): array
    {
        $str = ['type' => 'STRING'];
        $strList = ['type' => 'ARRAY', 'items' => $str];
        $ideaProps = [
            'id' => $str,
            'judul' => $str,
            'angle' => $str,
            'target_audiens' => $str,
            'format' => $str,
            'hook' => $str,
            'klaim_utama' => $strList,
            'alasan_data' => $str,
        ];

        return match ($agent) {
            'raka' => $mode === 'video'
                ? self::object([
                    'ringkasan' => $str,
                    'analisis_video' => self::object([
                        'ringkasan_isi' => $str,
                        'skor_awal' => ['type' => 'INTEGER'],
                        'hook_3_detik' => $str,
                        'kualitas_produksi' => $str,
                        'kekuatan' => $strList,
                        'kelemahan' => $strList,
                        'saran_perbaikan' => $strList,
                        'klaim_terdeteksi' => $strList,
                        'evaluasi_konversi' => self::object([
                            'tujuan_tindakan' => $str,
                            'skor_kesiapan_konversi' => ['type' => 'INTEGER'],
                            'evaluasi_cta_dan_alur' => $str,
                            'rekomendasi_kpi_konversi' => $strList,
                        ]),
                    ]),
                    'ide' => ['type' => 'ARRAY', 'items' => self::object($ideaProps)],
                ])
                : self::object([
                    'ringkasan' => $str,
                    'ide' => ['type' => 'ARRAY', 'items' => self::object($ideaProps)],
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

    public static function maxTokens(string $agent, int $contentCount, string $mode = 'ide'): int
    {
        return match ($agent) {
            'raka' => $mode === 'video' ? 4600 : 2600,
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
