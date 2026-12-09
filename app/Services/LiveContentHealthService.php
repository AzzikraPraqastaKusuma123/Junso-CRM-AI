<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\Channel;
use App\Models\ContentPost;
use App\Models\SyncLog;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;

/**
 * Ringkasan & uji koneksi langsung untuk seluruh jalur Konten, LIVE, & Toko
 * (TikTok Shop Live/Video, TikTok Display API Organik, Shopee Shop, Shopee Live, Shopee Video).
 */
class LiveContentHealthService
{
    public function __construct(
        private readonly TikTokShopAdapter $tiktok,
        private readonly TikTokContentService $tiktokContent,
        private readonly ShopeeAdapter $shopee,
        private readonly ShopeeContentLiveService $shopeeMedia,
        private readonly CrmSettingsService $settings,
        private readonly OmnichannelSyncService $sync,
    ) {}

    /**
     * Snapshot cepat (tanpa HTTP keluar) untuk ditampilkan di halaman /live & /sales-analytics.
     *
     * @return list<array<string, mixed>>
     */
    public function snapshot(bool $includeActionUrls = false): array
    {
        $tiktokCh = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
        $shopeeCh = Channel::query()->where('code', ChannelCode::Shopee->value)->first();

        $ttConnected = $tiktokCh !== null && $this->tiktok->isConfigured($tiktokCh);
        $ttLastLog = $tiktokCh === null ? null : SyncLog::query()
            ->where('channel_id', $tiktokCh->id)
            ->where('topic', 'analytics.sync')
            ->latest('id')
            ->first(['status', 'message', 'created_at']);
        $ttFailed = $ttConnected && $ttLastLog?->status === 'failed';

        $ttContent = $this->tiktokContent->status();
        $ttOrganicCount = ContentPost::query()->where('platform', 'tiktok')->where('from_tiktok_content', true)->count();

        $spConnected = $shopeeCh !== null && $this->shopee->isConfigured($shopeeCh);
        $spHasKeys = trim((string) $this->settings->get('shopee_partner_id')) !== ''
            && trim((string) $this->settings->get('shopee_partner_key')) !== '';
        $spHealth = is_array($shopeeCh?->credentials) ? ($shopeeCh->credentials['shopee_health'] ?? null) : null;

        $spLive = $this->shopeeMedia->liveStatus();
        $spVideo = $this->shopeeMedia->videoStatus();
        $spVideoCount = ContentPost::query()->where('platform', 'shopee')->where('source', 'shopee')->count();

        $items = [
            [
                'key' => 'tiktok_shop',
                'label' => 'TikTok Shop (LIVE dan Video)',
                'platform' => 'tiktok',
                'status' => ! $ttConnected ? 'disconnected' : ($ttFailed ? 'error' : 'connected'),
                'detail' => ! $ttConnected
                    ? 'Belum tersambung ke TikTok Shop API'
                    : ($ttFailed
                        ? 'Sinkron terakhir gagal: '.mb_substr((string) $ttLastLog?->message, 0, 90)
                        : 'Aktif · sinkron otomatis tiap 2 menit'),
                'last_synced_at' => $ttLastLog?->created_at?->toIso8601String() ?? $tiktokCh?->last_synced_at?->toIso8601String(),
                'action_url' => $includeActionUrls ? '/channels' : null,
            ],
            [
                'key' => 'tiktok_content',
                'label' => 'TikTok Organik (Display API)',
                'platform' => 'tiktok',
                'status' => ! $ttContent['configured']
                    ? 'unconfigured'
                    : (! $ttContent['connected']
                        ? 'pending'
                        : (! empty($ttContent['last_error']) ? 'error' : 'connected')),
                'detail' => ! $ttContent['configured']
                    ? 'Belum diisi di Setelan API'
                    : (! $ttContent['connected']
                        ? 'Key tersimpan, belum klik Sambungkan Akun'
                        : (! empty($ttContent['last_error'])
                            ? (string) $ttContent['last_error']
                            : ($ttContent['display_name'] ? $ttContent['display_name'].' · ' : '')."{$ttOrganicCount} video organik")),
                'last_synced_at' => $ttContent['last_synced_at'],
                'action_url' => $includeActionUrls ? '/settings' : null,
            ],
            [
                'key' => 'shopee_shop',
                'label' => 'Shopee Toko (Order, Stok, Escrow)',
                'platform' => 'shopee',
                'status' => $spConnected ? 'connected' : ($spHasKeys ? 'pending' : 'unconfigured'),
                'detail' => $spConnected
                    ? ($shopeeCh->shop_name ? $shopeeCh->shop_name.' · ' : '').'Live API aktif'
                        .(is_array($spHealth) && ! empty($spHealth['overall_label']) ? ' · '.$spHealth['overall_label'] : '')
                        .(is_array($spHealth) && ($spHealth['open_returns_count'] ?? 0) > 0 ? ' · '.$spHealth['open_returns_count'].' retur aktif' : '')
                    : ($spHasKeys ? 'Partner ID/Key tersimpan, belum klik Sambungkan Akun Shopee' : 'Belum diisi di Setelan API'),
                'last_synced_at' => $shopeeCh?->last_synced_at?->toIso8601String(),
                'action_url' => $includeActionUrls ? ($spHasKeys ? '/channels' : '/settings') : null,
            ],
            [
                'key' => 'shopee_live',
                'label' => 'Shopee Live (v2.livestream)',
                'platform' => 'shopee',
                'status' => ! $spLive['configured']
                    ? 'unconfigured'
                    : (! $spLive['connected']
                        ? 'pending'
                        : (! empty($spLive['last_error']) ? 'error' : 'connected')),
                'detail' => ! $spLive['configured']
                    ? 'Belum diisi (butuh App Livestream Management)'
                    : (! $spLive['connected']
                        ? 'Partner Key tersimpan, belum OAuth akun streamer'
                        : (! empty($spLive['last_error'])
                            ? (string) $spLive['last_error']
                            : 'User #'.$spLive['user_id'].($spLive['active_session_id'] ? ' · Sesi #'.$spLive['active_session_id'] : ' · Siap pantau Session ID'))),
                'last_synced_at' => $spLive['last_synced_at'],
                'action_url' => $includeActionUrls ? '/settings' : null,
            ],
            [
                'key' => 'shopee_video',
                'label' => 'Shopee Video (v2.video)',
                'platform' => 'shopee',
                'status' => ! $spVideo['configured']
                    ? 'unconfigured'
                    : (! $spVideo['connected']
                        ? 'pending'
                        : (! empty($spVideo['last_error']) ? 'error' : 'connected')),
                'detail' => ! $spVideo['configured']
                    ? 'Belum diisi (butuh App Shopee Video Management)'
                    : (! $spVideo['connected']
                        ? 'Partner Key tersimpan, belum OAuth Shopee Video'
                        : (! empty($spVideo['last_error'])
                            ? (string) $spVideo['last_error']
                            : "{$spVideoCount} konten Shopee Video tersinkron")),
                'last_synced_at' => $spVideo['last_synced_at'],
                'action_url' => $includeActionUrls ? '/settings' : null,
            ],
        ];

        return $items;
    }

    /**
     * Uji koneksi LIVE langsung ke semua API Konten/Live/Toko yang sudah dikonfigurasi,
     * lalu kembalikan hasil real-time untuk ditampilkan di UI.
     *
     * @return array{ok: bool, checked_at: string, summary: string, results: list<array<string, mixed>>, connections: list<array<string, mixed>>}
     */
    public function probeAll(bool $includeActionUrls = false): array
    {
        $results = [];
        $issues = 0;

        $tiktokCh = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
        if ($tiktokCh !== null && $this->tiktok->isConfigured($tiktokCh)) {
            $res = $this->sync->testConnection($tiktokCh);
            if (! $res['ok']) {
                $issues++;
            }
            $results[] = ['key' => 'tiktok_shop', 'label' => 'TikTok Shop', 'ok' => $res['ok'], 'message' => $res['message']];
        }

        if ($this->tiktokContent->isConfigured()) {
            $ok = $this->tiktokContent->checkTokenHealth();
            if (! $ok) {
                $issues++;
            }
            $results[] = [
                'key' => 'tiktok_content',
                'label' => 'TikTok Organik',
                'ok' => $ok,
                'message' => $ok ? 'Token TikTok Display API aktif dan sehat.' : ($this->tiktokContent->status()['last_error'] ?: 'Perlu otorisasi ulang di Setelan API.'),
            ];
        }

        $shopeeCh = Channel::query()->where('code', ChannelCode::Shopee->value)->first();
        if ($shopeeCh !== null && $this->shopee->isConfigured($shopeeCh)) {
            $res = $this->sync->testConnection($shopeeCh);
            if (! $res['ok']) {
                $issues++;
            }
            $results[] = ['key' => 'shopee_shop', 'label' => 'Shopee Toko', 'ok' => $res['ok'], 'message' => $res['message']];
        }

        if ($this->shopeeMedia->isLiveConfigured()) {
            $res = $this->shopeeMedia->testLiveConnection();
            if (! $res['ok']) {
                $issues++;
            }
            $results[] = ['key' => 'shopee_live', 'label' => 'Shopee Live', 'ok' => $res['ok'], 'message' => $res['message']];
        }

        if ($this->shopeeMedia->isVideoConfigured()) {
            $res = $this->shopeeMedia->testVideoConnection();
            if (! $res['ok']) {
                $issues++;
            }
            $results[] = ['key' => 'shopee_video', 'label' => 'Shopee Video', 'ok' => $res['ok'], 'message' => $res['message']];
        }

        $this->shopeeMedia->checkTokenHealth();

        $checkedCount = count($results);
        $summary = $checkedCount === 0
            ? 'Belum ada API Konten/Live yang dikonfigurasi.'
            : ($issues === 0
                ? "Uji koneksi selesai: {$checkedCount}/{$checkedCount} API aktif terhubung normal."
                : "Uji koneksi selesai: ditemukan {$issues} gangguan dari {$checkedCount} API yang diuji.");

        return [
            'ok' => $issues === 0,
            'checked_at' => now()->toIso8601String(),
            'summary' => $summary,
            'results' => $results,
            'connections' => $this->snapshot($includeActionUrls),
        ];
    }
}
