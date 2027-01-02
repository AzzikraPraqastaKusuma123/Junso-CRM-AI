<?php

namespace App\Services\Social\Broadcast;

use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Mesin posting foto, carousel, teks, dan Story. Dijalankan tiap menit hanya di server
 * yang SOCIAL_PUBLISH_ENABLED=true, sama seperti mesin posting video.
 */
class BroadcastPublishService
{
    private const PROCESSING_TIMEOUT_MINUTES = 60;

    private const PUBLISHING_STUCK_MINUTES = 30;

    private const BATCH = 8;

    public function __construct(
        private readonly InstagramBroadcast $instagram,
        private readonly FacebookBroadcast $facebook,
        private readonly ThreadsBroadcast $threads,
        private readonly TikTokPhotoBroadcast $tiktok,
        private readonly TikTokInboxBroadcast $tiktokInbox,
    ) {}

    public function publisher(string $platform): BroadcastPublisher
    {
        return match ($platform) {
            SocialPost::INSTAGRAM => $this->instagram,
            SocialPost::FACEBOOK => $this->facebook,
            SocialPost::THREADS => $this->threads,
            SocialPost::TIKTOK => $this->tiktok,
            default => throw new RuntimeException("Platform {$platform} tidak dikenal."),
        };
    }

    /** Publisher untuk satu postingan. Draf TikTok memakai jalur unggah ke kotak draf aplikasi. */
    public function publisherFor(SocialBroadcast $broadcast): BroadcastPublisher
    {
        return $broadcast->platform === SocialPost::TIKTOK && $broadcast->format === SocialBroadcast::DRAF
            ? $this->tiktokInbox
            : $this->publisher($broadcast->platform);
    }

    /** @return list<string> */
    public function formatsFor(string $platform): array
    {
        $formats = $this->publisher($platform)->formats();

        return $platform === SocialPost::TIKTOK ? [...$formats, ...$this->tiktokInbox->formats()] : $formats;
    }

    /** @return array{started: int, published: int, failed: int, waiting: int} */
    public function run(): array
    {
        $stats = ['started' => 0, 'published' => 0, 'failed' => 0, 'waiting' => 0];

        SocialBroadcast::query()
            ->where('status', SocialBroadcast::PUBLISHING)
            ->where('started_at', '<', now()->subMinutes(self::PUBLISHING_STUCK_MINUTES))
            ->get()
            ->each(function (SocialBroadcast $b) use (&$stats): void {
                $this->fail($b, 'Pengiriman terhenti di tengah jalan. Cek akun '.$b->label().' dulu sebelum mencoba lagi, supaya tidak terposting dua kali.');
                $stats['failed']++;
            });

        SocialBroadcast::query()
            ->where('status', SocialBroadcast::PROCESSING)
            ->orderBy('scheduled_at')
            ->limit(20)
            ->get()
            ->each(function (SocialBroadcast $b) use (&$stats): void {
                $stats[$this->checkOne($b)]++;
            });

        $due = SocialBroadcast::query()
            ->where('status', SocialBroadcast::SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')
            ->limit(self::BATCH)
            ->pluck('id');

        foreach ($due as $id) {
            $claimed = SocialBroadcast::query()->whereKey($id)->where('status', SocialBroadcast::SCHEDULED)->update([
                'status' => SocialBroadcast::PUBLISHING,
                'started_at' => now(),
                'last_error' => null,
                'attempts' => DB::raw('attempts + 1'),
            ]);
            if ($claimed !== 1) {
                continue;
            }

            /** @var SocialBroadcast $b */
            $b = SocialBroadcast::query()->findOrFail($id);
            $stats['started']++;
            $publisher = $this->publisherFor($b);
            if (! $publisher->ready()) {
                $this->fail($b, $b->label().' belum tersambung untuk posting. Administrator perlu menyambungkannya.');
                $stats['failed']++;

                continue;
            }

            try {
                $publisher->start($b);
                $b->forceFill(['status' => SocialBroadcast::PROCESSING])->save();
            } catch (Throwable $e) {
                $this->fail($b, $e->getMessage());
                $stats['failed']++;

                continue;
            }

            $result = $this->checkOne($b->refresh());
            if ($result !== 'waiting') {
                $stats[$result]++;
            }
        }

        return $stats;
    }

    /** @return 'published'|'failed'|'waiting' */
    private function checkOne(SocialBroadcast $b): string
    {
        try {
            $done = $this->publisherFor($b)->check($b);
        } catch (Throwable $e) {
            $this->fail($b, $e->getMessage());

            return 'failed';
        }

        if (! $done) {
            if ($b->started_at !== null && $b->started_at->lt(now()->subMinutes(self::PROCESSING_TIMEOUT_MINUTES))) {
                $this->fail($b, $b->label().' tidak menyelesaikan proses dalam '.self::PROCESSING_TIMEOUT_MINUTES.' menit.');

                return 'failed';
            }

            return 'waiting';
        }

        $b->forceFill(['status' => SocialBroadcast::PUBLISHED, 'published_at' => now(), 'last_error' => null])->save();

        return 'published';
    }

    private function fail(SocialBroadcast $b, string $message): void
    {
        $short = mb_substr($message, 0, 1000);
        $b->forceFill(['status' => SocialBroadcast::FAILED, 'last_error' => $short])->save();

        \Illuminate\Support\Facades\Log::warning('Broadcast sosial gagal diposting', [
            'broadcast_id' => $b->id,
            'platform' => $b->platform,
            'error' => $short,
        ]);

        try {
            app(\App\Services\SystemAlertService::class)->report(
                code: 'social.broadcast_failed',
                title: 'Broadcast konten ke '.ucfirst((string) $b->platform).' gagal',
                message: mb_substr($short, 0, 400),
                severity: \App\Models\SystemAlert::SEVERITY_WARNING,
                actionHint: 'Buka Jadwal AI untuk melihat penyebab dan klik Coba lagi setelah sambungan diperbaiki.',
                actionUrl: '/agen/jadwal',
            );
        } catch (Throwable) {
        }
    }

    /** Coba lagi postingan yang gagal, paling cepat 1 menit dari sekarang. */
    public function retry(SocialBroadcast $b): void
    {
        if ($b->status !== SocialBroadcast::FAILED) {
            throw new RuntimeException('Hanya postingan yang gagal yang bisa dicoba lagi.');
        }
        $b->forceFill([
            'status' => SocialBroadcast::SCHEDULED,
            'scheduled_at' => $b->scheduled_at !== null && $b->scheduled_at->isFuture() ? $b->scheduled_at : now()->addMinute(),
            'external_id' => null,
            'last_error' => null,
        ])->save();
    }

    public function cancel(SocialBroadcast $b): void
    {
        $done = SocialBroadcast::query()->whereKey($b->id)
            ->whereIn('status', [SocialBroadcast::SCHEDULED, SocialBroadcast::WAITING_LIVE, SocialBroadcast::FAILED])
            ->update(['status' => SocialBroadcast::CANCELLED]);
        if ($done !== 1) {
            throw new RuntimeException('Postingan ini sudah mulai dikirim atau sudah tayang.');
        }
    }
}
