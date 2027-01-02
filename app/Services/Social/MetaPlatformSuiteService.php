<?php

namespace App\Services\Social;

use App\Enums\ChannelCode;
use App\Enums\RfmSegment;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\ContentPost;
use App\Models\CrmCustomer;
use App\Models\OmnichannelOrder;
use App\Models\SocialInsight;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\AiInsightService;
use App\Services\Assistant\JunsoMarketingBrain;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pusat kendali lengkap ekosistem Meta (Paket A + Paket B):
 * 1. Ringkasan Beranda (Owner, Karyawan, Admin) dengan isolasi finansial ketat
 * 2. Sinkron seluruh Feed Organik & Analitik Akun (Instagram, Facebook Page, Threads) + Diagnosis AI
 * 3. Manajemen Komentar IG dan FB (baca, balas, sembunyikan spam, Bantu Tulis AI)
 * 4. Inbox DM Instagram dan Facebook Messenger (percakapan, baca/balas pesan, AI reply, simpan ke CRM)
 * 5. Dashboard Meta Ads (Marketing API: Spend, ROAS, CPA, CTR, Kampanye, Pause/Aktifkan, Diagnosis AI)
 */
class MetaPlatformSuiteService
{
    public function __construct(
        private readonly MetaConnectionService $meta,
        private readonly ThreadsConnectionService $threads,
        private readonly MetaConversionsService $capi,
        private readonly AiInsightService $ai,
        private readonly ActivityService $activity,
    ) {}

    /**
     * Data ringkas kartu Pusat Meta untuk ketiga Beranda Dashboard (Owner, Karyawan, Admin).
     * Nol panggilan HTTP lambat saat membuka Beranda — seluruh angka dari DB dan cache ringan.
     *
     * @return array<string, mixed>
     */
    public function dashboardWidget(bool $canViewFinancials): array
    {
        $metaStatus = $this->meta->status();
        $threadsStatus = $this->threads->status();
        $capiStatus = $this->capi->status();

        $postsCount = 0;
        $viewsTotal = 0;
        $likesTotal = 0;
        $commentsTotal = 0;
        $recentPosts = [];

        if (Schema::hasTable('content_posts')) {
            $metaPosts = ContentPost::query()
                ->whereIn('platform', ['instagram', 'facebook', 'threads'])
                ->latest('posted_at')
                ->latest('id')
                ->limit(100)
                ->get(['id', 'platform', 'title', 'url', 'views', 'likes', 'comments', 'shares', 'posted_at']);

            $postsCount = $metaPosts->count();
            $viewsTotal = (int) $metaPosts->sum('views');
            $likesTotal = (int) $metaPosts->sum('likes');
            $commentsTotal = (int) $metaPosts->sum('comments');

            $recentPosts = $metaPosts->take(4)->map(static fn (ContentPost $p): array => [
                'id' => $p->id,
                'platform' => (string) $p->platform,
                'title' => Str::limit((string) ($p->title ?: 'Postingan '.ucfirst((string) $p->platform)), 70),
                'url' => $p->url,
                'views' => (int) $p->views,
                'likes' => (int) $p->likes,
                'comments' => (int) $p->comments,
                'posted_at' => $p->posted_at?->toIso8601String(),
            ])->values()->all();
        }

        if (Schema::hasTable('social_insights') && $viewsTotal === 0) {
            $insights = SocialInsight::query()
                ->whereIn('platform', ['instagram', 'facebook', 'threads'])
                ->get(['views', 'reach', 'likes', 'comments']);
            $viewsTotal = (int) $insights->sum(fn ($i) => max((int) ($i->views ?? 0), (int) ($i->reach ?? 0)));
            $likesTotal = max($likesTotal, (int) $insights->sum('likes'));
            $commentsTotal = max($commentsTotal, (int) $insights->sum('comments'));
        }

        $cachedAds = Cache::get('junso.meta.ads_summary.30d');
        $adsSpend = is_array($cachedAds) && $canViewFinancials ? ($cachedAds['spend'] ?? null) : null;
        $adsRoas = is_array($cachedAds) && $canViewFinancials ? ($cachedAds['roas'] ?? null) : null;
        $adsClicks = is_array($cachedAds) ? (int) ($cachedAds['clicks'] ?? 0) : 0;

        $grantedScopes = (array) ($metaStatus['granted_scopes'] ?? []);
        $anyConnected = (bool) $metaStatus['connected'] || (bool) $threadsStatus['connected'] || (bool) $capiStatus['enabled'];

        return [
            'connected' => $anyConnected,
            'meta_connected' => (bool) $metaStatus['connected'],
            'meta_configured' => (bool) $metaStatus['configured'],
            'page_name' => $metaStatus['page_name'] ?? null,
            'ig_username' => $metaStatus['ig_username'] ?? null,
            'threads_connected' => (bool) $threadsStatus['connected'],
            'threads_username' => $threadsStatus['username'] ?? null,
            'ads_ready' => (bool) ($metaStatus['ads_ready'] ?? false),
            'ad_account_id' => $metaStatus['ad_account_id'] ?? null,
            'capi_enabled' => (bool) $capiStatus['enabled'],
            'capi_sent_30d' => (int) $capiStatus['sent_30d'],
            'can_view_financials' => $canViewFinancials,
            'scopes' => [
                'publish' => in_array('instagram_content_publish', $grantedScopes, true) || in_array('pages_manage_posts', $grantedScopes, true),
                'insights' => in_array('instagram_manage_insights', $grantedScopes, true) || in_array('read_insights', $grantedScopes, true),
                'comments' => in_array('instagram_manage_comments', $grantedScopes, true) || in_array('pages_manage_engagement', $grantedScopes, true),
                'messages' => in_array('instagram_manage_messages', $grantedScopes, true) || in_array('pages_messaging', $grantedScopes, true),
                'ads' => in_array('ads_read', $grantedScopes, true),
            ],
            'kpis' => [
                'posts_count' => $postsCount,
                'views_total' => $viewsTotal,
                'likes_total' => $likesTotal,
                'comments_total' => $commentsTotal,
                'ads_clicks' => $adsClicks,
                'ads_spend_30d' => $adsSpend,
                'ads_roas_30d' => $adsRoas,
                'capi_events_30d' => (int) $capiStatus['sent_30d'],
            ],
            'recent_posts' => $recentPosts,
        ];
    }

    // =========================================================================
    // 1. SINKRON FEED ORGANIK + ANALITIK AKUN IG/FB/THREADS + DIAGNOSIS AI
    // =========================================================================

    /**
     * Tarik seluruh postingan organik terbaru dari Instagram Business, Facebook Page, dan Threads
     * ke tabel `content_posts` (bukan hanya postingan yang diupload lewat CRM).
     *
     * @return array<string, mixed>
     */
    public function syncOrganicFeeds(?User $actor = null): array
    {
        $page = $this->meta->page();
        $threadsConnected = $this->threads->isConnected();

        if ($page === null && ! $threadsConnected) {
            return [
                'ok' => false,
                'synced' => ['instagram' => 0, 'facebook' => 0, 'threads' => 0],
                'message' => 'Meta (Facebook/Instagram) dan Threads belum tersambung. Lengkapi App ID/Secret lalu sambungkan di Setelan API.',
            ];
        }

        $synced = ['instagram' => 0, 'facebook' => 0, 'threads' => 0];
        $errors = [];

        // 1. Instagram Business Feed & Reels
        if ($page !== null && ! empty($page['ig_id'])) {
            try {
                $res = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($page['ig_id'].'/media'), [
                    'fields' => 'id,caption,media_type,media_product_type,permalink,thumbnail_url,timestamp,like_count,comments_count',
                    'limit' => 25,
                    'access_token' => $page['token'],
                ]));
                foreach ((array) ($res['data'] ?? []) as $item) {
                    if (! is_array($item) || empty($item['id'])) {
                        continue;
                    }
                    $mediaId = (string) $item['id'];
                    $mediaType = strtoupper((string) ($item['media_product_type'] ?? $item['media_type'] ?? ''));
                    $views = 0;
                    $shares = 0;
                    try {
                        $ins = $this->meta->json(Http::timeout(10)->get($this->meta->graphUrl($mediaId.'/insights'), [
                            'metric' => 'views,reach,shares',
                            'access_token' => $page['token'],
                        ]));
                        foreach ((array) ($ins['data'] ?? []) as $m) {
                            $mName = strtolower((string) ($m['name'] ?? ''));
                            $val = (int) ($m['values'][0]['value'] ?? 0);
                            if ($mName === 'shares') {
                                $shares = max($shares, $val);
                            } else {
                                $views = max($views, $val);
                            }
                        }
                    } catch (Throwable) {
                        // Fallback untuk media yang belum mendukung metrik shares.
                        try {
                            $ins = $this->meta->json(Http::timeout(10)->get($this->meta->graphUrl($mediaId.'/insights'), [
                                'metric' => 'views,reach',
                                'access_token' => $page['token'],
                            ]));
                            foreach ((array) ($ins['data'] ?? []) as $m) {
                                $val = (int) ($m['values'][0]['value'] ?? 0);
                                $views = max($views, $val);
                            }
                        } catch (Throwable) {
                            // Biarkan views 0 bila insight belum tersedia.
                        }
                    }

                    $fallbackTitle = match ($mediaType) {
                        'REELS' => 'Reels Instagram JUNSO',
                        'VIDEO' => 'Video Instagram JUNSO',
                        default => 'Postingan Instagram JUNSO',
                    };
                    $rawCaption = trim((string) ($item['caption'] ?? ''));

                    ContentPost::query()->updateOrCreate(
                        ['platform' => 'instagram', 'external_id' => $mediaId],
                        [
                            'source' => 'api',
                            'account_type' => 'official',
                            'title' => Str::limit($rawCaption !== '' ? $rawCaption : $fallbackTitle, 180),
                            'url' => (string) ($item['permalink'] ?? ''),
                            'cover_url' => ! empty($item['thumbnail_url']) ? (string) $item['thumbnail_url'] : null,
                            'views' => $views,
                            'likes' => max(0, (int) ($item['like_count'] ?? 0)),
                            'comments' => max(0, (int) ($item['comments_count'] ?? 0)),
                            'shares' => $shares,
                            'posted_at' => ! empty($item['timestamp']) ? Carbon::parse((string) $item['timestamp']) : now(),
                        ],
                    );
                    $synced['instagram']++;
                }
            } catch (Throwable $e) {
                $errors[] = 'Instagram: '.$e->getMessage();
            }
        }

        // 2. Facebook Page Posts & Videos/Reels
        if ($page !== null) {
            try {
                $res = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($page['id'].'/posts'), [
                    'fields' => 'id,message,permalink_url,created_time,shares,likes.summary(true).limit(0),comments.summary(true).limit(0)',
                    'limit' => 25,
                    'access_token' => $page['token'],
                ]));
                foreach ((array) ($res['data'] ?? []) as $item) {
                    if (! is_array($item) || empty($item['id'])) {
                        continue;
                    }
                    $postId = (string) $item['id'];
                    $rawMsg = trim((string) ($item['message'] ?? ''));
                    ContentPost::query()->updateOrCreate(
                        ['platform' => 'facebook', 'external_id' => $postId],
                        [
                            'source' => 'api',
                            'account_type' => 'official',
                            'title' => Str::limit($rawMsg !== '' ? $rawMsg : 'Postingan Facebook Page JUNSO', 180),
                            'url' => (string) ($item['permalink_url'] ?? ''),
                            'likes' => max(0, (int) ($item['likes']['summary']['total_count'] ?? 0)),
                            'comments' => max(0, (int) ($item['comments']['summary']['total_count'] ?? 0)),
                            'shares' => max(0, (int) ($item['shares']['count'] ?? 0)),
                            'posted_at' => ! empty($item['created_time']) ? Carbon::parse((string) $item['created_time']) : now(),
                        ],
                    );
                    $synced['facebook']++;
                }
            } catch (Throwable $e) {
                $errors[] = 'Facebook Posts: '.$e->getMessage();
            }

            try {
                $vidRes = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($page['id'].'/videos'), [
                    'fields' => 'id,title,description,permalink_url,created_time,length,views,likes.summary(true).limit(0),comments.summary(true).limit(0)',
                    'limit' => 20,
                    'access_token' => $page['token'],
                ]));
                foreach ((array) ($vidRes['data'] ?? []) as $vid) {
                    if (! is_array($vid) || empty($vid['id'])) {
                        continue;
                    }
                    $vidId = 'fbvid_'.(string) $vid['id'];
                    $rawTitle = trim((string) ($vid['title'] ?? $vid['description'] ?? ''));
                    $rawPerm = trim((string) ($vid['permalink_url'] ?? ''));
                    $fullUrl = $rawPerm !== '' && str_starts_with($rawPerm, '/')
                        ? 'https://www.facebook.com'.$rawPerm
                        : $rawPerm;
                    ContentPost::query()->updateOrCreate(
                        ['platform' => 'facebook', 'external_id' => $vidId],
                        [
                            'source' => 'api',
                            'account_type' => 'official',
                            'title' => Str::limit($rawTitle !== '' ? $rawTitle : 'Video Facebook JUNSO', 180),
                            'url' => $fullUrl,
                            'duration_seconds' => max(0, (int) round((float) ($vid['length'] ?? 0))),
                            'views' => max(0, (int) ($vid['views'] ?? 0)),
                            'likes' => max(0, (int) ($vid['likes']['summary']['total_count'] ?? 0)),
                            'comments' => max(0, (int) ($vid['comments']['summary']['total_count'] ?? 0)),
                            'posted_at' => ! empty($vid['created_time']) ? Carbon::parse((string) $vid['created_time']) : now(),
                        ],
                    );
                    $synced['facebook']++;
                }
            } catch (Throwable) {
                // Endpoint /videos bersifat opsional bila page belum punya izin video terpisah.
            }
        }

        // 3. Threads Posts
        if ($threadsConnected) {
            try {
                $th = $this->threads->account();
                $res = $this->threads->json(Http::timeout(20)->get(ThreadsConnectionService::API.$th['user_id'].'/threads', [
                    'fields' => 'id,text,media_type,permalink,timestamp',
                    'limit' => 25,
                    'access_token' => $th['token'],
                ]));
                foreach ((array) ($res['data'] ?? []) as $item) {
                    if (! is_array($item) || empty($item['id'])) {
                        continue;
                    }
                    $tid = (string) $item['id'];
                    ContentPost::query()->updateOrCreate(
                        ['platform' => 'threads', 'external_id' => $tid],
                        [
                            'source' => 'api',
                            'account_type' => 'official',
                            'title' => Str::limit(trim((string) ($item['text'] ?? 'Postingan Threads')), 180),
                            'url' => (string) ($item['permalink'] ?? ''),
                            'posted_at' => ! empty($item['timestamp']) ? Carbon::parse((string) $item['timestamp']) : now(),
                        ],
                    );
                    $synced['threads']++;
                }
            } catch (Throwable $e) {
                $errors[] = 'Threads: '.$e->getMessage();
            }
        }

        $totalSynced = array_sum($synced);
        $msg = "Sinkron feed Meta selesai: {$synced['instagram']} Instagram, {$synced['facebook']} Facebook, {$synced['threads']} Threads.";
        if ($errors !== []) {
            $msg .= ' Catatan: '.implode(' | ', $errors);
        }

        if (Schema::hasTable('sync_logs')) {
            SyncLog::query()->create([
                'direction' => 'inbound',
                'topic' => 'meta.organic_feeds_sync',
                'external_id' => 'meta',
                'status' => $errors === [] || $totalSynced > 0 ? 'success' : 'failed',
                'message' => mb_substr($msg, 0, 500),
                'payload' => $synced,
                'created_at' => now(),
            ]);
        }

        if ($totalSynced > 0) {
            try {
                app(\App\Services\Not\NotReportService::class)->dailyLiveFeed();
            } catch (Throwable) {
                // Jangan gagalkan sinkron Meta bila pengiriman notifikasi NOT sementara terkendala.
            }
        }

        if ($totalSynced > 0 && $actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'Meta Social',
                message: $msg,
                publicMessage: $msg,
                link: '/settings',
                action: 'meta.feeds.sync',
            );
        }

        return [
            'ok' => $totalSynced > 0 || $errors === [],
            'synced' => $synced,
            'message' => $msg,
        ];
    }

    /**
     * Analitik tingkat akun dan top konten Instagram, Facebook Page, dan Threads.
     *
     * @return array<string, mixed>
     */
    public function accountAnalytics(int $days = 30): array
    {
        $days = max(7, min(30, $days));
        $page = $this->meta->page();
        $igProfile = null;
        $fbProfile = null;
        $igInsights = ['reach' => 0, 'profile_views' => 0, 'accounts_engaged' => 0];
        $notes = [];

        if ($page !== null) {
            try {
                $fbRes = $this->meta->json(Http::timeout(15)->get($this->meta->graphUrl($page['id']), [
                    'fields' => 'id,name,fan_count,followers_count',
                    'access_token' => $page['token'],
                ]));
                $fbProfile = [
                    'id' => (string) ($fbRes['id'] ?? $page['id']),
                    'name' => (string) ($fbRes['name'] ?? $page['name']),
                    'followers' => (int) ($fbRes['followers_count'] ?? $fbRes['fan_count'] ?? 0),
                    'fans' => (int) ($fbRes['fan_count'] ?? 0),
                ];
            } catch (Throwable $e) {
                $notes[] = 'Profil FB: '.$e->getMessage();
            }

            if (! empty($page['ig_id'])) {
                try {
                    $igRes = $this->meta->json(Http::timeout(15)->get($this->meta->graphUrl($page['ig_id']), [
                        'fields' => 'id,username,name,followers_count,follows_count,media_count,profile_picture_url',
                        'access_token' => $page['token'],
                    ]));
                    $igProfile = [
                        'id' => (string) ($igRes['id'] ?? $page['ig_id']),
                        'username' => '@'.ltrim((string) ($igRes['username'] ?? $page['ig_username'] ?? ''), '@'),
                        'followers' => (int) ($igRes['followers_count'] ?? 0),
                        'media_count' => (int) ($igRes['media_count'] ?? 0),
                        'avatar_url' => (string) ($igRes['profile_picture_url'] ?? '') ?: null,
                    ];
                } catch (Throwable $e) {
                    $notes[] = 'Profil IG: '.$e->getMessage();
                }

                try {
                    $ins = $this->meta->json(Http::timeout(15)->get($this->meta->graphUrl($page['ig_id'].'/insights'), [
                        'metric' => 'reach,profile_views,accounts_engaged',
                        'period' => 'day',
                        'metric_type' => 'total_value',
                        'since' => now()->subDays($days)->timestamp,
                        'until' => now()->timestamp,
                        'access_token' => $page['token'],
                    ]));
                    foreach ((array) ($ins['data'] ?? []) as $row) {
                        $name = (string) ($row['name'] ?? '');
                        $totalVal = (int) ($row['total_value']['value'] ?? array_sum(array_column((array) ($row['values'] ?? []), 'value')));
                        if (array_key_exists($name, $igInsights)) {
                            $igInsights[$name] = max(0, $totalVal);
                        }
                    }
                } catch (Throwable $e) {
                    $notes[] = 'Insight IG: '.$e->getMessage();
                }
            }
        }

        $topPosts = [];
        if (Schema::hasTable('content_posts')) {
            $topPosts = ContentPost::query()
                ->whereIn('platform', ['instagram', 'facebook', 'threads'])
                ->where('posted_at', '>=', now()->subDays(max($days, 90)))
                ->orderByDesc('views')
                ->orderByDesc('likes')
                ->limit(15)
                ->get(['id', 'platform', 'title', 'url', 'views', 'likes', 'comments', 'shares', 'posted_at'])
                ->map(static function (ContentPost $p): array {
                    $engagement = (int) $p->likes + (int) $p->comments + (int) $p->shares;
                    $erPct = $p->views > 0 ? round(($engagement / $p->views) * 100, 2) : 0.0;

                    return [
                        'id' => $p->id,
                        'platform' => (string) $p->platform,
                        'title' => (string) ($p->title ?: 'Postingan '.ucfirst((string) $p->platform)),
                        'url' => $p->url,
                        'views' => (int) $p->views,
                        'likes' => (int) $p->likes,
                        'comments' => (int) $p->comments,
                        'shares' => (int) $p->shares,
                        'engagement_rate_pct' => $erPct,
                        'posted_at' => $p->posted_at?->toIso8601String(),
                    ];
                })
                ->all();
        }

        return [
            'ok' => $page !== null || $this->threads->isConnected() || $topPosts !== [],
            'connected' => $page !== null || $this->threads->isConnected(),
            'days' => $days,
            'ig_profile' => $igProfile,
            'fb_profile' => $fbProfile,
            'threads_username' => $this->threads->status()['username'] ?? null,
            'ig_insights' => $igInsights,
            'top_posts' => $topPosts,
            'message' => $notes !== []
                ? implode(' · ', $notes)
                : ($page !== null ? 'Analitik akun dan konten Meta berhasil dimuat.' : 'Sambungkan Meta di Setelan API untuk menarik analitik live.'),
        ];
    }

    /**
     * Diagnosis AI untuk performa konten Instagram, Facebook, dan Threads.
     *
     * @return array<string, mixed>
     */
    public function diagnoseContent(int $days = 30): array
    {
        $analytics = $this->accountAnalytics($days);

        $prompt = implode("\n", [
            JunsoMarketingBrain::platformCore('meta_organic', false),
            '',
            'Analisis metrik akun dan daftar postingan Meta berikut dalam Bahasa Indonesia yang praktis.',
            'Balas JSON murni dengan kunci:',
            '- headline (string 1 kalimat keputusan utama yang tajam)',
            '- strengths (array 2-3 bukti kekuatan)',
            '- bottlenecks (array 2-3 area perbaikan terukur)',
            '- content_ideas (array 3 ide uji konten Reels/Carousel/Threads siap produksi dengan 1 variabel uji yang jelas)',
            '',
            json_encode([
                'periode_hari' => $analytics['days'],
                'instagram' => $analytics['ig_profile'],
                'facebook' => $analytics['fb_profile'],
                'insight_ig' => $analytics['ig_insights'],
                'top_postingan' => array_slice($analytics['top_posts'], 0, 8),
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $aiRes = $this->ai->promptJson($prompt, 'meta.content_diagnosis');
        if (is_array($aiRes) && is_string($aiRes['headline'] ?? null) && trim($aiRes['headline']) !== '') {
            return [
                'ok' => true,
                'provider' => 'gemini',
                'diagnosis' => [
                    'headline' => trim((string) $aiRes['headline']),
                    'strengths' => array_slice(array_values(array_map('strval', (array) ($aiRes['strengths'] ?? []))), 0, 4),
                    'bottlenecks' => array_slice(array_values(array_map('strval', (array) ($aiRes['bottlenecks'] ?? []))), 0, 4),
                    'content_ideas' => array_slice(array_values(array_map('strval', (array) ($aiRes['content_ideas'] ?? []))), 0, 4),
                ],
            ];
        }

        $reach = (int) ($analytics['ig_insights']['reach'] ?? 0);
        $postCount = count($analytics['top_posts']);

        return [
            'ok' => true,
            'provider' => 'local',
            'diagnosis' => [
                'headline' => $postCount > 0
                    ? "Tercatat {$postCount} postingan Meta tersinkron dengan jangkauan akun {$reach} dalam {$analytics['days']} hari."
                    : 'Akun Meta siap disinkronkan untuk memulai analisis jangkauan Reels, Carousel, dan Threads.',
                'strengths' => [
                    'Ekosistem Meta (Instagram, Facebook Page, dan Threads) sudah terhubung terpusat di JUNSO CRM.',
                    'Komentar pertama otomatis bisa mengarahkan penonton Reels langsung ke website junso.id.',
                ],
                'bottlenecks' => [
                    'Pastikan sinkronisasi feed organik rutin agar Reels terpopuler segera terdeteksi untuk dijadikan materi Meta Ads.',
                    'Tingkatkan rasio simpan (saves) melalui konten edukasi skincare pria berformat Carousel 5 slide.',
                ],
                'content_ideas' => [
                    'Reels 15 detik: "3 kesalahan cowok pakai sunscreen yang bikin wajah makin berminyak" (CTA ke Sun Shield Spray).',
                    'Carousel IG 5 slide: "Urutan Skincare Pria Anti Ribet 2 Menit Sebelum Kerja" (tujuan high saves).',
                    'Threads singkat: "Jujur, cowok lebih pilih cuci muka yang kesat banget atau yang lembut tidak bikin kering ketarik?" (pancing komentar).',
                ],
            ],
        ];
    }

    // =========================================================================
    // 2. MANAJEMEN KOMENTAR INSTAGRAM & FACEBOOK + BANTU BALAS AI + HIDE SPAM
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    public function listComments(string $platform = 'all'): array
    {
        $page = $this->meta->page();
        if ($page === null) {
            return ['ok' => false, 'message' => 'Meta (Facebook/Instagram) belum tersambung di Setelan API.', 'items' => []];
        }

        $items = [];
        $errors = [];

        if (in_array($platform, ['all', 'instagram'], true) && ! empty($page['ig_id'])) {
            try {
                $res = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($page['ig_id'].'/media'), [
                    'fields' => 'id,caption,permalink,comments.limit(10){id,text,username,timestamp,hidden,like_count}',
                    'limit' => 8,
                    'access_token' => $page['token'],
                ]));
                foreach ((array) ($res['data'] ?? []) as $media) {
                    $caption = Str::limit(trim((string) ($media['caption'] ?? 'Postingan Instagram')), 90);
                    $permalink = (string) ($media['permalink'] ?? '');
                    foreach ((array) ($media['comments']['data'] ?? []) as $c) {
                        if (! is_array($c) || empty($c['id'])) {
                            continue;
                        }
                        $items[] = [
                            'comment_id' => (string) $c['id'],
                            'platform' => 'instagram',
                            'post_id' => (string) ($media['id'] ?? ''),
                            'post_caption' => $caption,
                            'post_url' => $permalink,
                            'author_name' => '@'.ltrim((string) ($c['username'] ?? 'pengguna'), '@'),
                            'text' => (string) ($c['text'] ?? ''),
                            'like_count' => (int) ($c['like_count'] ?? 0),
                            'is_hidden' => (bool) ($c['hidden'] ?? false),
                            'created_at' => ! empty($c['timestamp']) ? Carbon::parse((string) $c['timestamp'])->toIso8601String() : null,
                        ];
                    }
                }
            } catch (Throwable $e) {
                $errors[] = 'Komentar IG: '.$e->getMessage();
            }
        }

        if (in_array($platform, ['all', 'facebook'], true)) {
            try {
                $res = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($page['id'].'/posts'), [
                    'fields' => 'id,message,permalink_url,comments.limit(10){id,message,from,created_time,is_hidden,like_count}',
                    'limit' => 8,
                    'access_token' => $page['token'],
                ]));
                foreach ((array) ($res['data'] ?? []) as $post) {
                    $caption = Str::limit(trim((string) ($post['message'] ?? 'Postingan Facebook')), 90);
                    $permalink = (string) ($post['permalink_url'] ?? '');
                    foreach ((array) ($post['comments']['data'] ?? []) as $c) {
                        if (! is_array($c) || empty($c['id'])) {
                            continue;
                        }
                        $items[] = [
                            'comment_id' => (string) $c['id'],
                            'platform' => 'facebook',
                            'post_id' => (string) ($post['id'] ?? ''),
                            'post_caption' => $caption,
                            'post_url' => $permalink,
                            'author_name' => (string) ($c['from']['name'] ?? 'Pengguna Facebook'),
                            'text' => (string) ($c['message'] ?? ''),
                            'like_count' => (int) ($c['like_count'] ?? 0),
                            'is_hidden' => (bool) ($c['is_hidden'] ?? false),
                            'created_at' => ! empty($c['created_time']) ? Carbon::parse((string) $c['created_time'])->toIso8601String() : null,
                        ];
                    }
                }
            } catch (Throwable $e) {
                $errors[] = 'Komentar FB: '.$e->getMessage();
            }
        }

        usort($items, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        return [
            'ok' => $items !== [] || $errors === [],
            'message' => $errors !== []
                ? implode(' | ', $errors)
                : (count($items) > 0 ? count($items).' komentar terbaru dimuat.' : 'Belum ada komentar baru di Instagram atau Facebook Page.'),
            'items' => $items,
        ];
    }

    /**
     * @return array{ok: bool, reply_id: string|null, message: string}
     */
    public function replyComment(string $platform, string $commentId, string $message, ?User $actor): array
    {
        if (! $this->isValidGraphId($commentId)) {
            return ['ok' => false, 'reply_id' => null, 'message' => 'ID komentar Meta tidak valid.'];
        }

        $page = $this->meta->page();
        if ($page === null) {
            return ['ok' => false, 'reply_id' => null, 'message' => 'Meta belum tersambung.'];
        }

        $endpoint = $platform === 'instagram' ? "{$commentId}/replies" : "{$commentId}/comments";

        try {
            $res = $this->meta->json(Http::timeout(20)->asForm()->post($this->meta->graphUrl($endpoint), [
                'message' => trim($message),
                'access_token' => $page['token'],
            ]));

            $this->activity->record(
                actor: $actor,
                module: 'Meta Social',
                message: 'Membalas komentar '.ucfirst($platform).' #'.$commentId,
                publicMessage: 'Membalas komentar pelanggan di '.ucfirst($platform),
                link: '/settings',
                action: 'meta.comment.reply',
            );

            return [
                'ok' => true,
                'reply_id' => isset($res['id']) ? (string) $res['id'] : null,
                'message' => 'Balasan komentar berhasil dipublikasikan ke '.ucfirst($platform).'.',
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'reply_id' => null, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function hideComment(string $platform, string $commentId, bool $hide, ?User $actor): array
    {
        if (! $this->isValidGraphId($commentId)) {
            return ['ok' => false, 'message' => 'ID komentar Meta tidak valid.'];
        }

        $page = $this->meta->page();
        if ($page === null) {
            return ['ok' => false, 'message' => 'Meta belum tersambung.'];
        }

        $paramKey = $platform === 'instagram' ? 'hide' : 'is_hidden';

        try {
            $this->meta->json(Http::timeout(20)->asForm()->post($this->meta->graphUrl($commentId), [
                $paramKey => $hide ? 'true' : 'false',
                'access_token' => $page['token'],
            ]));

            $verb = $hide ? 'Menyembunyikan' : 'Menampilkan kembali';
            $this->activity->record(
                actor: $actor,
                module: 'Meta Social',
                message: "{$verb} komentar ".ucfirst($platform).' #'.$commentId,
                publicMessage: "{$verb} komentar di ".ucfirst($platform),
                link: '/settings',
                action: 'meta.comment.hide',
            );

            return ['ok' => true, 'message' => $hide ? 'Komentar berhasil disembunyikan.' : 'Komentar ditampilkan kembali.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{ok: bool, provider: string, reply: string}
     */
    public function draftAiSocialReply(string $incomingText, string $contextType = 'comment', ?string $extraContext = null): array
    {
        $prompt = implode("\n", [
            'Kamu adalah admin media sosial brand skincare dan grooming pria JUNSO Indonesia.',
            $contextType === 'dm'
                ? 'Tulis 1 balasan DM Instagram/Messenger yang ramah, ringkas (maksimal 3 kalimat), informatif, dan membantu pelanggan checkout di junso.id atau marketplace resmi JUNSO.'
                : 'Tulis 1 balasan komentar publik Instagram/Facebook yang ramah, singkat (maksimal 2 kalimat), dan mengarahkan calon pembeli cek link bio / junso.id.',
            'Balas JSON murni: {"reply": "..."}',
            '',
            'Pesan masuk: '.$incomingText,
            $extraContext ? 'Konteks tambahan: '.$extraContext : '',
        ]);

        $res = $this->ai->promptJson($prompt, 'meta.ai_reply');
        if (is_array($res) && is_string($res['reply'] ?? null) && trim($res['reply']) !== '') {
            return ['ok' => true, 'provider' => 'gemini', 'reply' => trim($res['reply'])];
        }

        $fallback = $contextType === 'dm'
            ? 'Halo Kak! Terima kasih sudah menghubungi JUNSO. Produk kami ready stok dan aman BPOM untuk pemakaian harian pria. Boleh info jenis kulit atau kebutuhan Kakak agar kami rekomendasikan paket terbaik di junso.id?'
            : 'Halo Kak! Terima kasih sudah mampir. Produk resmi JUNSO tersedia lengkap di link bio dan website junso.id ya Kak, silakan DM kalau mau konsultasi produk yang paling cocok!';

        return ['ok' => true, 'provider' => 'local', 'reply' => $fallback];
    }

    // =========================================================================
    // 3. INBOX DM INSTAGRAM & FACEBOOK MESSENGER + SIMPAN KE PELANGGAN CRM
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    public function listInboxConversations(string $platform = 'all'): array
    {
        $page = $this->meta->page();
        if ($page === null) {
            return ['ok' => false, 'message' => 'Meta belum tersambung di Setelan API.', 'conversations' => []];
        }

        $platforms = $platform === 'all' ? ['instagram', 'messenger'] : [$platform];
        $conversations = [];
        $errors = [];

        foreach ($platforms as $plat) {
            try {
                $res = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($page['id'].'/conversations'), [
                    'platform' => $plat,
                    'fields' => 'id,updated_time,unread_count,participants,messages.limit(1){id,message,from,created_time}',
                    'limit' => 20,
                    'access_token' => $page['token'],
                ]));

                foreach ((array) ($res['data'] ?? []) as $row) {
                    if (! is_array($row) || empty($row['id'])) {
                        continue;
                    }
                    $participants = (array) ($row['participants']['data'] ?? []);
                    $other = collect($participants)->first(fn ($p) => is_array($p) && (string) ($p['id'] ?? '') !== $page['id'] && (string) ($p['id'] ?? '') !== (string) ($page['ig_id'] ?? ''));
                    $latest = is_array($row['messages']['data'][0] ?? null) ? $row['messages']['data'][0] : [];

                    $conversations[] = [
                        'conversation_id' => (string) $row['id'],
                        'platform' => $plat,
                        'recipient_id' => (string) ($other['id'] ?? ''),
                        'sender_name' => (string) ($other['name'] ?? $other['username'] ?? 'Pelanggan '.ucfirst($plat)),
                        'sender_username' => ! empty($other['username']) ? '@'.ltrim((string) $other['username'], '@') : null,
                        'unread_count' => max(0, (int) ($row['unread_count'] ?? 0)),
                        'last_message_preview' => Str::limit((string) ($latest['message'] ?? ''), 120),
                        'updated_at' => ! empty($row['updated_time']) ? Carbon::parse((string) $row['updated_time'])->toIso8601String() : null,
                    ];
                }
            } catch (Throwable $e) {
                $errors[] = ucfirst($plat).': '.$e->getMessage();
            }
        }

        usort($conversations, static fn (array $a, array $b): int => strcmp((string) ($b['updated_at'] ?? ''), (string) ($a['updated_at'] ?? '')));

        return [
            'ok' => $conversations !== [] || $errors === [],
            'message' => $errors !== []
                ? implode(' | ', $errors)
                : (count($conversations) > 0 ? count($conversations).' percakapan DM Meta dimuat.' : 'Belum ada percakapan DM Instagram atau Messenger.'),
            'conversations' => $conversations,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function listInboxMessages(string $conversationId): array
    {
        if (! $this->isValidGraphId($conversationId, 160)) {
            return ['ok' => false, 'message' => 'ID percakapan Meta tidak valid.', 'messages' => []];
        }

        $page = $this->meta->page();
        if ($page === null) {
            return ['ok' => false, 'message' => 'Meta belum tersambung.', 'messages' => []];
        }

        try {
            $res = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($conversationId.'/messages'), [
                'fields' => 'id,message,from,created_time',
                'limit' => 30,
                'access_token' => $page['token'],
            ]));

            $messages = [];
            foreach ((array) ($res['data'] ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $fromId = (string) ($row['from']['id'] ?? '');
                $isSeller = $fromId === $page['id'] || ($page['ig_id'] !== null && $fromId === $page['ig_id']);
                $messages[] = [
                    'message_id' => (string) ($row['id'] ?? uniqid('m_', true)),
                    'sender_role' => $isSeller ? 'SELLER' : 'CUSTOMER',
                    'sender_name' => (string) ($row['from']['name'] ?? $row['from']['username'] ?? ($isSeller ? $page['name'] : 'Pelanggan')),
                    'content' => (string) ($row['message'] ?? ''),
                    'sent_at' => ! empty($row['created_time']) ? Carbon::parse((string) $row['created_time'])->toIso8601String() : null,
                ];
            }

            usort($messages, static fn (array $a, array $b): int => strcmp((string) ($a['sent_at'] ?? ''), (string) ($b['sent_at'] ?? '')));

            return ['ok' => true, 'message' => 'Riwayat pesan DM dimuat.', 'messages' => $messages];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'messages' => []];
        }
    }

    /**
     * @return array{ok: bool, message_id: string|null, message: string}
     */
    public function sendInboxMessage(string $platform, string $recipientId, string $content, ?User $actor): array
    {
        if (! $this->isValidGraphId($recipientId)) {
            return ['ok' => false, 'message_id' => null, 'message' => 'ID penerima DM Meta tidak valid.'];
        }

        $page = $this->meta->page();
        if ($page === null) {
            return ['ok' => false, 'message_id' => null, 'message' => 'Meta belum tersambung.'];
        }

        try {
            $url = $this->meta->graphUrl($page['id'].'/messages').'?'.http_build_query(['access_token' => $page['token']]);
            $res = $this->meta->json(Http::timeout(20)->acceptJson()->post($url, [
                'recipient' => ['id' => trim($recipientId)],
                'messaging_type' => 'RESPONSE',
                'message' => ['text' => trim($content)],
            ]));

            $this->activity->record(
                actor: $actor,
                module: 'Meta Inbox',
                message: 'Membalas DM pelanggan di '.ucfirst($platform),
                publicMessage: 'Membalas DM pelanggan di '.ucfirst($platform),
                link: '/settings',
                action: 'meta.inbox.send',
            );

            return [
                'ok' => true,
                'message_id' => isset($res['message_id']) ? (string) $res['message_id'] : null,
                'message' => 'Balasan DM berhasil dikirim ke '.ucfirst($platform).'.',
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'message_id' => null, 'message' => $e->getMessage()];
        }
    }

    private function isValidGraphId(string $id, int $maxLength = 120, bool $numericOnly = false): bool
    {
        $trimmed = trim($id);
        if ($trimmed === '' || strlen($trimmed) > $maxLength || str_contains($trimmed, '..')) {
            return false;
        }

        return $numericOnly
            ? preg_match('/^[0-9]+$/', $trimmed) === 1
            : preg_match('/^[A-Za-z0-9_.-]+$/', $trimmed) === 1;
    }

    /**
     * Simpan kontak DM Instagram/Messenger ke tabel `crm_customers` agar masuk pipeline Pelanggan CRM.
     *
     * @param  array{name: string, platform: string, username?: string|null, phone?: string|null, notes?: string|null}  $data
     * @return array{ok: bool, customer_id: int|null, message: string}
     */
    public function saveInboxContactToCrm(array $data, ?User $actor): array
    {
        $name = trim((string) $data['name']);
        $phone = trim((string) ($data['phone'] ?? ''));
        $username = trim((string) ($data['username'] ?? ''));
        $platform = strtolower(trim((string) $data['platform']));

        $normalizedPhone = CrmCustomer::normalizePhone($phone !== '' ? $phone : null);
        $customer = null;
        if ($normalizedPhone !== null) {
            $customer = CrmCustomer::query()->where('phone_normalized', $normalizedPhone)->first();
        }
        if ($customer === null && $name !== '') {
            $customer = CrmCustomer::query()->where('name', $name)->first();
        }

        if ($customer !== null) {
            $customer->update([
                'ai_notes' => trim(($customer->ai_notes ? $customer->ai_notes."\n" : '').'Kontak DM '.ucfirst($platform).($username !== '' ? " ({$username})" : '').(! empty($data['notes']) ? ': '.$data['notes'] : '')),
            ]);

            return ['ok' => true, 'customer_id' => $customer->id, 'message' => "Catatan DM untuk {$customer->name} ditambahkan ke CRM Pelanggan."];
        }

        $created = CrmCustomer::query()->create([
            'name' => $name !== '' ? $name : ($username !== '' ? $username : 'Leads '.ucfirst($platform)),
            'phone_normalized' => $normalizedPhone,
            'rfm_segment' => RfmSegment::NewCustomer,
            'ai_notes' => 'Leads baru dari DM '.ucfirst($platform).($username !== '' ? " ({$username})" : '').(! empty($data['notes']) ? ': '.$data['notes'] : ''),
        ]);

        $this->activity->record(
            actor: $actor,
            module: 'Pelanggan',
            message: "Menyimpan kontak DM {$created->name} dari ".ucfirst($platform).' ke Pelanggan CRM',
            publicMessage: "Menyimpan kontak DM baru dari ".ucfirst($platform).' ke Pelanggan CRM',
            link: '/customers',
            action: 'meta.inbox.save-customer',
        );

        return ['ok' => true, 'customer_id' => $created->id, 'message' => "{$created->name} berhasil disimpan ke daftar Pelanggan CRM."];
    }

    // =========================================================================
    // 4. META ADS / MARKETING API (SPEND, ROAS, CPA, KAMPANYE, PAUSE/AKTIF, AI)
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    public function adsOverview(int $days, bool $canViewFinancials): array
    {
        $adAccountId = $this->meta->adAccountId();
        $token = $this->meta->userToken();

        if ($adAccountId === '' || $token === null) {
            return [
                'ok' => false,
                'configured' => $adAccountId !== '',
                'message' => $adAccountId === ''
                    ? 'Isi Meta Ad Account ID (contoh: act_1234567890) di Setelan API untuk memantau performa Meta Ads.'
                    : 'Sambungkan ulang akun Meta di Setelan API (User token dengan izin ads_read) untuk menarik performa Meta Ads.',
                'days' => $days,
                'can_view_financials' => $canViewFinancials,
                'summary' => null,
                'campaigns' => [],
            ];
        }

        $preset = match (true) {
            $days <= 7 => 'last_7d',
            $days <= 14 => 'last_14d',
            default => 'last_30d',
        };

        try {
            $accRes = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($adAccountId.'/insights'), [
                'fields' => 'spend,impressions,reach,clicks,ctr,cpc,cpm,frequency,actions,action_values,account_currency',
                'date_preset' => $preset,
                'access_token' => $token,
            ]), false);

            $row = is_array($accRes['data'][0] ?? null) ? $accRes['data'][0] : [];
            $currency = strtoupper(trim((string) ($row['account_currency'] ?? 'IDR')));
            if ($currency !== '' && $currency !== 'IDR') {
                return [
                    'ok' => false,
                    'configured' => true,
                    'message' => "Mata uang akun iklan Meta adalah {$currency}, bukan IDR. Konversi ke Rupiah ditahan agar perbandingan omzet dan ROAS tetap akurat.",
                    'days' => $days,
                    'can_view_financials' => $canViewFinancials,
                    'summary' => null,
                    'campaigns' => [],
                ];
            }
            $spend = (int) round((float) ($row['spend'] ?? 0));
            $impressions = max(0, (int) ($row['impressions'] ?? 0));
            $reach = max(0, (int) ($row['reach'] ?? 0));
            $clicks = max(0, (int) ($row['clicks'] ?? 0));
            $ctr = round((float) ($row['ctr'] ?? 0), 2);
            $cpc = (int) round((float) ($row['cpc'] ?? 0));
            $cpm = (int) round((float) ($row['cpm'] ?? 0));
            $frequency = round((float) ($row['frequency'] ?? 0), 2);
            $purchases = $this->extractActionCount((array) ($row['actions'] ?? []), ['purchase', 'omni_purchase', 'offsite_conversion.fb_pixel_purchase']);
            $purchaseValue = $this->extractActionValue((array) ($row['action_values'] ?? []), ['purchase', 'omni_purchase', 'offsite_conversion.fb_pixel_purchase']);
            $roas = $spend > 0 ? round($purchaseValue / $spend, 2) : 0.0;
            $cpa = $purchases > 0 ? (int) round($spend / $purchases) : 0;

            // Bandingkan dengan omzet Website junso.id pada periode yang sama (khusus Owner).
            $webRevenue = null;
            if ($canViewFinancials && Schema::hasTable('omnichannel_orders')) {
                $webChannelId = Channel::query()->where('code', ChannelCode::WebJunso->value)->value('id');
                if ($webChannelId !== null) {
                    $webRevenue = (int) OmnichannelOrder::query()
                        ->where('channel_id', $webChannelId)
                        ->whereIn('status_unified', [
                            UnifiedOrderStatus::ReadyToShip->value,
                            UnifiedOrderStatus::Processing->value,
                            UnifiedOrderStatus::Shipped->value,
                            UnifiedOrderStatus::Completed->value,
                        ])
                        ->where('ordered_at', '>=', now()->subDays($days))
                        ->sum('gross_amount');
                }
            }

            if ($days >= 30 && ! app()->runningUnitTests()) {
                Cache::put('junso.meta.ads_summary.30d', [
                    'spend' => $spend,
                    'roas' => $roas,
                    'clicks' => $clicks,
                ], now()->addMinutes(15));
            }

            $campRes = $this->meta->json(Http::timeout(20)->get($this->meta->graphUrl($adAccountId.'/campaigns'), [
                'fields' => "id,name,status,effective_status,objective,daily_budget,insights.date_preset({$preset}){spend,impressions,clicks,ctr,cpc,frequency,actions,action_values}",
                'limit' => 25,
                'access_token' => $token,
            ]), false);

            $campaigns = [];
            foreach ((array) ($campRes['data'] ?? []) as $c) {
                if (! is_array($c) || empty($c['id'])) {
                    continue;
                }
                $ci = is_array($c['insights']['data'][0] ?? null) ? $c['insights']['data'][0] : [];
                $cSpend = (int) round((float) ($ci['spend'] ?? 0));
                $cPurch = $this->extractActionCount((array) ($ci['actions'] ?? []), ['purchase', 'omni_purchase', 'offsite_conversion.fb_pixel_purchase']);
                $cVal = $this->extractActionValue((array) ($ci['action_values'] ?? []), ['purchase', 'omni_purchase', 'offsite_conversion.fb_pixel_purchase']);
                $cRoas = $cSpend > 0 ? round($cVal / $cSpend, 2) : 0.0;

                $campaigns[] = [
                    'id' => (string) $c['id'],
                    'name' => (string) ($c['name'] ?? 'Kampanye Meta'),
                    'status' => strtoupper((string) ($c['status'] ?? 'PAUSED')),
                    'effective_status' => strtoupper((string) ($c['effective_status'] ?? $c['status'] ?? 'PAUSED')),
                    'objective' => (string) ($c['objective'] ?? ''),
                    'daily_budget' => $canViewFinancials && isset($c['daily_budget']) ? (int) $c['daily_budget'] : null,
                    'impressions' => max(0, (int) ($ci['impressions'] ?? 0)),
                    'clicks' => max(0, (int) ($ci['clicks'] ?? 0)),
                    'ctr' => round((float) ($ci['ctr'] ?? 0), 2),
                    'frequency' => round((float) ($ci['frequency'] ?? 0), 2),
                    'purchases' => $cPurch,
                    'spend' => $canViewFinancials ? $cSpend : null,
                    'purchase_value' => $canViewFinancials ? $cVal : null,
                    'roas' => $canViewFinancials ? $cRoas : null,
                ];
            }

            return [
                'ok' => true,
                'configured' => true,
                'message' => 'Data Meta Ads berhasil dimuat dari Marketing API.',
                'days' => $days,
                'can_view_financials' => $canViewFinancials,
                'summary' => [
                    'impressions' => $impressions,
                    'reach' => $reach,
                    'clicks' => $clicks,
                    'ctr' => $ctr,
                    'frequency' => $frequency,
                    'purchases' => $purchases,
                    'spend' => $canViewFinancials ? $spend : null,
                    'cpc' => $canViewFinancials ? $cpc : null,
                    'cpm' => $canViewFinancials ? $cpm : null,
                    'cpa' => $canViewFinancials ? $cpa : null,
                    'purchase_value' => $canViewFinancials ? $purchaseValue : null,
                    'roas' => $canViewFinancials ? $roas : null,
                    'web_revenue_compare' => $webRevenue,
                ],
                'campaigns' => $campaigns,
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'configured' => true,
                'message' => $e->getMessage(),
                'days' => $days,
                'can_view_financials' => $canViewFinancials,
                'summary' => null,
                'campaigns' => [],
            ];
        }
    }

    /**
     * Pause atau Aktifkan kampanye Meta Ads (khusus Owner).
     *
     * @return array{ok: bool, message: string}
     */
    public function toggleCampaignStatus(string $campaignId, string $status, ?User $actor): array
    {
        if (! $this->isValidGraphId($campaignId, 64)) {
            return ['ok' => false, 'message' => 'ID kampanye Meta Ads tidak valid.'];
        }

        $token = $this->meta->userToken();
        if ($token === null) {
            return ['ok' => false, 'message' => 'Sambungkan ulang akun Meta (User token dengan izin ads_management) di Setelan API terlebih dahulu.'];
        }

        $target = strtoupper($status) === 'ACTIVE' ? 'ACTIVE' : 'PAUSED';

        try {
            $this->meta->json(Http::timeout(20)->asForm()->post($this->meta->graphUrl($campaignId), [
                'status' => $target,
                'access_token' => $token,
            ]), false);

            $verb = $target === 'ACTIVE' ? 'Mengaktifkan' : 'Menjeda (Pause)';
            $this->activity->record(
                actor: $actor,
                module: 'Meta Ads',
                message: "{$verb} kampanye Meta Ads #{$campaignId}",
                publicMessage: "{$verb} status kampanye Meta Ads",
                link: '/owner',
                action: 'meta.ads.campaign.status',
            );

            return ['ok' => true, 'message' => "Status kampanye berhasil diubah menjadi {$target}."];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Diagnosis AI atas performa Meta Ads (deteksi iklan jenuh/boncos dan rekomendasi kreatif).
     *
     * @return array<string, mixed>
     */
    public function diagnoseAds(int $days, bool $canViewFinancials): array
    {
        $ads = $this->adsOverview($days, $canViewFinancials);
        if (! $ads['ok'] || $ads['summary'] === null) {
            return ['ok' => false, 'provider' => 'local', 'message' => $ads['message'], 'diagnosis' => null];
        }

        $prompt = implode("\n", [
            JunsoMarketingBrain::platformCore('meta_ads', $canViewFinancials),
            '',
            'Analisis performa Meta Ads di bawah ini dalam Bahasa Indonesia. Pisahkan klaim ROAS kanal dari lift kausal (iROAS).',
            'Balas JSON murni: {"headline": "keputusan utama 1 kalimat", "strengths": [...], "warnings": [...], "action_plan": [...]}',
            '',
            json_encode([
                'periode_hari' => $days,
                'ringkasan' => $ads['summary'],
                'kampanye' => array_slice($ads['campaigns'], 0, 8),
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $aiRes = $this->ai->promptJson($prompt, 'meta.ads_diagnosis');
        if (is_array($aiRes) && is_string($aiRes['headline'] ?? null) && trim($aiRes['headline']) !== '') {
            return [
                'ok' => true,
                'provider' => 'gemini',
                'diagnosis' => [
                    'headline' => trim((string) $aiRes['headline']),
                    'strengths' => array_slice(array_values(array_map('strval', (array) ($aiRes['strengths'] ?? []))), 0, 4),
                    'warnings' => array_slice(array_values(array_map('strval', (array) ($aiRes['warnings'] ?? []))), 0, 4),
                    'action_plan' => array_slice(array_values(array_map('strval', (array) ($aiRes['action_plan'] ?? []))), 0, 4),
                ],
            ];
        }

        $s = $ads['summary'];
        $warnings = [];
        if (($s['ctr'] ?? 0) < 1.2) {
            $warnings[] = "CTR iklan masih {$s['ctr']}% (di bawah patokan 1,5%): ubah 3 detik pertama video kreatif agar hook masalah kulit lebih jelas.";
        }
        if (($s['frequency'] ?? 0) >= 3.0) {
            $warnings[] = "Frekuensi iklan sudah {$s['frequency']}x: audiens mulai jenuh, segera rotasi kreatif baru atau perluas target audiens.";
        }
        if ($canViewFinancials && ($s['roas'] ?? 0) > 0 && ($s['roas'] ?? 0) < 2.0) {
            $warnings[] = "ROAS saat ini {$s['roas']}x: evaluasi landing page junso.id dan pastikan Meta CAPI aktif untuk akurasi atribusi.";
        }
        if ($warnings === []) {
            $warnings[] = 'Pantau frekuensi harian agar tetap di bawah 3x dan siapkan cadangan 2 variasi video hook baru.';
        }

        return [
            'ok' => true,
            'provider' => 'local',
            'diagnosis' => [
                'headline' => "Meta Ads mencatat {$s['clicks']} klik (CTR {$s['ctr']}%, frekuensi {$s['frequency']}x) dan {$s['purchases']} konversi pembelian dalam {$days} hari.",
                'strengths' => [
                    "Jangkauan iklan mencapai {$s['reach']} pengguna unik dengan {$s['impressions']} tayangan.",
                    count($ads['campaigns']).' kampanye terpantau aktif dan siap dioptimasi langsung dari CRM.',
                ],
                'warnings' => $warnings,
                'action_plan' => [
                    'Pertahankan kampanye dengan CTR di atas 1,5% dan alihkan fokus kreatif ke angle testimoni sebelum-sesudah.',
                    'Aktifkan Meta Conversions API (CAPI) untuk mengirim event Purchase lunas website junso.id secara server-side.',
                    'Uji 2 variasi hook video Reels berdurasi 15–20 detik untuk menurunkan kejenuhan audiens.',
                ],
            ],
        ];
    }

    /** @param  list<array<string, mixed>>  $actions  @param  list<string>  $types */
    private function extractActionCount(array $actions, array $types): int
    {
        foreach ($types as $t) {
            foreach ($actions as $a) {
                if (is_array($a) && ($a['action_type'] ?? '') === $t) {
                    return max(0, (int) round((float) ($a['value'] ?? 0)));
                }
            }
        }

        return 0;
    }

    /** @param  list<array<string, mixed>>  $values  @param  list<string>  $types */
    private function extractActionValue(array $values, array $types): int
    {
        foreach ($types as $t) {
            foreach ($values as $v) {
                if (is_array($v) && ($v['action_type'] ?? '') === $t) {
                    return max(0, (int) round((float) ($v['value'] ?? 0)));
                }
            }
        }

        return 0;
    }
}
