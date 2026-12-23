<?php

namespace App\Services\Agents;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\ContentBrief;
use App\Models\MasterSku;
use App\Models\User;
use App\Services\AiInsightService;
use App\Services\Assistant\JunsoMarketingBrain;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Agen Asisten Konten. Membuat draf brief, ide, dan rundown. Draf harus disetujui
 * manusia, dijadwalkan, lalu ditandai tayang oleh tim. Agen tidak pernah memposting.
 * Konten Wave selalu tanpa produk.
 */
class ContentAssistantService
{
    public const PLATFORMS = ['tiktok' => 'TikTok', 'instagram' => 'Instagram', 'shopee' => 'Shopee Video', 'youtube' => 'YouTube Shorts', 'live' => 'TikTok Live'];

    public function __construct(private readonly AiInsightService $ai) {}

    /**
     * @param  list<int>  $skuIds
     * @return array{title: string, body: string, engine: string, products: list<string>}
     */
    public function generate(string $kind, string $topic, string $platform, array $skuIds, bool $isWave, int $minutes = 0): array
    {
        if ($isWave && $skuIds !== []) {
            throw new RuntimeException('Konten Wave harus tanpa produk. Kosongkan pilihan produk.');
        }

        // Hanya nama produk yang dikirim ke AI. Harga, HPP, dan stok tidak dikirim.
        $products = $skuIds === [] ? [] : MasterSku::query()->whereIn('id', $skuIds)->pluck('name')->map(fn ($n): string => (string) $n)->all();
        $platformLabel = self::PLATFORMS[$platform] ?? $platform;
        $productLine = $isWave
            ? 'Ini konten Wave: sama sekali tidak boleh menyebut, menampilkan, atau mengarahkan ke produk apa pun.'
            : ($products === [] ? 'Tidak ada produk khusus.' : 'Produk yang boleh disebut: '.implode(', ', $products).'.');

        $shape = match ($kind) {
            'ide' => 'Buat 5 ide konten. Setiap ide berisi judul, hook 1 kalimat, dan alasan singkat. body berupa daftar bernomor.',
            'rundown' => 'Buat rundown '.($minutes > 0 ? "{$minutes} menit" : '60 menit').' dengan bagian menit ke berapa, isi segmen, dan tugas host. body berupa daftar bernomor.',
            default => 'Buat brief konten berisi tujuan, target penonton, hook, pesan utama, alur visual, CTA, dan kebutuhan aset. body berupa poin-poin dengan judul bagian.',
        };

        $prompt = JunsoMarketingBrain::platformCore('content_agent', false)."\n\n"
            ."Platform {$platformLabel}. Topik: {$topic}. {$productLine} "
            .$shape.' Bahasa Indonesia sehari-hari yang natural untuk pria Indonesia, tanpa tanda kurung, patuh PerBPOM tanpa klaim medis/hasil instan, tanpa harga atau diskon. '
            .'Balas JSON murni dengan kunci title dan body. body berupa teks biasa dengan baris baru.';

        $raw = $this->ai->promptJson($prompt, 'agent.content');
        if (is_string($raw['title'] ?? null) && is_string($raw['body'] ?? null) && trim($raw['body']) !== '') {
            $body = trim($raw['body']);
            if ($isWave && $this->mentionsProduct($body)) {
                $body = "Catatan agen: draf AI menyebut produk, jadi diganti template Wave tanpa produk.\n\n".$this->template($kind, $topic, $platformLabel, [], true, $minutes);
            }

            return ['title' => mb_substr(trim($raw['title']), 0, 200), 'body' => $body, 'engine' => 'gemini', 'products' => $products];
        }

        return [
            'title' => mb_substr(ucfirst($kind).' '.$platformLabel.': '.$topic, 0, 200),
            'body' => $this->template($kind, $topic, $platformLabel, $products, $isWave, $minutes),
            'engine' => 'template',
            'products' => $products,
        ];
    }

    public function canApprove(User $user): bool
    {
        return $user->hasAnyRole(UserRole::Owner, UserRole::Administrator) || $user->hasPermission(Permission::ContentPlannerManage);
    }

    /**
     * Status hanya boleh maju satu langkah: draf, disetujui, terjadwal, tayang.
     *
     * @param  array<string, mixed>  $data
     */
    public function advance(ContentBrief $brief, string $to, User $user, array $data = []): void
    {
        $order = array_flip(ContentBrief::STATUSES);
        if (! isset($order[$to]) || $order[$to] !== ($order[$brief->status] ?? -9) + 1) {
            throw new RuntimeException('Status hanya bisa maju satu langkah: draf, disetujui, terjadwal, lalu tayang.');
        }

        match ($to) {
            'disetujui' => $this->approve($brief, $user),
            'terjadwal' => $brief->update(['status' => 'terjadwal', 'scheduled_at' => $this->requireDate($data['scheduled_at'] ?? null)]),
            'tayang' => $brief->update([
                'status' => 'tayang',
                'posted_url' => $this->requireUrl($data['posted_url'] ?? null),
                'posted_at' => now(),
            ]),
        };
    }

    private function approve(ContentBrief $brief, User $user): void
    {
        if (! $this->canApprove($user)) {
            throw new RuntimeException('Persetujuan konten hanya oleh Owner, Administrator, atau pemegang izin jadwal konten.');
        }
        if ($brief->is_wave && ! empty($brief->products)) {
            throw new RuntimeException('Konten Wave masih berisi produk. Hapus produknya dulu.');
        }
        $brief->update(['status' => 'disetujui', 'approved_by' => $user->id, 'approved_at' => now()]);
    }

    private function requireDate(mixed $value): CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException('Isi tanggal dan jam tayang dulu.');
        }

        return CarbonImmutable::parse($value, 'Asia/Jakarta')->utc();
    }

    private function requireUrl(mixed $value): string
    {
        if (! is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('Tempel tautan konten yang sudah tayang. Agen tidak memposting, tim yang memposting.');
        }

        return mb_substr($value, 0, 500);
    }

    private function mentionsProduct(string $text): bool
    {
        $t = mb_strtolower($text);
        foreach (MasterSku::query()->where('is_active', true)->pluck('product_name') as $name) {
            $n = mb_strtolower(trim((string) $name));
            if (mb_strlen($n) >= 4 && str_contains($t, $n)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $products */
    private function template(string $kind, string $topic, string $platform, array $products, bool $isWave, int $minutes): string
    {
        $productText = $isWave ? 'Tanpa produk, konten Wave.' : ($products === [] ? 'Tidak ada produk khusus.' : implode(', ', $products));

        return match ($kind) {
            'ide' => implode("\n", [
                "1. Mitos atau fakta soal {$topic}. Hook: Banyak cowok salah paham soal ini.",
                "2. Rutinitas 30 detik pagi hari terkait {$topic}. Hook: Cuma butuh setengah menit.",
                "3. Kesalahan paling sering soal {$topic}. Hook: Stop lakukan ini mulai hari ini.",
                "4. Tanya jawab cepat dari komentar penonton soal {$topic}. Hook: Pertanyaan kalian kami jawab.",
                "5. Sebelum dan sesudah kebiasaan baru soal {$topic}. Hook: Bedanya terasa dalam seminggu.",
                '',
                "Platform: {$platform}. Produk: {$productText}",
            ]),
            'rundown' => $this->rundownTemplate($topic, $platform, $productText, $isWave, $minutes > 0 ? $minutes : 60),
            default => implode("\n", [
                "Tujuan: edukasi penonton pria tentang {$topic}.",
                'Target: pria 18 sampai 35 tahun yang baru mulai merawat kulit.',
                "Hook: Satu kebiasaan kecil soal {$topic} yang sering dilupakan.",
                "Pesan utama: {$topic} bisa dimulai dengan langkah sederhana.",
                'Alur visual: pembuka wajah host, masalah, langkah 1 sampai 3, penutup.',
                $isWave ? 'CTA: ikuti akun untuk tips berikutnya, tanpa menyebut produk.' : 'CTA: cek keranjang kuning untuk produk yang dipakai.',
                "Produk: {$productText}",
                "Platform: {$platform}",
                'Aset: 1 video vertikal 30 sampai 45 detik, teks layar, dan suara asli.',
            ]),
        };
    }

    private function rundownTemplate(string $topic, string $platform, string $productText, bool $isWave, int $minutes): string
    {
        $q = max(5, intdiv($minutes, 6));
        $lines = [
            "1. Menit 0 sampai {$q}: sapa penonton, perkenalan topik {$topic}. Host: ajak penonton tap layar.",
            '2. Menit '.$q.' sampai '.($q * 2).": bahas masalah umum soal {$topic}. Host: baca komentar.",
            '3. Menit '.($q * 2).' sampai '.($q * 4).': '.($isWave ? 'tips praktik tanpa produk.' : 'demo pemakaian produk.').' Host: tunjukkan langkah satu per satu.',
            '4. Menit '.($q * 4).' sampai '.($q * 5).': sesi tanya jawab. Host: jawab 3 pertanyaan teratas.',
            '5. Menit '.($q * 5)." sampai {$minutes}: rangkuman dan ajakan ikuti akun".($isWave ? '.' : ' serta cek keranjang.').' Host: ucapkan terima kasih.',
            '',
            "Platform: {$platform}. Produk: {$productText}",
        ];

        return implode("\n", $lines);
    }
}
