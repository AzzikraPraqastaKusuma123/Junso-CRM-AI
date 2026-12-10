<?php

namespace App\Services\AiMarketing;

use App\Models\AiMarketingJob;
use App\Models\AiMarketingStep;
use App\Models\MasterSku;
use App\Models\User;

/**
 * Mode Presentasi: contoh hasil kerja tim tanpa memanggil AI.
 * Tidak pernah disimpan ke database dan selalu diberi label "Contoh".
 */
final class DemoJob
{
    public function __construct(private readonly JobPresenter $presenter, private readonly AiMarketingConfig $config) {}

    /**
     * @param  array<string, mixed>  $brief
     * @return array<string, mixed>
     */
    public function build(?MasterSku $product, string $target, array $brief, ?User $recipient = null): array
    {
        $threshold = $this->config->settings()['qc_threshold'];
        $name = $product?->name ?? 'produk JUNSO';
        $count = max(1, min(2, (int) ($brief['content_count'] ?? 2)));
        $targetIdx = AgentRoster::index($target);

        $ideas = [
            ['id' => 'I1', 'judul' => 'Rutinitas 30 detik sebelum berangkat', 'angle' => "Menunjukkan cara pakai {$name} yang praktis di pagi hari yang sibuk.", 'target_audiens' => 'Pria 20 sampai 30 tahun yang aktif dan tidak suka ribet', 'format' => 'Video pendek', 'hook' => 'Cuma 30 detik, ini yang saya lakukan sebelum keluar rumah.', 'klaim_utama' => ['Praktis dipakai di pagi hari', 'Teksturnya terasa ringan di kulit'], 'alasan_data' => 'Contoh. Di pekerjaan nyata, bagian ini berisi produk terlaris dan konten yang ramai ditonton dari data CRM.'],
            ['id' => 'I2', 'judul' => 'Tiga salah kaprah perawatan kulit pria', 'angle' => 'Edukasi ringan yang meluruskan kebiasaan keliru, lalu mengenalkan produk sebagai solusi rutin.', 'target_audiens' => 'Pria yang baru mulai merawat kulit', 'format' => 'Video pendek', 'hook' => 'Kalau kamu masih cuci muka pakai sabun mandi, tonton ini.', 'klaim_utama' => ['Membersihkan wajah dengan lembut'], 'alasan_data' => 'Contoh. Konten edukasi biasanya ditonton lebih lama.'],
            ['id' => 'I3', 'judul' => 'Jerawat hilang dalam satu malam', 'angle' => 'Janji hasil cepat untuk menarik perhatian.', 'target_audiens' => 'Remaja berjerawat', 'format' => 'Video pendek', 'hook' => 'Tidur malam ini, besok jerawat hilang.', 'klaim_utama' => ['Menghilangkan jerawat dalam 1 malam'], 'alasan_data' => 'Contoh ide berisiko supaya terlihat cara Cleo menolak klaim.'],
        ];

        $claims = [
            ['ide_id' => 'I1', 'klaim' => 'Praktis dipakai di pagi hari', 'status' => 'valid', 'alasan' => 'Sesuai cara pakai di data resmi produk.', 'sumber' => 'Contoh klaim resmi di CRM'],
            ['ide_id' => 'I1', 'klaim' => 'Teksturnya terasa ringan di kulit', 'status' => 'perlu_cek', 'alasan' => 'Belum ada di data resmi. Wajar untuk kosmetik, tetapi manusia perlu mengecek.', 'sumber' => 'tidak ada'],
            ['ide_id' => 'I2', 'klaim' => 'Membersihkan wajah dengan lembut', 'status' => 'valid', 'alasan' => 'Sesuai klaim resmi produk pembersih wajah.', 'sumber' => 'Contoh klaim resmi di CRM'],
            ['ide_id' => 'I3', 'klaim' => 'Menghilangkan jerawat dalam 1 malam', 'status' => 'ditolak', 'alasan' => 'Klaim waktu hasil dan terdengar seperti obat. Kosmetik tidak boleh menjanjikan hasil instan.', 'sumber' => 'Aturan iklan kosmetik'],
        ];

        $content = fn (int $version): array => array_slice([
            [
                'ide_id' => 'I1', 'judul' => 'Rutinitas 30 detik sebelum berangkat', 'platform' => 'TikTok', 'durasi_detik' => 30,
                'hook' => $version === 1 ? 'Pagi ini saya pakai ini.' : 'Cuma 30 detik, ini yang saya lakukan sebelum keluar rumah.',
                'adegan' => [
                    ['waktu' => '0 sampai 3 detik', 'visual' => 'Close up wajah di depan cermin, jam dinding terlihat', 'naskah' => 'Cuma 30 detik, ini yang saya lakukan sebelum keluar rumah.', 'teks_layar' => '30 detik sebelum berangkat'],
                    ['waktu' => '3 sampai 18 detik', 'visual' => "Tangan mengambil {$name} dari meja, cara pakai diperlihatkan pelan", 'naskah' => 'Satu langkah, praktis, langsung siap.', 'teks_layar' => 'Praktis dipakai pagi hari'],
                    ['waktu' => '18 sampai 30 detik', 'visual' => 'Berjalan keluar pintu dengan percaya diri', 'naskah' => 'Mau coba juga? Cek keranjang kuning.', 'teks_layar' => 'Cek keranjang kuning'],
                ],
                'cta' => $version === 1 ? 'Beli sekarang.' : 'Cek keranjang kuning dan pakai mulai besok pagi.',
                'caption' => 'Rutinitas pagi yang tidak makan waktu. Kamu tim yang ribet atau tim praktis?',
                'hashtag' => ['#junso', '#skincarepria', '#rutinitaspagi', '#groomingpria'],
                'klaim_dipakai' => ['Praktis dipakai di pagi hari', 'Teksturnya terasa ringan di kulit'],
            ],
            [
                'ide_id' => 'I2', 'judul' => 'Tiga salah kaprah perawatan kulit pria', 'platform' => 'TikTok', 'durasi_detik' => 45,
                'hook' => 'Kalau kamu masih cuci muka pakai sabun mandi, tonton ini.',
                'adegan' => [
                    ['waktu' => '0 sampai 3 detik', 'visual' => 'Memegang sabun batang lalu menggeleng', 'naskah' => 'Kalau kamu masih cuci muka pakai sabun mandi, tonton ini.', 'teks_layar' => 'Salah kaprah nomor satu'],
                    ['waktu' => '3 sampai 35 detik', 'visual' => 'Tiga potongan cepat, satu per salah kaprah', 'naskah' => 'Tiga kebiasaan yang sering keliru, dan cara yang lebih tepat.', 'teks_layar' => 'Tiga kebiasaan keliru'],
                    ['waktu' => '35 sampai 45 detik', 'visual' => "Memperlihatkan {$name}", 'naskah' => 'Mulai dari langkah sederhana. Link ada di profil.', 'teks_layar' => 'Mulai dari yang sederhana'],
                ],
                'cta' => 'Simpan video ini dan cek produknya di profil.',
                'caption' => 'Masih melakukan salah satu dari tiga ini? Tulis nomornya di komentar.',
                'hashtag' => ['#junso', '#edukasiskincare', '#skincarepria'],
                'klaim_dipakai' => ['Membersihkan wajah dengan lembut'],
            ],
        ], 0, $count);

        $all = [
            ['agent' => 'raka', 'attempt' => 1, 'passed' => true, 'output' => ['ringkasan' => 'Contoh: tiga ide dengan sudut cerita berbeda.', 'ide' => $ideas]],
            ['agent' => 'cleo', 'attempt' => 1, 'passed' => true, 'output' => ['ringkasan' => 'Contoh: satu ide dibuang karena klaimnya berisiko.', 'klaim' => $claims, 'ide_lolos' => ['I1', 'I2'], 'ide_dibuang' => [['ide_id' => 'I3', 'judul' => 'Jerawat hilang dalam satu malam', 'alasan' => 'Klaim ditolak: Menghilangkan jerawat dalam 1 malam']], 'tanpa_data_resmi' => false, 'riset' => '']],
            ['agent' => 'nara', 'attempt' => 1, 'passed' => true, 'output' => ['ringkasan' => 'Contoh draf pertama.', 'konten' => $content(1)]],
            ['agent' => 'tara', 'attempt' => 1, 'passed' => false, 'score' => 72, 'output' => ['ringkasan' => 'Contoh: hook dan ajakan masih lemah.', 'skor' => 72, 'batas' => $threshold, 'per_konten' => [['ide_id' => 'I1', 'skor' => 72, 'kekuatan' => ['Alur singkat dan jelas'], 'masalah' => [['bagian' => 'Hook', 'masalah' => 'Hook terlalu umum, belum membuat penasaran.', 'saran' => 'Sebut waktu 30 detik di kalimat pertama.'], ['bagian' => 'CTA', 'masalah' => 'Ajakan beli terlalu keras dan tidak spesifik.', 'saran' => 'Arahkan ke keranjang kuning dengan bahasa santai.']]]]]],
            ['agent' => 'nara', 'attempt' => 2, 'passed' => true, 'feedback' => "Tara, konten I1 bagian Hook: Hook terlalu umum. Saran: Sebut waktu 30 detik di kalimat pertama.\nTara, konten I1 bagian CTA: Ajakan terlalu keras. Saran: Arahkan ke keranjang kuning.", 'output' => ['ringkasan' => 'Contoh revisi sesuai catatan Tara.', 'konten' => $content(2)]],
            ['agent' => 'tara', 'attempt' => 2, 'passed' => true, 'score' => 86, 'output' => ['ringkasan' => 'Contoh: siap diproduksi.', 'skor' => 86, 'batas' => $threshold, 'per_konten' => [['ide_id' => 'I1', 'skor' => 86, 'kekuatan' => ['Hook langsung menyebut manfaat waktu', 'CTA jelas'], 'masalah' => []]]]],
            ['agent' => 'ari', 'attempt' => 1, 'passed' => true, 'output' => ['ringkasan' => 'Contoh: tidak ada klaim liar. Satu klaim perlu dicek manusia.', 'lolos' => true, 'temuan' => [['ide_id' => 'I1', 'tingkat' => 'rendah', 'bagian' => 'Teks layar', 'temuan' => 'Teks layar sebaiknya besar supaya terbaca di HP.', 'saran' => 'Pakai huruf tebal ukuran besar.', 'oleh' => 'ari']], 'klaim_perlu_cek_dipakai' => ['Teksturnya terasa ringan di kulit'], 'perlu_review_manusia' => true]],
        ];

        $steps = collect();
        foreach ($all as $i => $row) {
            if (AgentRoster::index($row['agent']) > $targetIdx) {
                continue;
            }
            // Bila berhenti di Nara, tampilkan draf pertamanya saja.
            if ($target === 'nara' && $row['agent'] === 'nara' && $row['attempt'] > 1) {
                continue;
            }
            $step = new AiMarketingStep([
                'agent' => $row['agent'],
                'round' => 0,
                'attempt' => $row['attempt'],
                'status' => 'done',
                'passed' => $row['passed'],
                'score' => $row['score'] ?? null,
                'output' => $row['output'],
                'sources' => [],
                'feedback' => $row['feedback'] ?? null,
                'model' => 'contoh',
                'tokens' => 0,
                'duration_ms' => 0,
            ]);
            $step->id = $i + 1;
            $steps->push($step);
        }

        $final = $target === 'ari';
        $job = new AiMarketingJob([
            'brief' => [
                'produk' => $product?->name,
                'tujuan' => $brief['goal'] ?? 'penjualan',
                'platform' => $brief['platform'] ?? 'tiktok',
                'jumlah_konten' => $count,
                'catatan' => '',
            ],
            'target_agent' => $target,
            'status' => $final ? AiMarketingJob::SENT : AiMarketingJob::PAUSED,
            'next_agent' => $final ? null : AgentRoster::ORDER[$targetIdx + 1] ?? null,
            'revision_count' => $targetIdx >= AgentRoster::index('tara') ? 1 : 0,
            'human_revisions' => 0,
            'ai_calls' => 0,
            'total_tokens' => 0,
            'decisions' => [],
            'flags' => ['judul' => 'Rutinitas 30 detik sebelum berangkat', 'klaim_perlu_cek' => $final ? 1 : 0, 'temuan_sedang' => 0],
            'status_message' => $final
                ? 'Contoh: lolos audit Ari dan dikirim ke NOT untuk '.($recipient?->name ?? 'Semua Staf').'. Ada satu klaim yang perlu dicek sebelum tayang.'
                : 'Contoh: berhenti di '.AgentRoster::name($target).' sesuai pilihan.',
        ]);
        $job->id = 0;
        $job->setRelation('steps', $steps);
        $job->setRelation('product', $product);
        $job->setRelation('creator', null);
        $job->setRelation('recipient', $recipient);

        return [
            ...$this->presenter->detail($job, null),
            'creator' => 'Mode Presentasi',
            'can' => ['revise' => false, 'send' => false, 'continue' => false, 'retry' => false, 'stop' => false, 'drive' => false],
        ];
    }
}
