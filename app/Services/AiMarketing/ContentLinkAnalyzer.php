<?php

namespace App\Services\AiMarketing;

use App\Models\AiProductFact;
use App\Models\ContentLinkAnalysis;
use App\Models\ContentPlannerItem;
use App\Models\ContentPost;
use App\Models\MasterSku;
use App\Models\User;
use App\Services\Assistant\GeminiAssistant;
use App\Services\ContentPlannerLinkService;
use App\Services\Social\MetaConnectionService;
use App\Services\TikTokContentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Analisis konten dari link video. AI hanya melihat apa yang boleh dilihat:
 * video penuh untuk YouTube publik, konten milik Junso yang filenya bisa diambil lewat API resmi,
 * atau rekaman layar yang diunggah sendiri. Selain itu AI hanya membaca sampul, caption, dan angka.
 * Video milik orang lain tidak pernah diunduh.
 */
final class ContentLinkAnalyzer
{
    public const DAILY_LIMIT = 30;

    public const MAX_LINKS = 5;

    private const VIDEO_MAX_BYTES = 200 * 1024 * 1024;

    private const IMAGE_MAX_BYTES = 5 * 1024 * 1024;

    private const AD_PLATFORMS = ['meta_ads', 'tiktok_ads'];

    public function __construct(
        private readonly LinkInspector $links,
        private readonly GeminiAssistant $ai,
        private readonly ClaimGuard $guard,
        private readonly AiMarketingConfig $config,
        private readonly MetaConnectionService $meta,
        private readonly PublicPageReader $reader,
        private readonly YouTubeData $youtube,
    ) {}

    public function usedToday(User $user): int
    {
        $start = CarbonImmutable::now('Asia/Jakarta')->startOfDay()->utc();

        return ContentLinkAnalysis::query()->where('user_id', $user->id)
            ->when(ContentPlannerLinkService::ready(), fn ($q) => $q->where('auto', false))
            ->where('created_at', '>=', $start)->count();
    }

    /**
     * @param  list<string>  $urls
     * @param  array{token: string, name: string}|null  $recording  rekaman layar yang sudah diunggah, hanya untuk satu link
     * @return list<ContentLinkAnalysis>
     */
    public function create(User $user, array $urls, ?array $recording = null): array
    {
        $urls = array_values(array_unique(array_filter(array_map('trim', $urls), fn (string $u): bool => $u !== '')));
        if ($urls === []) {
            throw new RuntimeException('Tempel minimal satu link video.');
        }
        if (count($urls) > self::MAX_LINKS) {
            throw new RuntimeException('Maksimal '.self::MAX_LINKS.' link sekali kirim.');
        }
        if ($recording !== null && count($urls) !== 1) {
            throw new RuntimeException('Rekaman layar hanya bisa dipasang untuk satu link.');
        }
        $this->assertQuota($user, count($urls));

        foreach ($urls as $url) {
            if (mb_strlen($url) > 500 || $this->links->detect($url) === null) {
                throw new RuntimeException('Link ini belum dikenali: '.Str::limit($url, 80).'. Pakai link TikTok, Instagram, Facebook, YouTube, Shopee Video, atau Threads.');
            }
        }

        $video = $recording !== null ? $this->claimRecording($user, $recording) : [];

        $rows = [];
        foreach ($urls as $url) {
            $found = (array) $this->links->detect($url);
            $rows[] = ContentLinkAnalysis::create([
                'user_id' => $user->id,
                'url' => $url,
                'canonical_url' => $found['canonical'] ?? null,
                'platform' => $found['platform'] ?? 'lainnya',
                'status' => ContentLinkAnalysis::QUEUED,
                ...$video,
            ]);
        }

        return $rows;
    }

    /** Analisis konten yang sudah tersinkron, dipakai tombol Analisis di kartu konten terbaik dan terlemah. */
    public function createFromPost(User $user, ContentPost $post): ContentLinkAnalysis
    {
        $url = trim((string) $post->url);
        if ($url === '' || $this->links->detect($url) === null) {
            throw new RuntimeException('Konten ini belum punya link video yang bisa dianalisis.');
        }
        $this->assertQuota($user, 1);
        $found = (array) $this->links->detect($url);

        return ContentLinkAnalysis::create([
            'user_id' => $user->id,
            'url' => mb_substr($url, 0, 500),
            'canonical_url' => $found['canonical'] ?? null,
            'platform' => $found['platform'] ?? (string) $post->platform,
            'ownership' => ContentLinkAnalysis::OWN,
            'content_post_id' => $post->id,
            'status' => ContentLinkAnalysis::QUEUED,
        ]);
    }

    /**
     * Analisis konten yang tayang dari satu Jadwal Konten NOT. AI ikut membandingkan hasilnya dengan rencana.
     * Analisis otomatis tidak memakai jatah harian orang.
     */
    public function createFromPlanner(User $user, ContentPlannerItem $item, bool $auto = false): ContentLinkAnalysis
    {
        if (! ContentPlannerLinkService::ready()) {
            throw new RuntimeException('Analisis Jadwal Konten aktif sesudah pembaruan database selesai. Minta admin menjalankan pembaruan CRM.');
        }
        $url = trim((string) $item->post_link);
        if ($url === '' || mb_strlen($url) > 500 || $this->links->detect($url) === null) {
            throw new RuntimeException('Jadwal ini belum punya link postingan yang bisa dianalisis. Tempel link TikTok, Instagram, Facebook, YouTube, atau Threads lebih dulu.');
        }
        if (ContentLinkAnalysis::query()->where('content_planner_item_id', $item->id)->whereIn('status', [ContentLinkAnalysis::QUEUED, ContentLinkAnalysis::PROCESSING])->exists()) {
            throw new RuntimeException('Konten ini sedang dianalisis. Tunggu sebentar.');
        }
        if (! $auto) {
            $this->assertQuota($user, 1);
        }
        $found = (array) $this->links->detect($url);

        return ContentLinkAnalysis::create([
            'user_id' => $user->id,
            'url' => $url,
            'canonical_url' => $found['canonical'] ?? null,
            'platform' => $found['platform'] ?? 'lainnya',
            'ownership' => $item->content_post_id !== null ? ContentLinkAnalysis::OWN : ContentLinkAnalysis::EXTERNAL,
            'content_post_id' => $item->content_post_id,
            'content_planner_item_id' => $item->id,
            'auto' => $auto,
            'status' => ContentLinkAnalysis::QUEUED,
        ]);
    }

    private function assertQuota(User $user, int $count): void
    {
        $left = self::DAILY_LIMIT - $this->usedToday($user);
        if ($count > $left) {
            throw new RuntimeException($left <= 0
                ? 'Jatah analisis link hari ini sudah habis ('.self::DAILY_LIMIT.' per hari). Coba lagi besok.'
                : "Sisa jatah analisis hari ini tinggal {$left} link.");
        }
    }

    /** Ulangi analisis yang gagal atau menunggu rekaman. Rekaman baru boleh dipasang. */
    public function retry(ContentLinkAnalysis $row, User $user, ?array $recording = null): void
    {
        if ($row->isPending()) {
            return;
        }
        $video = $recording !== null ? $this->claimRecording($user, $recording) : [];
        if ($video !== []) {
            $this->deleteVideo($row);
        }
        $row->forceFill([
            'status' => ContentLinkAnalysis::QUEUED,
            'error' => null,
            'result' => null,
            'claims' => null,
            'finished_at' => null,
            ...($video !== [] ? [...$video, 'gemini_file_name' => null, 'gemini_file_uri' => null, 'gemini_file_expires_at' => null] : []),
        ])->save();
    }

    public function delete(ContentLinkAnalysis $row): void
    {
        $this->deleteVideo($row);
        $row->delete();
    }

    /** Proses satu analisis. Aman dipanggil berulang dari halaman dan dari jadwal. */
    public function process(ContentLinkAnalysis $row): void
    {
        $lock = Cache::lock("content-link:{$row->id}", 180);
        if (! $lock->get()) {
            return;
        }

        try {
            $row->refresh();
            if (! $row->isPending()) {
                return;
            }
            $row->forceFill(['status' => ContentLinkAnalysis::PROCESSING])->save();
            $this->run($row);
        } catch (VideoStillProcessing $e) {
            $row->forceFill(['status' => ContentLinkAnalysis::PROCESSING, 'error' => $e->getMessage()])->save();
        } catch (Throwable $e) {
            if ($row->video_path && str_starts_with(basename($row->video_path), $row->id.'-')) {
                $this->deleteVideo($row);
            }
            $row->forceFill([
                'status' => ContentLinkAnalysis::FAILED,
                'error' => mb_substr($e instanceof RuntimeException ? $e->getMessage() : 'Analisis gagal. Coba lagi.', 0, 500),
                'finished_at' => now(),
            ])->save();
            if (! $e instanceof RuntimeException) {
                report($e);
            }
        } finally {
            $lock->release();
        }
    }

    private function run(ContentLinkAnalysis $row): void
    {
        $found = $this->links->resolve($row->url) ?? $this->links->detect($row->url);
        if ($found === null) {
            throw new RuntimeException('Link tidak dikenali.');
        }
        $platform = $found['platform'];
        $canonical = $found['canonical'];

        $linked = $row->content_post_id ? ContentPost::query()->find($row->content_post_id) : null;
        $post = $linked ?? $this->matchPost($platform, $found['id'], $canonical, $row->url);

        // Saat melanjutkan video yang masih diproses Gemini, data halaman tidak perlu dibaca ulang.
        $resume = ($row->video_path || $row->gemini_file_name) && $row->metrics !== null;
        $ext = null;
        if ($post !== null) {
            $meta = $this->metaFromPost($post);
            $metrics = $this->metrics($post);
        } elseif ($resume) {
            $meta = ['title' => $row->title, 'author' => $row->author, 'cover' => $row->cover_url];
            $metrics = $row->metrics;
        } else {
            $ext = $this->external($platform, $found, $canonical);
            $meta = $ext['meta'];
            $metrics = $ext['metrics'];
        }

        $row->forceFill([
            'platform' => $platform,
            'canonical_url' => mb_substr($canonical, 0, 500),
            'ownership' => $post !== null ? ContentLinkAnalysis::OWN : ContentLinkAnalysis::EXTERNAL,
            'content_post_id' => $post?->id,
            'title' => mb_substr((string) ($meta['title'] ?? ''), 0, 300) ?: null,
            'author' => mb_substr((string) ($meta['author'] ?? ''), 0, 120) ?: null,
            'cover_url' => mb_substr((string) ($meta['cover'] ?? ''), 0, 1000) ?: null,
            'metrics' => $metrics,
            'error' => null,
        ])->save();

        [$mode, $parts] = $this->media($row, $platform, $found['id'], $canonical, $post, $ext);

        if ($mode === null) {
            $this->deleteVideo($row);
            $row->forceFill([
                'status' => ContentLinkAnalysis::NEEDS_RECORDING,
                'mode' => null,
                'error' => $this->needsRecordingReason($platform),
                'finished_at' => now(),
            ])->save();

            return;
        }

        $brand = $this->config->brand();
        $model = $this->config->settings()['models']['raka'] ?? null;
        $plan = $row->content_planner_item_id !== null;
        $res = $this->ai->structured(
            $this->system($brand),
            $this->prompt($row->fresh() ?? $row, $mode),
            $this->schema($plan),
            'ai_marketing.link_analysis',
            $mode === ContentLinkAnalysis::MODE_VIDEO ? 4500 : 3500,
            $model ?: null,
            $row->user_id,
            $parts,
        );

        $result = $this->clean($res['data'], $plan);
        $text = implode("\n", array_filter([
            (string) $row->title,
            $result['ringkasan'],
            $result['teks_layar'],
            $result['cta'],
            ...$result['saran'],
            $result['ide_versi_baru']['hook'],
            $result['ide_versi_baru']['alur'],
        ]));

        $row->forceFill([
            'mode' => $mode,
            'status' => ContentLinkAnalysis::DONE,
            'result' => $result,
            'claims' => $this->guard->scan($text, $this->forbiddenWords($brand)),
            'tokens' => (int) $res['tokens'],
            'model' => mb_substr((string) $res['model'], 0, 80),
            'error' => null,
            'finished_at' => now(),
        ])->save();

        $this->deleteVideo($row);
    }

    /**
     * @return array{0: ?string, 1: list<array<string, mixed>>}
     */
    /** @param  array<string, mixed>|null  $ext */
    private function media(ContentLinkAnalysis $row, string $platform, ?string $id, string $canonical, ?ContentPost $post, ?array $ext = null): array
    {
        if ($row->video_path || $row->gemini_file_name) {
            return [ContentLinkAnalysis::MODE_VIDEO, $this->geminiVideo($row)];
        }

        if ($platform === 'youtube' && $id !== null) {
            return [ContentLinkAnalysis::MODE_VIDEO, [['fileData' => ['fileUri' => $canonical]]]];
        }

        if ($post !== null && in_array($platform, ['instagram', 'facebook'], true)) {
            try {
                if ($this->downloadOwnMeta($row, $platform, $post)) {
                    return [ContentLinkAnalysis::MODE_VIDEO, $this->geminiVideo($row)];
                }
            } catch (VideoStillProcessing $e) {
                throw $e;
            } catch (Throwable) {
                // Bila file tidak bisa diambil, lanjut dengan sampul dan angka.
                $this->deleteVideo($row);
            }
        }

        // Video akun lain dari API resmi atau halaman publik: diunduh sementara lalu ditonton AI.
        if ($post === null && is_array($ext['video'] ?? null)) {
            try {
                $dir = "ai-marketing-videos/link-analysis/{$row->user_id}";
                Storage::disk('local')->makeDirectory($dir);
                $path = "{$dir}/".$row->id.'-'.Str::random(12).'.mp4';
                $this->reader->download($ext['video']['url'], Storage::disk('local')->path($path), self::VIDEO_MAX_BYTES, $ext['video']['jar'] ?? null, $ext['video']['referer'] ?? null);
                $row->forceFill(['video_path' => $path, 'video_mime' => 'video/mp4'])->save();

                return [ContentLinkAnalysis::MODE_VIDEO, $this->geminiVideo($row)];
            } catch (VideoStillProcessing $e) {
                throw $e;
            } catch (Throwable) {
                // Bila video tidak bisa diambil, lanjut dengan sampul, caption, dan angka.
                $this->deleteVideo($row);
            }
        }

        $hasText = trim((string) $row->title) !== '';
        $external = $post === null;
        if ($external && $row->cover_url === null && ! $hasText) {
            return [null, []];
        }

        $image = $row->cover_url ? $this->inlineImage((string) $row->cover_url) : null;
        // Sampul dari API TikTok kedaluwarsa setelah beberapa hari: minta yang baru lewat koneksi TikTok Konten.
        if ($image === null && $post !== null && $platform === 'tiktok') {
            $fresh = $this->freshTikTok((string) $post->external_id) ?? $this->oembed($platform, $canonical);
            if ($fresh['cover']) {
                $image = $this->inlineImage($fresh['cover']);
                $row->forceFill(['cover_url' => mb_substr($fresh['cover'], 0, 1000)])->save();
            }
            if (trim((string) $row->title) === '' && $fresh['title']) {
                $row->forceFill(['title' => mb_substr($fresh['title'], 0, 300)])->save();
                $hasText = true;
            }
        }
        if ($image !== null) {
            return [ContentLinkAnalysis::MODE_COVER, [$image]];
        }
        if ($hasText || $post !== null) {
            return [ContentLinkAnalysis::MODE_TEXT, []];
        }

        return [null, []];
    }

    /** @return list<array<string, mixed>> */
    private function geminiVideo(ContentLinkAnalysis $row): array
    {
        $expires = $row->gemini_file_expires_at;
        $fresh = $expires !== null && $expires->gt(now()->addMinutes(5));
        $part = fn (string $mime, string $uri): array => [['fileData' => ['mimeType' => $mime, 'fileUri' => $uri]]];

        if ($fresh && $row->gemini_file_uri) {
            return $part($row->video_mime ?: 'video/mp4', $row->gemini_file_uri);
        }
        if ($fresh && $row->gemini_file_name) {
            $state = $this->ai->geminiFileState($row->gemini_file_name);
            if ($state['state'] === 'ACTIVE' && $state['uri'] !== '') {
                $row->forceFill(['gemini_file_uri' => $state['uri']])->save();

                return $part($state['mimeType'] ?: ($row->video_mime ?: 'video/mp4'), $state['uri']);
            }
            if ($state['state'] === 'PROCESSING') {
                throw new VideoStillProcessing('Gemini masih memproses video. Dilanjutkan otomatis.');
            }
            $row->forceFill(['gemini_file_uri' => null, 'gemini_file_name' => null, 'gemini_file_expires_at' => null])->save();
            if ($state['state'] === 'FAILED') {
                throw new RuntimeException('Gemini gagal memproses video. Coba unggah rekaman MP4.');
            }
        }

        if (! $row->video_path || ! Storage::disk('local')->exists($row->video_path)) {
            throw new RuntimeException('File video sudah tidak ada di server. Unggah rekaman lagi lalu tekan Coba lagi.');
        }

        $uploaded = $this->ai->uploadGeminiFile($row->video_path, (string) ($row->video_mime ?: 'video/mp4'), 'analisis-link-'.$row->id);
        $active = $uploaded['state'] === 'ACTIVE';
        $row->forceFill([
            'gemini_file_uri' => $active ? $uploaded['uri'] : null,
            'gemini_file_name' => $uploaded['name'],
            'gemini_file_expires_at' => $uploaded['expiresAt'] ? Carbon::parse($uploaded['expiresAt']) : now()->addHours(47),
        ])->save();

        if (! $active) {
            throw new VideoStillProcessing('Video sudah terkirim, Gemini masih memprosesnya. Dilanjutkan otomatis.');
        }

        return $part($uploaded['mimeType'], $uploaded['uri']);
    }

    /** Ambil file video konten Junso sendiri lewat Graph API resmi. */
    private function downloadOwnMeta(ContentLinkAnalysis $row, string $platform, ContentPost $post): bool
    {
        $page = $this->meta->page();
        if ($page === null || (string) $post->external_id === '') {
            return false;
        }

        if ($platform === 'instagram') {
            $info = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl((string) $post->external_id), [
                'fields' => 'media_type,media_url',
                'access_token' => $page['token'],
            ]));
            if (strtoupper((string) ($info['media_type'] ?? '')) !== 'VIDEO') {
                return false;
            }
            $src = (string) ($info['media_url'] ?? '');
        } else {
            if (! str_starts_with((string) $post->external_id, 'fbvid_')) {
                return false;
            }
            $info = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl(substr((string) $post->external_id, 6)), [
                'fields' => 'source',
                'access_token' => $page['token'],
            ]));
            $src = (string) ($info['source'] ?? '');
        }

        if (! str_starts_with($src, 'https://')) {
            return false;
        }

        $dir = "ai-marketing-videos/link-analysis/{$row->user_id}";
        Storage::disk('local')->makeDirectory($dir);
        $path = "{$dir}/".$row->id.'-'.Str::random(12).'.mp4';
        $this->streamTo($src, Storage::disk('local')->path($path), self::VIDEO_MAX_BYTES);
        $row->forceFill(['video_path' => $path, 'video_mime' => 'video/mp4'])->save();

        return true;
    }

    private function streamTo(string $url, string $fullPath, int $cap): void
    {
        $res = Http::timeout(120)->withOptions(['stream' => true])->get($url);
        if ($res->failed()) {
            throw new RuntimeException('File video tidak bisa diambil.');
        }
        $body = $res->toPsrResponse()->getBody();
        $out = fopen($fullPath, 'wb');
        if ($out === false) {
            throw new RuntimeException('Gagal menyimpan video di server.');
        }
        $written = 0;
        try {
            while (! $body->eof()) {
                $chunk = $body->read(1024 * 1024);
                $written += strlen($chunk);
                if ($written > $cap) {
                    throw new RuntimeException('Video lebih dari 200 MB.');
                }
                fwrite($out, $chunk);
            }
        } finally {
            fclose($out);
            if ($written === 0 || $written > $cap) {
                @unlink($fullPath);
            }
        }
        if ($written === 0) {
            throw new RuntimeException('File video kosong.');
        }
    }

    /** @return array<string, mixed>|null */
    private function inlineImage(string $url): ?array
    {
        if (! str_starts_with($url, 'https://') || ! $this->publicHost($url)) {
            return null;
        }
        try {
            $res = Http::timeout(15)->withoutRedirecting()->get($url);
        } catch (Throwable) {
            return null;
        }
        $mime = strtolower(trim(explode(';', (string) $res->header('Content-Type'))[0]));
        $body = $res->body();
        if (! $res->successful() || ! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || $body === '' || strlen($body) > self::IMAGE_MAX_BYTES) {
            return null;
        }

        return ['inlineData' => ['mimeType' => $mime, 'data' => base64_encode($body)]];
    }

    private function publicHost(string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($host === '' || app()->runningUnitTests()) {
            return $host !== '';
        }
        $ip = gethostbyname($host);

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** Cocokkan link dengan konten Junso yang sudah tersinkron. */
    /** Konten Junso tersinkron yang cocok dengan sebuah link, tanpa memanggil jaringan. */
    public function syncedPostFor(string $url): ?ContentPost
    {
        $found = $this->links->detect($url);

        return $found === null ? null : $this->matchPost($found['platform'], $found['id'] ?? null, $found['canonical'], $url);
    }

    private function matchPost(string $platform, ?string $id, string $canonical, string $url): ?ContentPost
    {
        $q = fn () => ContentPost::query()->where('platform', $platform)->latest('posted_at');

        if ($id !== null) {
            $externalIds = $platform === 'facebook' ? [$id, 'fbvid_'.$id] : [$id];
            $hit = $q()->whereIn('external_id', $externalIds)->first();
            if ($hit !== null) {
                return $hit;
            }
            if (in_array($platform, ['instagram', 'threads', 'tiktok', 'facebook', 'youtube'], true)) {
                $hit = $q()->where('url', 'like', '%'.$this->escapeLike($id).'%')->first();
                if ($hit !== null) {
                    return $hit;
                }
            }
        }

        foreach (array_unique([$canonical, $url]) as $candidate) {
            $hit = $q()->where('url', $candidate)->first();
            if ($hit !== null) {
                return $hit;
            }
        }

        return null;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /** @return array{title: ?string, author: ?string, cover: ?string} */
    private function metaFromPost(ContentPost $post): array
    {
        $handle = preg_match('#/@([^/?]+)#', (string) $post->url, $m) === 1 ? '@'.$m[1] : null;
        $kind = $post->account_type === 'affiliate' ? 'Affiliate' : 'Akun Junso';

        return [
            'title' => $post->title ?: $post->notes,
            'author' => $handle !== null ? "{$kind} {$handle}" : $kind,
            'cover' => $post->cover_url,
        ];
    }

    /**
     * Data konten akun lain: API resmi bila ada, halaman publik bila tidak.
     *
     * @param  array<string, mixed>  $found
     * @return array{meta: array{title: ?string, author: ?string, cover: ?string}, metrics: ?array<string, mixed>, video: ?array{url: string, jar?: mixed, referer?: string}}
     */
    private function external(string $platform, array $found, string $canonical): array
    {
        $meta = ['title' => null, 'author' => null, 'cover' => null];
        $metrics = null;
        $video = null;
        $comments = [];
        $id = $found['id'] ?? null;

        try {
            if ($platform === 'youtube' && $id !== null) {
                $yt = $this->youtube->video($id);
                if ($yt !== null) {
                    $meta = [
                        'title' => trim($yt['title'].($yt['description'] !== '' ? "\n".$yt['description'] : '')),
                        'author' => $yt['channel'],
                        'cover' => $yt['cover'],
                    ];
                    $metrics = ['source' => 'YouTube Data API', 'views' => $yt['views'], 'likes' => $yt['likes'], 'comments' => $yt['comments'], 'duration_seconds' => $yt['duration_seconds']];
                    $comments = $this->youtube->comments($id);
                } else {
                    $meta = $this->oembed($platform, $canonical);
                }
            } elseif ($platform === 'tiktok') {
                $tt = $this->reader->tiktok($canonical);
                if ($tt !== null) {
                    $d = $tt['data'];
                    $meta = ['title' => $d['caption'], 'author' => $d['author'], 'cover' => $d['cover']];
                    $metrics = ['source' => 'Halaman publik TikTok', ...array_intersect_key($d, array_flip(['views', 'likes', 'comments', 'shares', 'saves', 'followers', 'duration_seconds', 'music', 'hashtags', 'posted_at']))];
                    if ($d['video_url'] !== null) {
                        $video = ['url' => $d['video_url'], 'jar' => $tt['jar'], 'referer' => $canonical];
                    }
                    if ($id !== null) {
                        $comments = $this->reader->tiktokComments($id, $canonical, $tt['jar']);
                    }
                } else {
                    $meta = $this->oembed($platform, $canonical);
                }
            } elseif ($platform === 'instagram') {
                $og = $this->reader->openGraph($canonical, 'instagram');
                $user = (string) ($found['user'] ?? ltrim((string) ($og['author'] ?? ''), '@'));
                $bd = $user !== '' ? $this->igDiscovery($user, $id) : null;
                if ($bd !== null) {
                    $meta = ['title' => $bd['caption'] ?? $og['caption'] ?? null, 'author' => '@'.$user, 'cover' => $bd['thumbnail_url'] ?? $og['image'] ?? null];
                    $metrics = ['source' => 'Instagram Business Discovery', 'views' => $bd['view_count'] ?? null, 'likes' => $bd['like_count'] ?? null, 'comments' => $bd['comments_count'] ?? null, 'followers' => $bd['followers'] ?? null, 'posted_at' => $bd['timestamp'] ?? null];
                    if (($bd['media_type'] ?? '') === 'VIDEO' && is_string($bd['media_url'] ?? null)) {
                        $video = ['url' => $bd['media_url']];
                    }
                } elseif ($og !== null) {
                    $meta = ['title' => $og['caption'], 'author' => $og['author'], 'cover' => $og['image']];
                    $metrics = ['source' => 'Halaman publik Instagram', 'likes' => $og['likes'], 'comments' => $og['comments']];
                }
                if ($video === null && is_string($og['video'] ?? null)) {
                    $video = ['url' => $og['video'], 'referer' => $canonical];
                }
            } else {
                $og = $this->reader->openGraph($canonical, $platform);
                if ($og !== null) {
                    $meta = ['title' => $og['caption'] ?? $og['title'], 'author' => $og['author'] ?? $og['title'], 'cover' => $og['image']];
                    $metrics = ['source' => 'Halaman publik '.LinkInspector::label($platform), 'likes' => $og['likes'], 'comments' => $og['comments']];
                    if (is_string($og['video'])) {
                        $video = ['url' => $og['video'], 'referer' => $canonical];
                    }
                }
            }
        } catch (Throwable) {
            // Halaman atau API menolak: analisis lanjut dengan data yang sudah ada.
        }

        if ($metrics !== null) {
            $metrics = array_filter($metrics, fn ($v): bool => $v !== null && $v !== '' && $v !== []);
        }
        if ($comments !== []) {
            $metrics = [...($metrics ?? []), 'comment_texts' => array_slice($comments, 0, 40)];
        }

        return ['meta' => $meta, 'metrics' => $metrics ?: null, 'video' => $video];
    }

    /**
     * Instagram Business Discovery lewat koneksi Instagram Junso: data resmi akun bisnis atau kreator lain.
     *
     * @return array<string, mixed>|null
     */
    private function igDiscovery(string $username, ?string $shortcode): ?array
    {
        $page = $this->meta->page();
        if ($page === null || ($page['ig_id'] ?? null) === null || $shortcode === null || preg_match('/^[A-Za-z0-9._]{1,30}$/', $username) !== 1) {
            return null;
        }
        $media = 'caption,media_type,media_url,permalink,thumbnail_url,like_count,comments_count,timestamp';
        $json = null;
        foreach ([$media.',view_count', $media] as $fields) {
            try {
                $json = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl((string) $page['ig_id']), [
                    'fields' => "business_discovery.username({$username}){username,followers_count,media.limit(60){{$fields}}}",
                    'access_token' => $page['token'],
                ]));
                break;
            } catch (Throwable) {
                $json = null;
            }
        }
        $bd = is_array($json['business_discovery'] ?? null) ? $json['business_discovery'] : null;
        if ($bd === null) {
            return null;
        }
        foreach ((array) ($bd['media']['data'] ?? []) as $item) {
            if (is_array($item) && str_contains((string) ($item['permalink'] ?? ''), '/'.$shortcode)) {
                return [...$item, 'followers' => isset($bd['followers_count']) ? (int) $bd['followers_count'] : null];
            }
        }

        return null;
    }

    /** @return array{title: ?string, author: ?string, cover: ?string}|null */
    private function freshTikTok(string $videoId): ?array
    {
        try {
            $video = app(TikTokContentService::class)->freshVideo($videoId);
        } catch (Throwable) {
            return null;
        }
        if ($video === null || $video['cover'] === null) {
            return null;
        }

        return ['title' => $video['caption'], 'author' => null, 'cover' => $video['cover']];
    }

    /**
     * Data publik resmi dari oEmbed. Hanya TikTok dan YouTube yang menyediakannya tanpa token.
     *
     * @return array{title: ?string, author: ?string, cover: ?string}
     */
    private function oembed(string $platform, string $canonical): array
    {
        $endpoint = match ($platform) {
            'tiktok' => 'https://www.tiktok.com/oembed',
            'youtube' => 'https://www.youtube.com/oembed',
            default => null,
        };
        $empty = ['title' => null, 'author' => null, 'cover' => null];
        if ($endpoint === null) {
            return $empty;
        }
        try {
            $res = Http::timeout(10)->acceptJson()->get($endpoint, ['url' => $canonical, 'format' => 'json']);
        } catch (Throwable) {
            return $empty;
        }
        if (! $res->successful() || ! is_array($res->json())) {
            return $empty;
        }

        return [
            'title' => is_string($res->json('title')) ? $res->json('title') : null,
            'author' => is_string($res->json('author_name')) ? $res->json('author_name') : null,
            'cover' => is_string($res->json('thumbnail_url')) ? $res->json('thumbnail_url') : null,
        ];
    }

    /**
     * Angka konten dibandingkan rata-rata akun di platform yang sama selama 90 hari.
     *
     * @return array<string, mixed>
     */
    public function metrics(ContentPost $post): array
    {
        $since = now()->subDays(90);
        $avg = ContentPost::query()
            ->where('platform', $post->platform)
            ->when($post->account_type, fn ($q) => $q->where('account_type', $post->account_type))
            ->where('posted_at', '>=', $since)
            ->selectRaw('AVG(views) as views, AVG(likes) as likes, AVG(comments) as comments, AVG(shares) as shares, COUNT(*) as total')
            ->first();

        $ratio = function (string $key) use ($post, $avg): ?float {
            $base = (float) ($avg?->{$key} ?? 0);

            return $base > 0 ? round(((float) ($post->{$key} ?? 0)) / $base, 2) : null;
        };

        return [
            'account_type' => $post->account_type === 'affiliate' ? 'affiliate' : 'official',
            'posted_at' => $post->posted_at?->toIso8601String(),
            'duration_seconds' => $post->duration_seconds !== null ? (int) $post->duration_seconds : null,
            'views' => (int) ($post->views ?? 0),
            'likes' => (int) ($post->likes ?? 0),
            'comments' => (int) ($post->comments ?? 0),
            'shares' => (int) ($post->shares ?? 0),
            'avg_watch_seconds' => (float) $post->avg_watch_seconds > 0 ? (float) $post->avg_watch_seconds : null,
            'product_clicks' => $post->product_clicks !== null ? (int) $post->product_clicks : null,
            'ctr_pct' => $post->ctr_pct !== null ? (float) $post->ctr_pct : null,
            'orders_count' => $post->orders_count !== null ? (int) $post->orders_count : null,
            'gmv' => $post->gmv !== null ? (float) $post->gmv : null,
            'compare' => [
                'sample' => (int) ($avg?->total ?? 0),
                'avg_views' => (int) round((float) ($avg?->views ?? 0)),
                'views_x' => $ratio('views'),
                'likes_x' => $ratio('likes'),
                'comments_x' => $ratio('comments'),
                'shares_x' => $ratio('shares'),
            ],
        ];
    }

    /**
     * Konten Junso terbaik dan terlemah minggu ini menurut views. Bila minggu ini terlalu sedikit, pakai 30 hari.
     *
     * @return array{days: int, best: list<ContentPost>, worst: list<ContentPost>}
     */
    public function weekly(): array
    {
        foreach ([7, 30] as $days) {
            $posts = ContentPost::query()
                ->whereNotIn('platform', self::AD_PLATFORMS)
                ->whereNotNull('url')
                ->where('posted_at', '>=', now()->subDays($days))
                ->orderByDesc('views')
                ->limit(200)
                ->get();
            if ($posts->count() >= 4 || $days === 30) {
                break;
            }
        }

        $best = $posts->take(3)->values();
        $worst = $posts
            ->reject(fn (ContentPost $p): bool => $best->contains('id', $p->id))
            ->filter(fn (ContentPost $p): bool => $p->posted_at !== null && $p->posted_at->lte(now()->subDays(2)))
            ->sortBy('views')
            ->take(3)
            ->values();

        return ['days' => $days, 'best' => $best->all(), 'worst' => $worst->all()];
    }

    /** @param  array{token: string, name: string}  $recording */
    private function claimRecording(User $user, array $recording): array
    {
        $token = (string) $recording['token'];
        if (preg_match('/^[A-Za-z0-9._-]{10,80}$/', $token) !== 1) {
            throw new RuntimeException('Rekaman tidak valid. Unggah ulang.');
        }
        $staging = "ai-marketing-videos/staging/{$user->id}/{$token}";
        if (! Storage::disk('local')->exists($staging)) {
            throw new RuntimeException('Rekaman tidak ditemukan. Unggah ulang.');
        }
        $dir = "ai-marketing-videos/link-analysis/{$user->id}";
        Storage::disk('local')->makeDirectory($dir);
        $dest = "{$dir}/".Str::random(24).'-'.$token;
        Storage::disk('local')->move($staging, $dest);
        $detected = strtolower((string) (@mime_content_type(Storage::disk('local')->path($dest)) ?: ''));

        return [
            'video_path' => $dest,
            'video_mime' => str_starts_with($detected, 'video/') ? mb_substr($detected, 0, 80) : 'video/mp4',
        ];
    }

    private function deleteVideo(ContentLinkAnalysis $row): void
    {
        if ($row->video_path && Storage::disk('local')->exists($row->video_path)) {
            Storage::disk('local')->delete($row->video_path);
        }
        if ($row->exists && $row->video_path) {
            $row->forceFill(['video_path' => null])->save();
        }
    }

    private function needsRecordingReason(string $platform): string
    {
        return 'Halaman '.LinkInspector::label($platform).' ini tidak bisa dibaca dari server, misalnya karena butuh login atau sedang dibatasi. Unggah rekaman layar video ini supaya AI bisa menontonnya.';
    }

    /** @param  array<string, mixed>  $brand */
    private function system(array $brand): string
    {
        $lines = [
            'Kamu analis konten video pendek untuk brand '.$brand['nama_brand'].' di Indonesia.',
            'Tugasmu membedah satu konten: kenapa berhasil atau kurang berhasil, lalu memberi saran yang bisa langsung dipraktikkan tim.',
            'Tulis dalam bahasa Indonesia yang santai, jelas, dan singkat.',
            'Jujur pada apa yang benar-benar kamu lihat. Bila kamu hanya melihat sampul atau teks, katakan begitu dan jangan mengarang isi video, detik, ucapan, atau musik.',
            'Jangan mengarang angka. Pakai hanya angka yang diberikan.',
            'Saran dan ide versi baru dilarang memakai klaim obat, menyembuhkan, permanen, 100 persen, dijamin, tanpa efek samping, atau hasil instan.',
        ];
        if ($brand['tone'] !== '') {
            $lines[] = 'Nada brand: '.$brand['tone'].'.';
        }
        if ($brand['target_audiens'] !== '') {
            $lines[] = 'Target audiens: '.$brand['target_audiens'].'.';
        }
        if ($brand['kata_terlarang'] !== []) {
            $lines[] = 'Kata yang dilarang brand: '.implode(', ', $brand['kata_terlarang']).'.';
        }

        return implode("\n", $lines);
    }

    private function prompt(ContentLinkAnalysis $row, string $mode): string
    {
        $seen = match ($mode) {
            ContentLinkAnalysis::MODE_VIDEO => 'Kamu menonton video penuh yang dilampirkan.',
            ContentLinkAnalysis::MODE_COVER => 'Kamu hanya melihat gambar sampul dan caption. Kamu tidak menonton videonya.',
            default => 'Kamu hanya membaca caption dan angka. Kamu tidak melihat video atau sampulnya.',
        };

        $lines = [
            $seen,
            'Platform: '.LinkInspector::label((string) $row->platform).'.',
            'Pemilik: '.$this->ownerText($row).'.',
            'Link: '.($row->canonical_url ?: $row->url),
        ];
        if ($row->author) {
            $lines[] = 'Akun: '.$row->author;
        }
        if ($row->title) {
            $lines[] = 'Caption atau judul: '.Str::limit((string) $row->title, 1500);
        }

        $m = (array) ($row->metrics ?? []);
        if ($m !== []) {
            $c = (array) ($m['compare'] ?? []);
            $lines[] = 'Angka konten ini: '.json_encode(array_filter([
                'views' => $m['views'] ?? null,
                'likes' => $m['likes'] ?? null,
                'komentar' => $m['comments'] ?? null,
                'share' => $m['shares'] ?? null,
                'rata_rata_detik_ditonton' => $m['avg_watch_seconds'] ?? null,
                'durasi_detik' => $m['duration_seconds'] ?? null,
                'klik_produk' => $m['product_clicks'] ?? null,
                'ctr_persen' => $m['ctr_pct'] ?? null,
                'pesanan' => $m['orders_count'] ?? null,
                'simpan' => $m['saves'] ?? null,
                'pengikut_akun' => $m['followers'] ?? null,
                'musik' => $m['music'] ?? null,
                'hashtag' => $m['hashtags'] ?? null,
                'tanggal_unggah' => $m['posted_at'] ?? null,
                'sumber_angka' => $m['source'] ?? null,
            ], fn ($v): bool => $v !== null), JSON_UNESCAPED_UNICODE);
            $views = (int) ($m['views'] ?? 0);
            if ($views > 0) {
                $eng = ((int) ($m['likes'] ?? 0) + (int) ($m['comments'] ?? 0) + (int) ($m['shares'] ?? 0)) / $views * 100;
                $lines[] = 'Tingkat interaksi: '.round($eng, 2).' persen dari views.';
            }
            if (($c['sample'] ?? 0) > 1) {
                $lines[] = 'Dibanding rata-rata '.$c['sample'].' konten akun ini di platform yang sama selama 90 hari: '.json_encode([
                    'rata_rata_views' => $c['avg_views'] ?? null,
                    'kali_views' => $c['views_x'] ?? null,
                    'kali_likes' => $c['likes_x'] ?? null,
                    'kali_komentar' => $c['comments_x'] ?? null,
                    'kali_share' => $c['shares_x'] ?? null,
                ], JSON_UNESCAPED_UNICODE).'. Angka 1 berarti sama dengan rata-rata.';
            }
        } else {
            $lines[] = 'Tidak ada angka performa. Nilai dari isi saja dan jangan menebak angka.';
        }

        $texts = array_values(array_filter((array) ($m['comment_texts'] ?? []), 'is_string'));
        $lines[] = $texts !== []
            ? 'Komentar penonton tanpa nama, '.count($texts).' komentar teratas: '.json_encode($texts, JSON_UNESCAPED_UNICODE)
            : 'Tidak ada isi komentar yang terbaca. Bagian komentar isi dengan: Tidak ada komentar yang terbaca.';

        $bench = $this->benchmark($row);
        if ($bench !== []) {
            $lines[] = 'Konten dengan views tertinggi di akun yang sama selama 90 hari, sebagai pembanding: '.json_encode($bench, JSON_UNESCAPED_UNICODE);
        }
        $products = $this->productContext();
        if ($products !== []) {
            $lines[] = 'Produk Junso yang dijual, beserta klaim resmi dan klaim terlarang bila ada: '.json_encode($products, JSON_UNESCAPED_UNICODE);
            $lines[] = 'Isi produk dengan nama produk Junso yang tampil atau disebut. Ide versi baru hanya boleh memakai klaim resmi produk itu.';
        }

        $lines = [...$lines, ...$this->planLines($row)];

        $lines[] = 'Isi semua bagian. Bagian yang tidak bisa kamu lihat tulis: Tidak terlihat dari bahan yang ada.';
        $lines[] = 'alasan_performa wajib menyebut angka yang diberikan dan membandingkannya dengan rata-rata atau konten pembanding bila ada.';
        $lines[] = 'saran berisi tepat 3 saran singkat. skor 0 sampai 100 untuk kekuatan konten secara umum.';
        $lines[] = 'ide_versi_baru adalah ide video baru untuk '.$this->config->brand()['nama_brand'].' yang meniru kekuatan konten ini tanpa menjiplak.';

        return implode("\n", $lines);
    }

    private function ownerText(ContentLinkAnalysis $row): string
    {
        if ($row->ownership !== ContentLinkAnalysis::OWN) {
            return $row->content_planner_item_id !== null
                ? 'konten Junso dari Jadwal Konten NOT, angka resminya belum tersinkron ke CRM'
                : 'konten akun lain atau kompetitor';
        }

        return (($row->metrics ?? [])['account_type'] ?? 'official') === 'affiliate'
            ? 'video affiliate yang menjual produk Junso'
            : 'konten akun resmi Junso';
    }

    /**
     * Tiga konten dengan views tertinggi di akun dan platform yang sama, untuk pembanding.
     *
     * @return list<array{caption: string, views: int, likes: int, komentar: int, share: int}>
     */
    /**
     * Rencana dari Jadwal Konten NOT dan jam tayang terbaik akun Junso, untuk analisis dari Jadwal Konten.
     *
     * @return list<string>
     */
    private function planLines(ContentLinkAnalysis $row): array
    {
        $item = $row->content_planner_item_id ? ContentPlannerItem::query()->find($row->content_planner_item_id) : null;
        if ($item === null) {
            return [];
        }
        $plan = array_filter([
            'judul' => $item->title,
            'hook_rencana' => $item->hook,
            'pesan_utama' => $item->key_message,
            'cta_rencana' => $item->cta,
            'produk' => array_values((array) $item->products) ?: null,
            'pilar' => array_values((array) $item->content_pillars) ?: null,
            'jenis' => $item->content_type,
            'tanggal_tayang_rencana' => $item->post_date?->toDateString(),
            'jam_tayang_rencana' => $item->post_time,
            'kreator' => $item->creator_name,
        ], fn ($v): bool => $v !== null && $v !== '');
        $lines = [
            'Ini konten Junso dari Jadwal Konten NOT. Rencananya: '.json_encode(array_map(fn ($v) => is_string($v) ? Str::limit($v, 600) : $v, $plan), JSON_UNESCAPED_UNICODE),
            'rencana_vs_hasil: nilai 0 sampai 100 seberapa sesuai konten yang tayang dengan rencana, sesuai berisi bagian rencana yang terlaksana, beda berisi bagian yang tidak sesuai atau hilang, catatan berisi kesimpulan singkat apakah rencana ini layak diulang.',
        ];
        $hours = $this->bestHours((string) $row->platform);
        $lines[] = $hours !== []
            ? 'Jam tayang dengan rata-rata views tertinggi di akun Junso platform ini selama 90 hari, jam WIB: '.json_encode($hours, JSON_UNESCAPED_UNICODE).'. saran_jadwal menyarankan hari dan jam tayang berikutnya dari data ini.'
            : 'Belum ada cukup data jam tayang. saran_jadwal tulis: Belum cukup data jam tayang, coba variasikan jam lalu bandingkan.';

        return $lines;
    }

    /**
     * Jam tayang terbaik menurut rata-rata views, minimal 2 konten per jam.
     *
     * @return list<array{jam: string, rata_rata_views: int, jumlah_konten: int}>
     */
    private function bestHours(string $platform): array
    {
        $groups = [];
        ContentPost::query()->where('platform', $platform)->where('posted_at', '>=', now()->subDays(90))
            ->whereNotNull('posted_at')->get(['posted_at', 'views'])
            ->each(function (ContentPost $p) use (&$groups): void {
                $groups[$p->posted_at->copy()->setTimezone('Asia/Jakarta')->format('H')][] = (int) $p->views;
            });
        $rows = [];
        foreach ($groups as $hour => $views) {
            if (count($views) >= 2) {
                $rows[] = ['jam' => $hour.'.00', 'rata_rata_views' => (int) round(array_sum($views) / count($views)), 'jumlah_konten' => count($views)];
            }
        }
        usort($rows, fn (array $a, array $b): int => $b['rata_rata_views'] <=> $a['rata_rata_views']);

        return array_slice($rows, 0, 3);
    }

    private function benchmark(ContentLinkAnalysis $row): array
    {
        if ($row->ownership !== ContentLinkAnalysis::OWN) {
            return [];
        }
        $type = ($row->metrics ?? [])['account_type'] ?? null;

        return ContentPost::query()
            ->where('platform', $row->platform)
            ->when($type, fn ($q) => $q->where('account_type', $type))
            ->when($row->content_post_id, fn ($q) => $q->where('id', '!=', $row->content_post_id))
            ->where('posted_at', '>=', now()->subDays(90))
            ->orderByDesc('views')
            ->limit(3)
            ->get()
            ->map(fn (ContentPost $p): array => [
                'caption' => Str::limit((string) ($p->title ?: 'Tanpa caption'), 140),
                'views' => (int) $p->views,
                'likes' => (int) $p->likes,
                'komentar' => (int) $p->comments,
                'share' => (int) $p->shares,
            ])
            ->all();
    }

    /** @var list<array<string, mixed>>|null */
    private ?array $products = null;

    /**
     * Produk aktif yang dijual beserta klaim resmi dari Profil Brand, supaya AI mengenali produk di video.
     *
     * @return list<array<string, mixed>>
     */
    private function productContext(): array
    {
        if ($this->products !== null) {
            return $this->products;
        }
        $facts = AiProductFact::query()->get()->keyBy('master_sku_id');

        return $this->products = MasterSku::query()
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->orderBy('name')
            ->limit(30)
            ->get(['id', 'name', 'product_name'])
            ->map(function (MasterSku $sku) use ($facts): array {
                $fact = $facts->get($sku->id);

                return array_filter([
                    'nama' => (string) ($sku->product_name ?: $sku->name),
                    'klaim_resmi' => array_values(array_slice((array) ($fact?->official_claims ?? []), 0, 6)),
                    'klaim_terlarang' => array_values(array_slice((array) ($fact?->forbidden_claims ?? []), 0, 6)),
                ], fn ($v): bool => $v !== [] && $v !== '');
            })
            ->all();
    }

    /**
     * Kata terlarang brand ditambah klaim terlarang semua produk.
     *
     * @param  array<string, mixed>  $brand
     * @return list<string>
     */
    private function forbiddenWords(array $brand): array
    {
        $words = (array) $brand['kata_terlarang'];
        foreach (AiProductFact::query()->pluck('forbidden_claims') as $list) {
            foreach ((array) $list as $w) {
                if (is_string($w) && trim($w) !== '') {
                    $words[] = trim($w);
                }
            }
        }

        return array_values(array_unique($words));
    }

    /** @return array<string, mixed> */
    private function schema(bool $plan = false): array
    {
        $str = ['type' => 'STRING'];
        $list = ['type' => 'ARRAY', 'items' => $str];
        $object = fn (array $props): array => [
            'type' => 'OBJECT',
            'properties' => $props,
            'required' => array_keys($props),
            'propertyOrdering' => array_keys($props),
        ];

        return $object([
            'ringkasan' => $str,
            'hook' => $str,
            'alur' => $str,
            'teks_layar' => $str,
            'audio' => $str,
            'cta' => $str,
            'produk' => $list,
            'alasan_performa' => $str,
            'kelebihan' => $list,
            'kekurangan' => $list,
            'saran' => $list,
            'ide_versi_baru' => $object(['judul' => $str, 'hook' => $str, 'alur' => $str]),
            'komentar' => $object([
                'sentimen' => $str,
                'pertanyaan' => $list,
                'keberatan' => $list,
                'minat_beli' => $str,
                'kata_populer' => $list,
            ]),
            'skor' => ['type' => 'INTEGER'],
            ...($plan ? [
                'rencana_vs_hasil' => $object(['nilai' => ['type' => 'INTEGER'], 'sesuai' => $list, 'beda' => $list, 'catatan' => $str]),
                'saran_jadwal' => $str,
            ] : []),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{ringkasan: string, hook: string, alur: string, teks_layar: string, audio: string, cta: string, produk: list<string>, alasan_performa: string, kelebihan: list<string>, kekurangan: list<string>, saran: list<string>, ide_versi_baru: array{judul: string, hook: string, alur: string}, komentar: array{sentimen: string, pertanyaan: list<string>, keberatan: list<string>, minat_beli: string, kata_populer: list<string>}, skor: int}
     */
    private function clean(array $data, bool $plan = false): array
    {
        $s = fn ($v, int $max = 1200): string => mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
        $l = fn ($v, int $n = 6): array => array_values(array_slice(array_filter(array_map(fn ($x) => $s($x, 300), is_array($v) ? $v : []), fn (string $x): bool => $x !== ''), 0, $n));
        $idea = is_array($data['ide_versi_baru'] ?? null) ? $data['ide_versi_baru'] : [];
        $talk = is_array($data['komentar'] ?? null) ? $data['komentar'] : [];

        return [
            'ringkasan' => $s($data['ringkasan'] ?? ''),
            'hook' => $s($data['hook'] ?? ''),
            'alur' => $s($data['alur'] ?? ''),
            'teks_layar' => $s($data['teks_layar'] ?? ''),
            'audio' => $s($data['audio'] ?? ''),
            'cta' => $s($data['cta'] ?? ''),
            'produk' => $l($data['produk'] ?? []),
            'alasan_performa' => $s($data['alasan_performa'] ?? ''),
            'kelebihan' => $l($data['kelebihan'] ?? []),
            'kekurangan' => $l($data['kekurangan'] ?? []),
            'saran' => $l($data['saran'] ?? [], 3),
            'ide_versi_baru' => [
                'judul' => $s($idea['judul'] ?? '', 200),
                'hook' => $s($idea['hook'] ?? '', 400),
                'alur' => $s($idea['alur'] ?? '', 1200),
            ],
            'komentar' => [
                'sentimen' => $s($talk['sentimen'] ?? '', 600),
                'pertanyaan' => $l($talk['pertanyaan'] ?? []),
                'keberatan' => $l($talk['keberatan'] ?? []),
                'minat_beli' => $s($talk['minat_beli'] ?? '', 600),
                'kata_populer' => $l($talk['kata_populer'] ?? [], 10),
            ],
            'skor' => max(0, min(100, (int) ($data['skor'] ?? 0))),
            ...($plan ? $this->cleanPlan($data, $s, $l) : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{rencana_vs_hasil: array{nilai: int, sesuai: list<string>, beda: list<string>, catatan: string}, saran_jadwal: string}
     */
    private function cleanPlan(array $data, \Closure $s, \Closure $l): array
    {
        $cmp = is_array($data['rencana_vs_hasil'] ?? null) ? $data['rencana_vs_hasil'] : [];

        return [
            'rencana_vs_hasil' => [
                'nilai' => max(0, min(100, (int) ($cmp['nilai'] ?? 0))),
                'sesuai' => $l($cmp['sesuai'] ?? []),
                'beda' => $l($cmp['beda'] ?? []),
                'catatan' => $s($cmp['catatan'] ?? '', 600),
            ],
            'saran_jadwal' => $s($data['saran_jadwal'] ?? '', 400),
        ];
    }
}
