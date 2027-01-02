<?php

namespace App\Services\Social;

use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerLog;
use App\Models\ContentPlannerVideo;
use App\Models\SocialPost;
use App\Models\SystemAlert;
use App\Services\SystemAlertService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Mesin posting terjadwal. Dijalankan tiap menit oleh scheduler, hanya di server yang
 * SOCIAL_PUBLISH_ENABLED=true, supaya satu jadwal tidak pernah terposting dua kali.
 */
class SocialPublishService
{
    /** Posting yang masih diproses platform lebih dari ini dianggap gagal. */
    private const PROCESSING_TIMEOUT_MINUTES = 90;

    /** Posting yang terhenti di tengah unggah (server mati) tidak diulang otomatis agar tidak dobel. */
    private const PUBLISHING_STUCK_MINUTES = 45;

    private const BATCH = 5;

    /** Posting yang ditahan karena sambungan platform bermasalah digagalkan setelah lewat sekian jam, supaya tidak tayang basi. */
    public const HOLD_MAX_HOURS = 6;

    /** Persiapan video dibatasi per putaran agar unggahan besar tidak menunda jadwal yang sudah tiba. */
    private const PREPARE_BATCH = 2;

    public function __construct(
        private readonly InstagramPublisher $instagram,
        private readonly FacebookPublisher $facebook,
        private readonly TikTokPublisher $tiktok,
        private readonly ThreadsPublisher $threads,
        private readonly SystemAlertService $alerts,
        private readonly MetaConnectionService $metaConnection,
        private readonly ThreadsConnectionService $threadsConnection,
    ) {}

    /**
     * Platform yang sambungannya sedang ditandai bermasalah. Posting ke platform ini ditahan,
     * tidak dicoba lalu gagal satu per satu, dan otomatis jalan lagi setelah sambungan sehat.
     *
     * @return array<string, string> platform => alasan
     */
    public function heldPlatforms(): array
    {
        $held = [];
        $meta = $this->metaConnection->problem();
        if ($meta !== null) {
            $held[SocialPost::INSTAGRAM] = $meta;
            $held[SocialPost::FACEBOOK] = $meta;
        }
        $threads = $this->threadsConnection->problem();
        if ($threads !== null) {
            $held[SocialPost::THREADS] = $threads;
        }

        return $held;
    }

    /**
     * Tandai posting yang tiba jamnya di platform bermasalah sebagai ditahan, atau gagalkan
     * bila sudah terlalu lama terlewat.
     *
     * @param  array<string, string>  $held
     */
    private function holdDue(array $held): int
    {
        $count = 0;
        SocialPost::query()
            ->whereIn('status', [SocialPost::SCHEDULED, SocialPost::PREPARED])
            ->whereIn('platform', array_keys($held))
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')
            ->limit(50)
            ->get()
            ->each(function (SocialPost $post) use ($held, &$count): void {
                $reason = SocialErrorHint::display($held[$post->platform]) ?? '';
                if ($post->scheduled_at->lt(now()->subHours(self::HOLD_MAX_HOURS))) {
                    $this->fail($post, 'Terlewat lebih dari '.self::HOLD_MAX_HOURS.' jam karena sambungan '.$post->label().' bermasalah, jadi tidak diposting supaya tidak tayang basi. Perbaiki sambungan, lalu jadwalkan ulang. Alasan: '.$reason);

                    return;
                }
                $message = mb_substr('Ditahan sampai sambungan '.$post->label().' pulih, lalu diposting otomatis. Alasan: '.$reason, 0, 1000);
                if ($post->last_error !== $message) {
                    $post->forceFill(['last_error' => $message])->save();
                }
                $count++;
            });

        return $count;
    }

    public static function enabledHere(): bool
    {
        return (bool) config('services.social_publish.enabled');
    }

    public function publisher(string $platform): SocialPublisher
    {
        return match ($platform) {
            SocialPost::INSTAGRAM => $this->instagram,
            SocialPost::FACEBOOK => $this->facebook,
            SocialPost::TIKTOK => $this->tiktok,
            SocialPost::THREADS => $this->threads,
            default => throw new RuntimeException("Platform {$platform} tidak dikenal."),
        };
    }

    /**
     * Urutan tiap menit: yang sudah tiba jamnya didahulukan, baru menyiapkan video untuk jam berikutnya.
     *
     * @return array{started: int, published: int, failed: int, waiting: int, prepared: int, held: int}
     */
    public function run(): array
    {
        $stats = ['started' => 0, 'published' => 0, 'failed' => 0, 'waiting' => 0, 'prepared' => 0, 'held' => 0];
        $held = $this->heldPlatforms();
        if ($held !== []) {
            $stats['held'] = $this->holdDue($held);
        }

        // 1. Unggahan yang terputus di tengah jalan.
        SocialPost::query()
            ->where('status', SocialPost::PUBLISHING)
            ->where('started_at', '<', now()->subMinutes(self::PUBLISHING_STUCK_MINUTES))
            ->get()
            ->each(function (SocialPost $post) use (&$stats): void {
                $this->fail($post, 'Unggahan terhenti di tengah jalan. Cek akun '.$post->label().' dulu sebelum menekan Coba lagi, supaya tidak terposting dua kali.');
                $stats['failed']++;
            });

        // 2. Cek video yang sedang diproses platform.
        SocialPost::query()
            ->where('status', SocialPost::PROCESSING)
            ->orderBy('scheduled_at')
            ->limit(20)
            ->get()
            ->each(function (SocialPost $post) use (&$stats): void {
                $stats[$this->checkOne($post)]++;
            });

        // 3. Video yang sudah disiapkan dan tiba jamnya: Instagram diterbitkan sekarang,
        //    Facebook dicek karena Facebook sendiri yang menayangkannya.
        $ready = SocialPost::query()
            ->where('status', SocialPost::PREPARED)
            ->where('scheduled_at', '<=', now())
            ->whereNotIn('platform', array_keys($held))
            ->orderBy('scheduled_at')
            ->limit(20)
            ->pluck('id');

        foreach ($ready as $id) {
            $claimed = SocialPost::query()
                ->whereKey($id)
                ->where('status', SocialPost::PREPARED)
                ->update(['status' => SocialPost::PROCESSING, 'started_at' => now()]);
            if ($claimed !== 1) {
                continue;
            }

            /** @var SocialPost $post */
            $post = SocialPost::query()->with('item')->findOrFail($id);
            $stats[$this->checkOne($post)]++;
        }

        // 4. Mulai jadwal yang sudah tiba jamnya tapi belum disiapkan, misalnya TikTok
        //    atau jadwal yang dibuat terlalu dekat dengan jam tayang.
        $due = SocialPost::query()
            ->where('status', SocialPost::SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->whereNotIn('platform', array_keys($held))
            ->orderBy('scheduled_at')
            ->limit(self::BATCH)
            ->pluck('id');

        foreach ($due as $id) {
            $claimed = SocialPost::query()
                ->whereKey($id)
                ->where('status', SocialPost::SCHEDULED)
                ->update([
                    'status' => SocialPost::PUBLISHING,
                    'started_at' => now(),
                    'last_error' => null,
                    'attempts' => DB::raw('attempts + 1'),
                ]);
            if ($claimed !== 1) {
                continue;
            }

            /** @var SocialPost $post */
            $post = SocialPost::query()->with('item')->findOrFail($id);
            $stats['started']++;
            $result = $this->startOne($post);
            if ($result !== 'waiting') {
                $stats[$result]++;
            }
        }

        // 5. Siapkan video untuk jadwal berikutnya agar tayang tepat jamnya.
        $stats['prepared'] = $this->prepareUpcoming($stats, array_keys($held));

        return $stats;
    }

    /**
     * Unggah lebih awal video Instagram dan Facebook yang jamnya sudah dekat.
     *
     * @param  array<string, int>  $stats
     * @param  list<string>  $skip
     */
    private function prepareUpcoming(array &$stats, array $skip = []): int
    {
        $candidates = collect();
        foreach (array_diff([SocialPost::INSTAGRAM, SocialPost::FACEBOOK, SocialPost::THREADS], $skip) as $platform) {
            $publisher = $this->publisher($platform);
            if (! $publisher instanceof PreparablePublisher) {
                continue;
            }
            $candidates = $candidates->merge(SocialPost::query()
                ->where('status', SocialPost::SCHEDULED)
                ->where('platform', $platform)
                ->where('scheduled_at', '>', now()->addMinutes($publisher->prepareMinLeadMinutes()))
                ->where('scheduled_at', '<=', now()->addMinutes($publisher->prepareWindowMinutes()))
                ->get(['id', 'scheduled_at']));
        }

        $prepared = 0;
        foreach ($candidates->sortBy('scheduled_at')->take(self::PREPARE_BATCH) as $candidate) {
            $claimed = SocialPost::query()
                ->whereKey($candidate->id)
                ->where('status', SocialPost::SCHEDULED)
                ->update([
                    'status' => SocialPost::PUBLISHING,
                    'started_at' => now(),
                    'last_error' => null,
                    'attempts' => DB::raw('attempts + 1'),
                ]);
            if ($claimed !== 1) {
                continue;
            }

            /** @var SocialPost $post */
            $post = SocialPost::query()->with('item')->findOrFail($candidate->id);
            /** @var PreparablePublisher $publisher */
            $publisher = $this->publisher($post->platform);

            $video = ContentPlannerVideo::query()->where('content_planner_item_id', $post->content_planner_item_id)->first();
            if ($video === null || ! is_file($video->fullPath())) {
                $this->fail($post, 'File video konten ini tidak ditemukan. Unggah ulang videonya lalu tekan Coba lagi.');
                $stats['failed']++;

                continue;
            }
            if (! $publisher->ready()) {
                $this->fail($post, $post->label().' belum tersambung untuk posting. Administrator perlu menyambungkannya di Setelan API.');
                $stats['failed']++;

                continue;
            }

            try {
                $publisher->prepare($post, $video);
                $post->forceFill(['status' => SocialPost::PREPARED])->save();
                $prepared++;
            } catch (Throwable $e) {
                $this->fail($post, $e->getMessage());
                $stats['failed']++;
            }
        }

        return $prepared;
    }

    /**
     * Lepas video yang sudah disiapkan agar jadwalnya bisa diubah atau dibatalkan.
     * Mengembalikan pesan error bila platform menolak, atau null bila berhasil.
     */
    public function releasePrepared(SocialPost $post, string $nextStatus = SocialPost::SCHEDULED): ?string
    {
        if ($post->scheduled_at->lte(now()->addMinute())) {
            return 'Video '.$post->label().' akan tayang kurang dari 1 menit lagi, jadi sudah tidak bisa diubah atau dibatalkan.';
        }

        $locked = SocialPost::query()
            ->whereKey($post->id)
            ->where('status', SocialPost::PREPARED)
            ->update(['status' => SocialPost::PUBLISHING]);
        if ($locked !== 1) {
            return 'Status jadwal ini baru saja berubah. Muat ulang lalu coba lagi.';
        }

        $publisher = $this->publisher($post->platform);
        try {
            if ($publisher instanceof PreparablePublisher) {
                $publisher->release($post);
            }
        } catch (Throwable $e) {
            SocialPost::query()->whereKey($post->id)->update(['status' => SocialPost::PREPARED]);

            return 'Video yang sudah disiapkan di '.$post->label().' gagal dibatalkan: '.mb_substr($e->getMessage(), 0, 200).' Coba lagi sebentar lagi.';
        }

        $post->forceFill([
            'status' => $nextStatus,
            'external_id' => null,
            'started_at' => null,
        ])->save();

        return null;
    }

    /** @return 'published'|'failed'|'waiting' */
    private function startOne(SocialPost $post): string
    {
        $video = ContentPlannerVideo::query()->where('content_planner_item_id', $post->content_planner_item_id)->first();
        if ($video === null || ! is_file($video->fullPath())) {
            $this->fail($post, 'File video konten ini tidak ditemukan. Unggah ulang videonya lalu tekan Coba lagi.');

            return 'failed';
        }

        $publisher = $this->publisher($post->platform);
        if (! $publisher->ready()) {
            $this->fail($post, $post->label().' belum tersambung untuk posting. Administrator perlu menyambungkannya di Setelan API.');

            return 'failed';
        }

        try {
            $publisher->start($post, $video);
            $post->forceFill(['status' => SocialPost::PROCESSING])->save();
        } catch (Throwable $e) {
            $this->fail($post, $e->getMessage());

            return 'failed';
        }

        return $this->checkOne($post->refresh());
    }

    /** @return 'published'|'failed'|'waiting' */
    private function checkOne(SocialPost $post): string
    {
        try {
            $done = $this->publisher($post->platform)->check($post);
        } catch (Throwable $e) {
            $this->fail($post, $e->getMessage());

            return 'failed';
        }

        if (! $done) {
            if ($post->started_at !== null && $post->started_at->lt(now()->subMinutes(self::PROCESSING_TIMEOUT_MINUTES))) {
                $this->fail($post, $post->label().' tidak menyelesaikan proses video dalam '.self::PROCESSING_TIMEOUT_MINUTES.' menit. Cek akun '.$post->label().' sebelum mencoba lagi.');

                return 'failed';
            }

            return 'waiting';
        }

        $post->forceFill([
            'status' => SocialPost::PUBLISHED,
            'published_at' => now(),
            'last_error' => null,
        ])->save();
        $this->afterPublished($post);

        return 'published';
    }

    /**
     * Sesuaikan Content Planner: catat di riwayat, isi Link Post bila kosong,
     * dan tandai POSTED bila semua jadwal konten ini sudah tayang.
     */
    private function afterPublished(SocialPost $post): void
    {
        $item = ContentPlannerItem::query()->find($post->content_planner_item_id);
        if ($item === null) {
            return;
        }

        $remaining = SocialPost::query()
            ->where('content_planner_item_id', $item->id)
            ->whereIn('status', SocialPost::PENDING)
            ->exists();

        $changes = [];
        if (($item->post_link ?? '') === '' && $post->post_url) {
            $changes['post_link'] = $post->post_url;
        }
        if (! $remaining) {
            $changes['status'] = 'POSTED';
        }
        if ($changes !== []) {
            $item->forceFill($changes)->save();
        }

        ContentPlannerLog::query()->create([
            'user_id' => $post->created_by,
            'content_planner_item_id' => $item->id,
            'action' => 'auto_post',
            'summary' => mb_substr('Terposting otomatis ke '.$post->label().': '.$item->title, 0, 255),
            'affected_date' => $item->post_date,
        ]);
    }

    private function fail(SocialPost $post, string $message): void
    {
        $message = mb_substr($message, 0, 1000);
        $post->forceFill(['status' => SocialPost::FAILED, 'last_error' => $message])->save();

        $title = $post->item?->title ?? ('Konten #'.$post->content_planner_item_id);
        try {
            ContentPlannerLog::query()->create([
                'user_id' => $post->created_by,
                'content_planner_item_id' => $post->content_planner_item_id,
                'action' => 'auto_post_failed',
                'summary' => mb_substr('Gagal posting ke '.$post->label().': '.$message, 0, 255),
                'affected_date' => $post->item?->post_date,
            ]);

            $this->alerts->report(
                code: 'social.publish_failed',
                title: 'Posting otomatis ke '.$post->label().' gagal',
                message: mb_substr($title.': '.$message, 0, 900),
                severity: SystemAlert::SEVERITY_WARNING,
                actionHint: 'Buka NOT, tab Content Planner, lalu buka konten tersebut untuk mencoba lagi.',
                actionUrl: '/tasks',
                context: ['social_post_id' => $post->id, 'platform' => $post->platform],
            );
        } catch (Throwable $e) {
            Log::warning('Catatan gagal posting tidak tersimpan: '.$e->getMessage());
        }
    }
}
