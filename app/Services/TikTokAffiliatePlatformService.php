<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\AffiliateSubmission;
use App\Models\AffiliateTrackingLink;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\TikTokAffiliateOrder;
use App\Models\User;
use App\Services\Channels\TikTokShopAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Layanan terpusat untuk kontrol penuh TikTok Shop Affiliate Seller Platform:
 * - Ringkasan Beranda (Owner dengan GMV/Komisi, Karyawan nol Rupiah)
 * - Open Collaboration (komisi terbuka, aturan sampel, konten kreator, cabut kreator)
 * - Target Collaboration (daftar lintas status, detail 50 kreator, buat, ubah, hapus, link undangan)
 * - Sample Applications (tinjau, setujui, tolak, dan lacak pemenuhan konten sampel)
 * - Creator Marketplace Discovery (filter lanjutan, profil performa mendalam, simpan ke CRM)
 * - Affiliate Inbox Chat (DM teks, kartu produk, kartu Target Collab, tandai dibaca, Bantu Tulis AI)
 * - Pesanan Affiliate (sinkron dan daftar pesanan/komisi affiliate resmi)
 */
class TikTokAffiliatePlatformService
{
    public function __construct(
        private readonly TikTokShopAdapter $tiktok,
        private readonly TikTokAffiliateSyncService $sync,
        private readonly ActivityService $activity,
        private readonly ?AiInsightService $ai = null,
    ) {}

    public function activeChannel(): ?Channel
    {
        return Channel::query()
            ->where('code', ChannelCode::TikTok->value)
            ->where('is_active', true)
            ->first();
    }

    /**
     * Status izin (scope) TikTok Affiliate yang tercatat pada token akun aktif.
     *
     * @return array{
     *   collaboration_read: bool,
     *   collaboration_write: bool,
     *   creator_marketplace: bool,
     *   messages_write: bool,
     *   shop_analytics: bool
     * }
     */
    public function scopeFlags(?Channel $channel): array
    {
        $creds = is_array($channel?->credentials) ? $channel->credentials : [];
        $scopes = isset($creds['granted_scopes']) && is_array($creds['granted_scopes'])
            ? array_values(array_map('strval', $creds['granted_scopes']))
            : [];

        return [
            'collaboration_read' => in_array('seller.affiliate_collaboration.read', $scopes, true),
            'collaboration_write' => in_array('seller.affiliate_collaboration.write', $scopes, true),
            'creator_marketplace' => in_array('seller.creator_marketplace.read', $scopes, true),
            'messages_write' => in_array('seller.affiliate_messages.write', $scopes, true),
            'shop_analytics' => in_array('data.shop_analytics.public.read', $scopes, true),
        ];
    }

    /**
     * Data ringkas kartu TikTok Shop Affiliate untuk Beranda Owner dan Beranda Karyawan.
     * Nol panggilan HTTP lambat agar Beranda tetap cepat; seluruh angka dari database sinkron resmi.
     * Saat `$canViewFinancials === false`, seluruh kolom Rupiah/GMV/Komisi bernilai `null`.
     *
     * @return array<string, mixed>
     */
    public function dashboardWidget(bool $canViewFinancials): array
    {
        $channel = $this->activeChannel();
        $connected = $channel !== null && $this->tiktok->isConfigured($channel);
        $scopes = $this->scopeFlags($channel);
        $status = $this->sync->statusSummary();
        $perf = $this->sync->performanceSnapshot($canViewFinancials);

        $registeredTotal = Schema::hasTable('affiliate_submissions')
            ? AffiliateSubmission::query()->count()
            : 0;
        $verifiedTotal = Schema::hasTable('affiliate_submissions')
            ? AffiliateSubmission::query()->where('tiktok_verify_status', 'verified')->count()
            : 0;
        $trackingClicks = Schema::hasTable('affiliate_tracking_links')
            ? (int) AffiliateTrackingLink::query()->sum('clicks_total')
            : 0;

        $since30d = now()->subDays(30);
        $orders30d = 0;
        $units30d = 0;
        $gmv30d = 0;
        $commission30d = 0;

        if (Schema::hasTable('tiktok_affiliate_orders')) {
            $recentOrders = TikTokAffiliateOrder::query()
                ->where('ordered_at', '>=', $since30d)
                ->get(['external_order_id', 'order_status', 'quantity', 'gross_amount', 'actual_commission', 'estimated_commission']);

            $orderIds = [];
            foreach ($recentOrders as $order) {
                if ($order->isCancelled()) {
                    continue;
                }
                $orderIds[$order->external_order_id] = true;
                $units30d += (int) $order->quantity;
                $gmv30d += (int) $order->gross_amount;
                $commission30d += $order->actual_commission > 0
                    ? (int) $order->actual_commission
                    : (int) $order->estimated_commission;
            }
            $orders30d = count($orderIds);
        }

        $totals = $perf['totals'];
        $analyticsCreators = (array) ($perf['analytics_creators'] ?? []);
        $topCreators = array_slice(array_map(static function (array $row) use ($canViewFinancials): array {
            return [
                'handle' => (string) ($row['handle'] ?? '@creator'),
                'name' => $row['matched_affiliate_name'] ?? null,
                'profile_url' => (string) ($row['profile_url'] ?? ''),
                'videos_count' => (int) ($row['videos_count'] ?? 0),
                'lives_count' => (int) ($row['lives_count'] ?? 0),
                'views_total' => (int) ($row['views_total'] ?? 0),
                'orders_count' => (int) ($row['orders_count'] ?? 0),
                'units_sold' => (int) ($row['units_sold'] ?? 0),
                'gmv' => $canViewFinancials ? (int) ($row['gmv'] ?? 0) : null,
                'registered' => ($row['matched_submission_id'] ?? null) !== null,
            ];
        }, $analyticsCreators), 0, 4);

        $tiktokListingsCount = ($channel !== null && Schema::hasTable('channel_listings'))
            ? ChannelListing::query()
                ->where('channel_id', $channel->id)
                ->where('is_active', true)
                ->count()
            : 0;

        return [
            'connected' => $connected,
            'shop_name' => $channel?->shop_name ?? 'JUNSO STORE',
            'can_view_financials' => $canViewFinancials,
            'sync_status' => $status['sync_status'],
            'last_synced_at' => $status['last_synced_at'],
            'scopes' => $scopes,
            'kpis' => [
                'registered_creators' => $registeredTotal,
                'verified_creators' => $verifiedTotal,
                'detected_creators' => (int) ($totals['analytics_creators_count'] ?? 0),
                'tiktok_listings' => $tiktokListingsCount,
                'orders_30d' => $orders30d,
                'units_30d' => $units30d,
                'orders_all' => (int) ($totals['orders_count'] ?? 0),
                'units_all' => (int) ($totals['units_sold'] ?? 0),
                'videos_count' => (int) ($totals['analytics_videos_count'] ?? 0),
                'video_views_total' => (int) ($totals['analytics_views_total'] ?? 0),
                'tracking_clicks' => $trackingClicks,
                'gmv_30d' => $canViewFinancials ? $gmv30d : null,
                'commission_30d' => $canViewFinancials ? $commission30d : null,
                'gmv_all' => $canViewFinancials ? ($totals['gmv'] ?? 0) : null,
            ],
            'top_creators' => $topCreators,
        ];
    }

    /**
     * Ringkasan angka live platform TikTok Affiliate (Open Collab, Target Collab,
     * Pengajuan Sampel, dan Inbox Kreator) dengan cache ringan 2 menit agar Beranda tetap cepat.
     *
     * @return array<string, mixed>
     */
    public function livePlatformCounts(bool $fresh = false): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return [
                'ok' => false,
                'connected' => false,
                'open_collabs_count' => 0,
                'target_collabs_count' => 0,
                'samples_total' => 0,
                'samples_pending' => 0,
                'inbox_total' => 0,
                'inbox_unread' => 0,
                'fetched_at' => now()->toIso8601String(),
            ];
        }

        $cacheKey = 'junso.tiktok_affiliate.live_counts.v1.'.$channel->id;
        if (! $fresh && ! app()->runningUnitTests()) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $open = $this->tiktok->fetchOpenCollaborations($channel, null, 20);
        $target = $this->tiktok->fetchTargetCollaborations($channel, 20);
        $samples = $this->tiktok->fetchSampleApplications($channel, 'ALL', 30);
        $inbox = $this->tiktok->fetchAffiliateConversations($channel, 'ALL', 25);

        $sampleItems = (array) ($samples['items'] ?? []);
        $pendingSamples = 0;
        foreach ($sampleItems as $item) {
            $st = strtoupper((string) ($item['status'] ?? ''));
            if (in_array($st, ['PENDING', 'PENDING_APPROVAL'], true)) {
                $pendingSamples++;
            }
        }

        $convItems = (array) ($inbox['conversations'] ?? []);
        $unreadInbox = 0;
        foreach ($convItems as $conv) {
            if ((int) ($conv['unread_count'] ?? 0) > 0) {
                $unreadInbox++;
            }
        }

        $payload = [
            'ok' => $open['ok'] || $target['ok'] || $samples['ok'] || $inbox['ok'],
            'connected' => true,
            'open_collabs_count' => count((array) ($open['items'] ?? [])),
            'target_collabs_count' => count((array) ($target['items'] ?? [])),
            'samples_total' => count($sampleItems),
            'samples_pending' => $pendingSamples,
            'inbox_total' => count($convItems),
            'inbox_unread' => $unreadInbox,
            'fetched_at' => now()->toIso8601String(),
        ];

        if (! app()->runningUnitTests()) {
            Cache::put($cacheKey, $payload, now()->addMinutes(2));
        }

        return $payload;
    }

    /**
     * Data bootstrap ringan untuk kontrol 5 tab TikTok Affiliate Platform di `/affiliates`:
     * status koneksi, daftar scope aktif, pilihan produk TikTok JUNSO, dan daftar kreator CRM.
     *
     * @return array<string, mixed>
     */
    public function platformBootstrap(): array
    {
        $channel = $this->activeChannel();
        $connected = $channel !== null && $this->tiktok->isConfigured($channel);
        $scopes = $this->scopeFlags($channel);

        $tiktokProducts = [];
        if ($channel !== null && Schema::hasTable('channel_listings')) {
            $listings = ChannelListing::query()
                ->with('masterSku:id,sku,name')
                ->where('channel_id', $channel->id)
                ->whereNotNull('external_product_id')
                ->where('external_product_id', '!=', '')
                ->orderBy('external_name')
                ->get(['id', 'external_product_id', 'external_sku', 'external_name', 'master_sku_id', 'is_active']);

            $seenProductIds = [];
            foreach ($listings as $listing) {
                $pid = trim((string) $listing->external_product_id);
                if ($pid === '' || isset($seenProductIds[$pid])) {
                    continue;
                }
                $seenProductIds[$pid] = true;
                $tiktokProducts[] = [
                    'product_id' => $pid,
                    'title' => trim((string) ($listing->external_name ?: $listing->masterSku?->name ?: 'Produk TikTok #'.$pid)),
                    'sku' => $listing->masterSku?->sku ?? $listing->external_sku,
                    'is_active' => (bool) $listing->is_active,
                ];
            }
        }

        $crmCreators = [];
        if (Schema::hasTable('affiliate_submissions')) {
            $crmCreators = AffiliateSubmission::query()
                ->whereNotNull('tiktok_username')
                ->where('tiktok_username', '!=', '')
                ->orderByDesc('tiktok_followers')
                ->orderByDesc('id')
                ->limit(100)
                ->get(['id', 'full_name', 'tiktok_username', 'tiktok_creator_id', 'tiktok_followers', 'tiktok_verify_status', 'status'])
                ->map(static fn (AffiliateSubmission $s): array => [
                    'id' => $s->id,
                    'name' => $s->full_name,
                    'username' => str_starts_with((string) $s->tiktok_username, '@')
                        ? (string) $s->tiktok_username
                        : '@'.ltrim((string) $s->tiktok_username, '@'),
                    'creator_open_id' => $s->tiktok_creator_id ?: null,
                    'followers' => $s->tiktok_followers,
                    'verified' => $s->tiktok_verify_status === 'verified',
                    'status' => $s->status,
                ])
                ->all();
        }

        return [
            'connected' => $connected,
            'shop_name' => $channel?->shop_name ?? 'JUNSO STORE',
            'scopes' => $scopes,
            'tiktok_products' => $tiktokProducts,
            'crm_creators' => $crmCreators,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function listOpenCollaborations(?string $search, bool $canViewFinancials): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'items' => []];
        }

        $res = $this->tiktok->fetchOpenCollaborations($channel, $search);
        $skuMap = $this->listingProductSkuMap($channel);

        $res['items'] = array_map(static function (array $item) use ($canViewFinancials, $skuMap): array {
            $pid = (string) ($item['product_id'] ?? '');
            $item['sku'] = $skuMap[$pid]['sku'] ?? null;
            if (! $canViewFinancials) {
                $item['price'] = null;
            }

            return $item;
        }, $res['items']);

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function saveOpenCollaboration(string $productId, float $commissionPercent, bool $requireApproval, ?User $actor): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'open_collaboration_id' => null, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $bps = max(100, min(8000, (int) round($commissionPercent * 100)));
        $res = $this->tiktok->upsertOpenCollaboration($channel, $productId, $bps, $requireApproval);

        if ($res['ok']) {
            $pct = round($bps / 100, 2);
            $this->activity->record(
                actor: $actor,
                module: 'Affiliate TikTok',
                message: "Mengatur Open Collaboration produk #{$productId} dengan komisi {$pct}%",
                publicMessage: "Memperbarui pengaturan Open Collaboration produk di TikTok Shop",
                link: '/affiliates?platform=open',
                action: 'affiliates.tiktok.open.save',
            );
        }

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function removeOpenCollaboration(string $productId, ?User $actor): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $res = $this->tiktok->deleteOpenCollaboration($channel, $productId);

        if ($res['ok']) {
            $this->activity->record(
                actor: $actor,
                module: 'Affiliate TikTok',
                message: "Mengeluarkan produk #{$productId} dari Open Collaboration TikTok Shop",
                publicMessage: 'Mengeluarkan produk dari Open Collaboration TikTok Shop',
                link: '/affiliates?platform=open',
                action: 'affiliates.tiktok.open.destroy',
            );
        }

        return $res;
    }

    /**
     * @param  list<string>  $productIds
     * @return array<string, mixed>
     */
    public function openSampleRules(array $productIds): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'rules' => []];
        }

        return $this->tiktok->fetchOpenCollaborationSampleRules($channel, $productIds);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function saveOpenSampleRule(array $payload, ?User $actor): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $res = $this->tiktok->saveOpenCollaborationSampleRule($channel, $payload);
        if ($res['ok']) {
            $pid = (string) ($payload['product_id'] ?? '');
            $this->activity->record(
                actor: $actor,
                module: 'Affiliate TikTok',
                message: "Memperbarui aturan sampel Open Collaboration produk #{$pid}",
                publicMessage: 'Memperbarui aturan sampel Open Collaboration di TikTok Shop',
                link: '/affiliates?platform=open',
                action: 'affiliates.tiktok.open.sample-rules',
            );
        }

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function openCreatorContent(string $productId): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'creators' => [], 'total_count' => 0];
        }

        return $this->tiktok->fetchOpenCollaborationCreatorContent($channel, $productId);
    }

    /**
     * @return array<string, mixed>
     */
    public function removeOpenCreator(string $openCollaborationId, string $creatorOpenId, string $productId, ?User $actor): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $res = $this->tiktok->removeCreatorFromOpenCollaboration($channel, $openCollaborationId, $creatorOpenId, $productId);
        if ($res['ok']) {
            $this->activity->record(
                actor: $actor,
                module: 'Affiliate TikTok',
                message: "Menghapus kreator dari Open Collaboration #{$openCollaborationId}",
                publicMessage: 'Menghapus kreator dari Open Collaboration TikTok Shop',
                link: '/affiliates?platform=open',
                action: 'affiliates.tiktok.open.remove-creator',
            );
        }

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function listTargetCollaborations(string $status = 'ONGOING', ?string $keyword = null, string $freeSampleSetting = 'ALL'): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'items' => []];
        }

        $res = $this->tiktok->fetchTargetCollaborations($channel, 20, $status, $keyword, $freeSampleSetting);
        $skuMap = $this->listingProductSkuMap($channel);

        $res['items'] = array_map(static function (array $item) use ($skuMap): array {
            $item['products'] = array_map(static function (array $p) use ($skuMap): array {
                $pid = (string) ($p['product_id'] ?? '');
                if (isset($skuMap[$pid])) {
                    if ($p['title'] === '' || str_starts_with($p['title'], 'Produk #')) {
                        $p['title'] = $skuMap[$pid]['title'];
                    }
                    $p['sku'] = $skuMap[$pid]['sku'];
                }

                return $p;
            }, (array) ($item['products'] ?? []));

            return $item;
        }, $res['items']);

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function targetCollaborationDetail(string $collaborationId): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'detail' => null];
        }

        $res = $this->tiktok->fetchTargetCollaborationDetail($channel, $collaborationId);
        if ($res['ok'] && is_array($res['detail'] ?? null)) {
            $skuMap = $this->listingProductSkuMap($channel);
            $res['detail']['products'] = array_map(static function (array $p) use ($skuMap): array {
                $pid = (string) ($p['product_id'] ?? '');
                if (isset($skuMap[$pid])) {
                    if ($p['title'] === '' || str_starts_with($p['title'], 'Produk #')) {
                        $p['title'] = $skuMap[$pid]['title'];
                    }
                    $p['sku'] = $skuMap[$pid]['sku'];
                }

                return $p;
            }, (array) ($res['detail']['products'] ?? []));
        }

        return $res;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateTargetCollaboration(string $collaborationId, array $data, ?User $actor): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $payload = [];
        if (! empty($data['name'])) {
            $payload['name'] = (string) $data['name'];
        }
        if (! empty($data['end_date'])) {
            $payload['end_time'] = Carbon::parse((string) $data['end_date'], 'Asia/Jakarta')->endOfDay()->timestamp;
        }
        if (array_key_exists('message', $data)) {
            $payload['message'] = (string) ($data['message'] ?? '');
        }
        if (array_key_exists('has_free_sample', $data)) {
            $payload['has_free_sample'] = (bool) $data['has_free_sample'];
            $payload['is_sample_approval_exempt'] = (bool) ($data['is_sample_approval_exempt'] ?? false);
        }
        if (! empty($data['products']) && is_array($data['products'])) {
            $payload['products'] = array_values(array_map(static fn (array $p): array => [
                'id' => trim((string) $p['product_id']),
                'commission_rate' => max(100, min(8000, (int) round(((float) $p['commission_percent']) * 100))),
            ], $data['products']));
        }
        if (! empty($data['creators']) && is_array($data['creators'])) {
            $resolved = [];
            foreach ($data['creators'] as $rawCreator) {
                $token = trim((string) $rawCreator);
                if ($token === '') {
                    continue;
                }
                if (str_starts_with($token, '@') || ! preg_match('/^[0-9A-Za-z_\-]{16,}$/', $token)) {
                    $norm = TikTokAffiliateOrder::normalizeHandle($token);
                    if ($norm !== null) {
                        $openId = $this->resolveCreatorOpenId($channel, $norm);
                        if ($openId !== null) {
                            $resolved[] = $openId;
                        }
                    }
                } else {
                    $resolved[] = $token;
                }
            }
            if ($resolved !== []) {
                $payload['creator_user_open_ids'] = array_values(array_unique($resolved));
            }
        }

        $res = $this->tiktok->updateTargetCollaboration($channel, $collaborationId, $payload);
        if ($res['ok']) {
            $this->activity->record(
                actor: $actor,
                module: 'Affiliate TikTok',
                message: "Memperbarui kampanye Target Collaboration #{$collaborationId}",
                publicMessage: 'Memperbarui kampanye Target Collaboration di TikTok Shop',
                link: '/affiliates?platform=target',
                action: 'affiliates.tiktok.target.update',
            );
        }

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteTargetCollaboration(string $collaborationId, ?User $actor): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $res = $this->tiktok->deleteTargetCollaboration($channel, $collaborationId);
        if ($res['ok']) {
            $this->activity->record(
                actor: $actor,
                module: 'Affiliate TikTok',
                message: "Menghapus kampanye Target Collaboration #{$collaborationId}",
                publicMessage: 'Menghapus kampanye Target Collaboration di TikTok Shop',
                link: '/affiliates?platform=target',
                action: 'affiliates.tiktok.target.destroy',
            );
        }

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function generateTargetCollaborationLink(string $collaborationId): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'link' => null, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $res = $this->tiktok->generateAffiliateTrackingLink($channel, $collaborationId);

        return [
            'ok' => (bool) ($res['ok'] ?? false),
            'link' => $res['share_link'] ?? $res['link'] ?? null,
            'message' => (string) ($res['message'] ?? 'Link undangan berhasil dibuat.'),
        ];
    }

    /**
     * @param  array{
     *   name: string,
     *   start_date: string,
     *   end_date: string,
     *   message?: string|null,
     *   has_free_sample?: bool,
     *   is_sample_approval_exempt?: bool,
     *   products: list<array{product_id: string, commission_percent: float|int}>,
     *   creators?: list<string>
     * }  $data
     * @return array<string, mixed>
     */
    public function createTargetCollaboration(array $data, ?User $actor): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'collaboration_id' => null, 'share_link' => null, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $startTime = Carbon::parse($data['start_date'], 'Asia/Jakarta')->startOfDay()->timestamp;
        $endTime = Carbon::parse($data['end_date'], 'Asia/Jakarta')->endOfDay()->timestamp;
        if ($endTime <= $startTime) {
            $endTime = Carbon::createFromTimestamp($startTime)->addDays(30)->timestamp;
        }

        $resolvedCreatorIds = [];
        $unresolvedHandles = [];

        foreach ((array) ($data['creators'] ?? []) as $rawCreator) {
            $token = trim((string) $rawCreator);
            if ($token === '') {
                continue;
            }
            // Bila terlihat seperti handle (@username atau mengandung huruf pendek non-open-id), cari di CRM atau Creator Marketplace.
            if (str_starts_with($token, '@') || ! preg_match('/^[0-9A-Za-z_\-]{16,}$/', $token)) {
                $norm = TikTokAffiliateOrder::normalizeHandle($token);
                if ($norm === null) {
                    continue;
                }
                $openId = $this->resolveCreatorOpenId($channel, $norm);
                if ($openId !== null) {
                    $resolvedCreatorIds[] = $openId;
                } else {
                    $unresolvedHandles[] = '@'.$norm;
                }
            } else {
                $resolvedCreatorIds[] = $token;
            }
        }

        $resolvedCreatorIds = array_values(array_unique($resolvedCreatorIds));

        $products = array_values(array_map(static fn (array $p): array => [
            'id' => trim((string) $p['product_id']),
            'commission_rate' => max(100, min(8000, (int) round(((float) $p['commission_percent']) * 100))),
        ], $data['products']));

        $res = $this->tiktok->createTargetCollaboration($channel, [
            'name' => $data['name'],
            'start_time' => $startTime,
            'end_time' => $endTime,
            'message' => (string) ($data['message'] ?? ''),
            'has_free_sample' => (bool) ($data['has_free_sample'] ?? true),
            'is_sample_approval_exempt' => (bool) ($data['is_sample_approval_exempt'] ?? false),
            'products' => $products,
            'creator_user_open_ids' => $resolvedCreatorIds,
        ]);

        if ($res['ok']) {
            $this->activity->record(
                actor: $actor,
                module: 'Affiliate TikTok',
                message: 'Membuat kampanye Target Collaboration "'.$data['name'].'" ('.count($products).' produk, '.count($resolvedCreatorIds).' kreator)',
                publicMessage: 'Membuat kampanye Target Collaboration "'.$data['name'].'" di TikTok Shop',
                link: '/affiliates?platform=target',
                action: 'affiliates.tiktok.target.store',
            );
            if ($unresolvedHandles !== []) {
                $res['message'] .= ' Catatan: '.implode(', ', $unresolvedHandles).' belum ditemukan ID Creator Marketplace-nya sehingga dilewati.';
            }
        }

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function listSampleApplications(?string $status, bool $canViewFinancials): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'items' => []];
        }

        $res = $this->tiktok->fetchSampleApplications($channel, $status);
        $res['items'] = array_map(static function (array $item) use ($canViewFinancials): array {
            if (! $canViewFinancials) {
                $item['creator_gmv'] = null;
            }

            return $item;
        }, $res['items']);

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function reviewSampleApplication(string $applicationId, string $decision, ?string $rejectReason, ?User $actor): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $res = $this->tiktok->reviewSampleApplication($channel, $applicationId, $decision, $rejectReason);

        if ($res['ok']) {
            $verb = strtoupper($decision) === 'REJECT' ? 'Menolak' : 'Menyetujui';
            $this->activity->record(
                actor: $actor,
                module: 'Affiliate TikTok',
                message: "{$verb} pengajuan sampel kreator #{$applicationId} di TikTok Shop",
                publicMessage: "{$verb} pengajuan sampel kreator di TikTok Shop",
                link: '/affiliates?platform=samples',
                action: 'affiliates.tiktok.samples.review',
            );
        }

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function sampleApplicationFulfillments(string $applicationId): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'fulfillments' => []];
        }

        return $this->tiktok->fetchSampleApplicationFulfillments($channel, $applicationId);
    }

    /**
     * @param  array{
     *   gender?: string|null,
     *   age_segment?: string|null,
     *   sort_by?: string|null,
     *   page_token?: string|null,
     *   search_key?: string|null
     * }  $filters
     * @return array<string, mixed>
     */
    public function discoverCreators(string $keyword, ?int $minFollowers, bool $canViewFinancials, array $filters = []): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'creators' => []];
        }

        if (! $canViewFinancials && strtoupper((string) ($filters['sort_by'] ?? '')) === 'GMV') {
            $filters['sort_by'] = 'FOLLOWERS';
        }

        $res = $this->tiktok->discoverMarketplaceCreators($channel, $keyword, $minFollowers, 20, $filters);

        $crmHandles = [];
        if (Schema::hasTable('affiliate_submissions')) {
            foreach (AffiliateSubmission::query()->whereNotNull('tiktok_username')->get(['id', 'tiktok_username']) as $sub) {
                $norm = TikTokAffiliateOrder::normalizeHandle($sub->tiktok_username);
                if ($norm !== null) {
                    $crmHandles[$norm] = $sub->id;
                }
            }
        }

        $res['creators'] = array_map(static function (array $creator) use ($canViewFinancials, $crmHandles): array {
            $norm = (string) ($creator['handle_normalized'] ?? '');
            $creator['in_crm'] = $norm !== '' && isset($crmHandles[$norm]);
            $creator['crm_submission_id'] = $norm !== '' ? ($crmHandles[$norm] ?? null) : null;
            if (! $canViewFinancials) {
                $creator['gmv'] = null;
            }

            return $creator;
        }, $res['creators']);

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function creatorPerformance(string $creatorUserId, bool $canViewFinancials): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'creator' => null];
        }

        $res = $this->tiktok->fetchMarketplaceCreatorPerformance($channel, $creatorUserId);
        if ($res['ok'] && is_array($res['creator'] ?? null) && ! $canViewFinancials) {
            $res['creator']['gmv'] = null;
            $res['creator']['gpm'] = null;
        }

        return $res;
    }

    /**
     * Simpan kreator hasil pencarian TikTok Creator Marketplace langsung ke CRM Anggota Affiliate.
     *
     * @param  array<string, mixed>  $creator
     * @return array{ok: bool, created: bool, message: string, submission_id: int|null}
     */
    public function importDiscoveredCreator(array $creator, AffiliateFormService $formService, ?User $actor): array
    {
        $norm = TikTokAffiliateOrder::normalizeHandle((string) ($creator['username'] ?? ''));
        if ($norm === null) {
            return ['ok' => false, 'created' => false, 'message' => 'Username TikTok kreator tidak valid.', 'submission_id' => null];
        }

        $existing = AffiliateSubmission::query()
            ->whereRaw('LOWER(REPLACE(TRIM(COALESCE(tiktok_username, "")), "@", "")) = ?', [$norm])
            ->first();

        $creatorOpenId = trim((string) ($creator['creator_open_id'] ?? $creator['creator_user_id'] ?? ''));
        $followers = isset($creator['followers']) ? max(0, (int) $creator['followers']) : null;
        $avgVideo = isset($creator['avg_video_views']) ? max(0, (int) $creator['avg_video_views']) : null;
        $avgLive = isset($creator['avg_live_views']) ? max(0, (int) $creator['avg_live_views']) : null;
        $gmv = isset($creator['gmv']) && is_numeric($creator['gmv']) ? max(0, (int) $creator['gmv']) : null;

        if ($existing !== null) {
            $existing->update([
                'tiktok_creator_id' => $creatorOpenId !== '' ? $creatorOpenId : $existing->tiktok_creator_id,
                'tiktok_nickname' => ! empty($creator['nickname']) ? (string) $creator['nickname'] : $existing->tiktok_nickname,
                'tiktok_avatar_url' => ! empty($creator['avatar_url']) ? (string) $creator['avatar_url'] : $existing->tiktok_avatar_url,
                'tiktok_creator_level' => isset($creator['creator_level']) && is_numeric($creator['creator_level']) ? (int) $creator['creator_level'] : $existing->tiktok_creator_level,
                'tiktok_followers' => $followers ?? $existing->tiktok_followers,
                'tiktok_avg_video_views' => $avgVideo ?? $existing->tiktok_avg_video_views,
                'tiktok_avg_live_views' => $avgLive ?? $existing->tiktok_avg_live_views,
                'tiktok_creator_gmv' => $gmv ?? $existing->tiktok_creator_gmv,
                'tiktok_verify_status' => 'verified',
                'tiktok_verify_note' => 'Diperbarui dari TikTok Creator Marketplace.',
                'tiktok_verified_at' => now(),
                'updated_by' => $actor?->id,
            ]);

            return [
                'ok' => true,
                'created' => false,
                'message' => "@{$norm} sudah terdaftar di CRM dan profil TikTok-nya telah diperbarui.",
                'submission_id' => $existing->id,
            ];
        }

        $form = $formService->ensureDefaultForm();
        $displayName = trim((string) ($creator['nickname'] ?? '')) ?: '@'.$norm;

        $submission = AffiliateSubmission::query()->create([
            'affiliate_form_id' => $form->id,
            'full_name' => $displayName,
            'tiktok_username' => '@'.$norm,
            'tiktok_verify_status' => 'verified',
            'tiktok_creator_id' => $creatorOpenId !== '' ? $creatorOpenId : null,
            'tiktok_nickname' => ! empty($creator['nickname']) ? (string) $creator['nickname'] : null,
            'tiktok_avatar_url' => ! empty($creator['avatar_url']) ? (string) $creator['avatar_url'] : null,
            'tiktok_creator_level' => isset($creator['creator_level']) && is_numeric($creator['creator_level']) ? (int) $creator['creator_level'] : null,
            'tiktok_followers' => $followers,
            'tiktok_avg_video_views' => $avgVideo,
            'tiktok_avg_live_views' => $avgLive,
            'tiktok_creator_gmv' => $gmv,
            'tiktok_verify_note' => 'Diimpor dari pencarian TikTok Creator Marketplace.',
            'tiktok_verified_at' => now(),
            'consent_agreed' => true,
            'answers' => [
                'source' => 'tiktok_creator_marketplace_discovery',
                'tiktok_username' => '@'.$norm,
            ],
            'status' => 'baru',
            'internal_notes' => 'Ditambahkan dari tab Cari Kreator TikTok.',
            'submitted_at' => now(),
            'updated_by' => $actor?->id,
        ]);

        $this->activity->record(
            actor: $actor,
            module: 'Affiliate TikTok',
            message: "Menyimpan kreator @{$norm} dari TikTok Creator Marketplace ke CRM Affiliate",
            publicMessage: "Menyimpan kreator @{$norm} dari TikTok Creator Marketplace ke CRM",
            link: '/affiliates?platform=discover',
            action: 'affiliates.tiktok.creator.import',
        );

        return [
            'ok' => true,
            'created' => true,
            'message' => "Kreator @{$norm} berhasil disimpan ke daftar Anggota Affiliate CRM.",
            'submission_id' => $submission->id,
        ];
    }

    /**
     * Daftar percakapan Inbox Kreator TikTok (memuat lintas halaman hingga 300 kreator)
     * plus penggabungan cache pratinjau pesan terakhir agar chat yang pernah dikirim/diterima
     * langsung terlihat tanpa menampilkan "Belum ada pesan" secara keliru.
     *
     * @return array<string, mixed>
     */
    public function listConversations(string $status = 'ALL', ?string $search = null, bool $fresh = false): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'message' => 'TikTok Shop belum terhubung ke Live API.',
                'conversations' => [],
                'total_count' => 0,
                'hydrated_count' => 0,
                'unhydrated_ids' => [],
            ];
        }

        $statusNorm = strtoupper(trim($status));
        if (! in_array($statusNorm, ['ALL', 'UNREAD', 'UNREPLIED'], true)) {
            $statusNorm = 'ALL';
        }

        $listCacheKey = "junso.tiktok_aff_convs.v2.{$channel->id}.{$statusNorm}";
        $res = null;
        if (! $fresh && ! app()->runningUnitTests()) {
            $cached = Cache::get($listCacheKey);
            if (is_array($cached) && ($cached['ok'] ?? false)) {
                $res = $cached;
            }
        }

        if ($res === null) {
            $res = $this->tiktok->fetchAffiliateConversations($channel, $statusNorm, 50, 6);
            if (($res['ok'] ?? false) && ! app()->runningUnitTests()) {
                Cache::put($listCacheKey, $res, now()->addSeconds(90));
            }
        }

        $conversations = (array) ($res['conversations'] ?? []);
        if ($conversations !== []) {
            // Simpan peta conversation_id => creator_im_id agar pemuatan pesan selalu mengenali SELLER vs CREATOR.
            $imMapKey = $this->imCreatorMapKey($channel);
            $imMap = is_array(Cache::get($imMapKey)) ? Cache::get($imMapKey) : [];
            $imChanged = false;
            foreach ($conversations as $c) {
                $cid = (string) ($c['conversation_id'] ?? '');
                $cim = trim((string) ($c['creator_im_id'] ?? ''));
                if ($cid !== '' && $cim !== '' && (($imMap[$cid] ?? '') !== $cim)) {
                    $imMap[$cid] = $cim;
                    $imChanged = true;
                }
            }
            if ($imChanged) {
                Cache::put($imMapKey, $imMap, now()->addHours(24));
            }
        }

        // Gabungkan pratinjau pesan terakhir dari cache lokal bila tersedia.
        $hydratedCount = 0;
        $unhydratedIds = [];
        foreach ($conversations as &$conv) {
            $cid = (string) ($conv['conversation_id'] ?? '');
            $cachedPreview = $cid !== '' ? Cache::get($this->previewCacheKey($channel, $cid)) : null;
            if (is_array($cachedPreview)) {
                $conv['last_message_preview'] = (string) ($cachedPreview['last_message_preview'] ?? $conv['last_message_preview'] ?? '');
                $conv['last_message_at'] = $cachedPreview['last_message_at'] ?? $conv['last_message_at'] ?? null;
                $conv['last_sender_role'] = $cachedPreview['last_sender_role'] ?? $conv['last_sender_role'] ?? null;
                $conv['has_real_messages'] = (bool) ($cachedPreview['has_real_messages'] ?? $conv['has_real_messages'] ?? false);
                $conv['creator_replied'] = (bool) ($cachedPreview['creator_replied'] ?? false);
                $conv['message_count'] = (int) ($cachedPreview['message_count'] ?? 0);
                $conv['preview_hydrated'] = true;
                $hydratedCount++;
            } elseif (! empty($conv['preview_hydrated'])) {
                $hydratedCount++;
            } elseif ($cid !== '') {
                $unhydratedIds[] = $cid;
            }
        }
        unset($conv);

        $kw = mb_strtolower(trim((string) ($search ?? '')));
        if ($kw !== '') {
            $conversations = array_values(array_filter($conversations, static function (array $c) use ($kw): bool {
                $hay = mb_strtolower(
                    ($c['creator_username'] ?? '').' '.
                    ($c['creator_nickname'] ?? '').' '.
                    ($c['last_message_preview'] ?? '')
                );

                return str_contains($hay, $kw);
            }));
        }

        $res['conversations'] = array_values($conversations);
        $res['total_count'] = count($conversations);
        $res['hydrated_count'] = $hydratedCount;
        $res['unhydrated_ids'] = array_values($unhydratedIds);

        return $res;
    }

    /**
     * Muat pratinjau pesan terakhir untuk sekelompok percakapan kreator (maks 20 per batch)
     * lalu simpan di cache agar daftar Inbox menampilkan isi chat terakhir dan filter "Ada Isi Chat" akurat.
     *
     * @param  list<string>  $conversationIds
     * @return array<string, mixed>
     */
    public function hydrateConversationPreviews(array $conversationIds, bool $force = false): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'previews' => []];
        }

        $imMap = is_array(Cache::get($this->imCreatorMapKey($channel))) ? Cache::get($this->imCreatorMapKey($channel)) : [];
        $ids = array_values(array_unique(array_filter(array_map('trim', $conversationIds))));
        $ids = array_slice($ids, 0, 20);
        $previews = [];

        foreach ($ids as $cid) {
            if (! preg_match('/^[0-9A-Za-z_\-]{1,120}$/', $cid)) {
                continue;
            }
            $cacheKey = $this->previewCacheKey($channel, $cid);
            if (! $force) {
                $cached = Cache::get($cacheKey);
                if (is_array($cached)) {
                    $previews[$cid] = $cached;

                    continue;
                }
            }

            $creatorImId = isset($imMap[$cid]) ? (string) $imMap[$cid] : null;
            $res = $this->tiktok->fetchAffiliateConversationMessages($channel, $cid, 10, null, $creatorImId);
            if (($res['ok'] ?? false) && is_array($res['summary'] ?? null)) {
                $summary = $res['summary'];
                Cache::put($cacheKey, $summary, now()->addMinutes(30));
                $previews[$cid] = $summary;
            }
        }

        return [
            'ok' => true,
            'previews' => $previews,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function startConversation(string $creatorIdentifier): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'conversation_id' => null, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $trimmed = trim($creatorIdentifier);
        $openId = $trimmed;

        if (str_starts_with($trimmed, '@') || ! preg_match('/^[0-9A-Za-z_\-]{16,}$/', $trimmed)) {
            $norm = TikTokAffiliateOrder::normalizeHandle($trimmed);
            if ($norm === null) {
                return ['ok' => false, 'scope_missing' => false, 'conversation_id' => null, 'message' => 'Masukkan @username TikTok atau Creator Open ID yang valid.'];
            }
            $resolved = $this->resolveCreatorOpenId($channel, $norm);
            if ($resolved === null) {
                return ['ok' => false, 'scope_missing' => false, 'conversation_id' => null, 'message' => "Kreator @{$norm} tidak ditemukan di TikTok Creator Marketplace sehingga belum bisa dimulai percakapannya."];
            }
            $openId = $resolved;
        }

        return $this->tiktok->createAffiliateConversation($channel, $openId);
    }

    /**
     * @return array<string, mixed>
     */
    public function listConversationMessages(
        string $conversationId,
        ?string $pageToken = null,
        ?string $creatorImId = null,
    ): array {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return [
                'ok' => false,
                'scope_missing' => false,
                'message' => 'TikTok Shop belum terhubung ke Live API.',
                'messages' => [],
                'has_more' => false,
                'next_page_token' => null,
                'summary' => null,
            ];
        }

        $resolvedImId = trim((string) ($creatorImId ?? ''));
        if ($resolvedImId === '') {
            $imMap = is_array(Cache::get($this->imCreatorMapKey($channel))) ? Cache::get($this->imCreatorMapKey($channel)) : [];
            $resolvedImId = trim((string) ($imMap[$conversationId] ?? ''));
        }

        $res = $this->tiktok->fetchAffiliateConversationMessages(
            channel: $channel,
            conversationId: $conversationId,
            pageSize: 20,
            pageToken: $pageToken,
            creatorImId: $resolvedImId !== '' ? $resolvedImId : null,
        );

        if ($res['ok'] && ! empty($res['messages'])) {
            $skuMap = $this->listingProductSkuMap($channel);
            $res['messages'] = array_map(static function (array $m) use ($skuMap): array {
                if (is_array($m['card'] ?? null) && ($m['card']['kind'] ?? '') === 'product') {
                    $pid = (string) ($m['card']['product_id'] ?? '');
                    if ($pid !== '' && isset($skuMap[$pid])) {
                        $m['card']['title'] = $skuMap[$pid]['title'];
                        $m['card']['sku'] = $skuMap[$pid]['sku'];
                        $m['content'] = 'Kartu Produk: '.$skuMap[$pid]['title'];
                    }
                }

                return $m;
            }, $res['messages']);
        }

        if ($res['ok'] && ($pageToken === null || trim($pageToken) === '') && is_array($res['summary'] ?? null)) {
            Cache::put($this->previewCacheKey($channel, $conversationId), $res['summary'], now()->addMinutes(30));
        }

        return $res;
    }

    /**
     * @param  array<string, mixed>  $cardData
     * @return array<string, mixed>
     */
    public function sendMessage(
        string $conversationId,
        string $content,
        ?User $actor,
        string $type = 'TEXT',
        array $cardData = [],
    ): array {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message_id' => null, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $res = $this->tiktok->sendAffiliateMessage($channel, $conversationId, $content, $type, $cardData);

        if ($res['ok']) {
            // Bila manusia (actor !== null) membalas manual di Inbox Kreator, jeda AI Auto-Reply sementara agar tidak tumpang tindih.
            if ($actor !== null) {
                try {
                    app(AffiliateAutoChatService::class)->recordHumanReplyPause($conversationId);
                } catch (\Throwable) {
                }
            }

            $typeNorm = strtoupper($type);
            $previewSnippet = match ($typeNorm) {
                'PRODUCT_CARD' => 'Anda: [Kartu Produk]',
                'TARGET_COLLABORATION', 'TARGET_COLLABORATION_CARD' => 'Anda: [Undangan Target Collab]',
                default => 'Anda: '.mb_strimwidth(preg_replace('/\s+/', ' ', trim($content)) ?? '', 0, 90, '…'),
            };
            $existing = Cache::get($this->previewCacheKey($channel, $conversationId));
            $prevCount = is_array($existing) ? (int) ($existing['message_count'] ?? 0) : 0;
            Cache::put($this->previewCacheKey($channel, $conversationId), [
                'last_message_preview' => $previewSnippet,
                'last_message_at' => now()->toIso8601String(),
                'last_sender_role' => 'SELLER',
                'has_real_messages' => true,
                'creator_replied' => is_array($existing) ? (bool) ($existing['creator_replied'] ?? false) : false,
                'message_count' => $prevCount + 1,
                'preview_hydrated' => true,
            ], now()->addMinutes(30));

            $label = match ($typeNorm) {
                'PRODUCT_CARD' => 'Mengirim Kartu Produk JUNSO ke kreator di Inbox TikTok Affiliate',
                'TARGET_COLLABORATION', 'TARGET_COLLABORATION_CARD' => 'Mengirim Kartu Undangan Target Collaboration ke kreator di Inbox TikTok Affiliate',
                default => 'Mengirim pesan balasan ke kreator di Inbox TikTok Affiliate',
            };
            $this->activity->record(
                actor: $actor,
                module: 'Affiliate TikTok',
                message: $label,
                publicMessage: $label,
                link: '/affiliates?platform=inbox',
                action: 'affiliates.tiktok.inbox.send',
            );
        }

        return $res;
    }

    private function imCreatorMapKey(Channel $channel): string
    {
        return 'junso.tiktok_aff_im_creator_map.v1.'.$channel->id;
    }

    private function previewCacheKey(Channel $channel, string $conversationId): string
    {
        return 'junso.tiktok_aff_im_prev.v1.'.$channel->id.'.'.$conversationId;
    }

    /**
     * @return array<string, mixed>
     */
    public function markConversationRead(string $conversationId): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        return $this->tiktok->markAffiliateConversationRead($channel, $conversationId);
    }

    /**
     * Buat draf balasan atau pesan ajakan kolaborasi affiliate JUNSO dengan bantuan AI.
     *
     * @return array{ok: bool, provider: string, reply: string}
     */
    public function draftAiInboxReply(string $creatorName, string $lastMessage = '', string $goal = 'reply'): array
    {
        $cleanName = trim($creatorName) !== '' ? trim($creatorName) : 'Kak';
        $ai = $this->ai ?? app(AiInsightService::class);
        $prompt = implode("\n", [
            'Kamu adalah Affiliate Manager resmi brand skincare dan grooming pria JUNSO di TikTok Shop Indonesia.',
            'Tulis 1 pesan singkat (maksimal 3 kalimat), ramah, sopan, dan persuasif dalam Bahasa Indonesia tanpa emoji berlebihan.',
            'Nama kreator: '.$cleanName,
            'Tujuan pesan: '.($goal === 'outreach' ? 'Mengajak kolaborasi affiliate JUNSO (komisi menarik + sampel gratis untuk kreator terpilih)' : 'Membalas pesan terakhir kreator dengan ramah dan arahkan ke kolaborasi/sampel'),
            $lastMessage !== '' ? 'Pesan terakhir kreator: '.$lastMessage : '',
            'Balas JSON murni: {"reply": "isi pesan"}',
        ]);

        $res = $ai->promptJson($prompt, 'tiktok.affiliate_inbox_reply');
        if (is_array($res) && is_string($res['reply'] ?? null) && trim($res['reply']) !== '') {
            return [
                'ok' => true,
                'provider' => 'gemini',
                'reply' => trim((string) $res['reply']),
            ];
        }

        $fallback = $goal === 'outreach'
            ? "Halo {$cleanName}, kami dari tim JUNSO Official. Konten Kakak sangat cocok dengan produk skincare pria JUNSO — kami ingin mengundang Kakak bergabung di program affiliate dengan komisi spesial dan dukungan bahan konten. Boleh kami kirimkan kartu produk atau undangan Target Collaboration-nya?"
            : "Halo {$cleanName}, terima kasih sudah menghubungi JUNSO Official! Untuk detail produk dan sampel gratis bisa langsung kami kirimkan kartunya di chat ini ya. Produk JUNSO mana yang paling ingin Kakak coba terlebih dahulu?";

        return [
            'ok' => true,
            'provider' => 'local',
            'reply' => $fallback,
        ];
    }

    /**
     * Daftar pesanan affiliate TikTok resmi dari tabel `tiktok_affiliate_orders` (isolasi GMV/Komisi khusus Owner).
     *
     * @return array<string, mixed>
     */
    public function listAffiliateOrders(string $status, string $search, bool $canViewFinancials): array
    {
        if (! Schema::hasTable('tiktok_affiliate_orders')) {
            return [
                'ok' => true,
                'summary' => [
                    'total_orders' => 0,
                    'total_units' => 0,
                    'gmv' => $canViewFinancials ? 0 : null,
                    'commission' => $canViewFinancials ? 0 : null,
                ],
                'orders' => [],
                'last_synced_at' => null,
            ];
        }

        $q = TikTokAffiliateOrder::query()->latest('ordered_at')->latest('id');
        $st = strtoupper(trim($status));
        if ($st === 'COMPLETED') {
            $q->whereIn('order_status', ['COMPLETED', 'SETTLED', 'DELIVERED']);
        } elseif ($st === 'ACTIVE') {
            $q->whereNotIn('order_status', ['COMPLETED', 'SETTLED', 'DELIVERED', 'CANCELLED', 'CANCELED', 'REFUNDED', 'INELIGIBLE', 'FAILED']);
        } elseif ($st === 'CANCELLED') {
            $q->whereIn('order_status', ['CANCELLED', 'CANCELED', 'REFUNDED', 'INELIGIBLE', 'FAILED']);
        }

        $kw = trim($search);
        if ($kw !== '') {
            $q->where(function ($sub) use ($kw): void {
                $sub->where('external_order_id', 'like', "%{$kw}%")
                    ->orWhere('creator_username', 'like', "%{$kw}%")
                    ->orWhere('product_name', 'like', "%{$kw}%")
                    ->orWhere('seller_sku', 'like', "%{$kw}%");
            });
        }

        $rows = $q->limit(100)->get();
        $orderIds = [];
        $units = 0;
        $gmv = 0;
        $commission = 0;
        $orders = [];

        foreach ($rows as $row) {
            if (! $row->isCancelled()) {
                $orderIds[$row->external_order_id] = true;
                $units += (int) $row->quantity;
                $gmv += (int) $row->gross_amount;
                $commission += $row->actual_commission > 0 ? (int) $row->actual_commission : (int) $row->estimated_commission;
            }
            $orders[] = [
                'id' => $row->id,
                'external_order_id' => $row->external_order_id,
                'creator_username' => $row->creator_username ?: 'Kreator TikTok',
                'creator_profile_url' => $row->creatorProfileUrl(),
                'product_name' => $row->product_name ?: ('Produk #'.$row->product_id),
                'seller_sku' => $row->seller_sku,
                'content_type' => $row->contentTypeLabel(),
                'collaboration_type' => $row->collaboration_type ? strtoupper((string) $row->collaboration_type) : null,
                'order_status' => strtoupper((string) ($row->order_status ?: 'PROCESSING')),
                'is_cancelled' => $row->isCancelled(),
                'quantity' => (int) $row->quantity,
                'commission_percent' => $row->commissionPercent(),
                'gross_amount' => $canViewFinancials ? (int) $row->gross_amount : null,
                'estimated_commission' => $canViewFinancials ? (int) $row->estimated_commission : null,
                'actual_commission' => $canViewFinancials ? (int) $row->actual_commission : null,
                'ordered_at' => $row->ordered_at?->toIso8601String(),
            ];
        }

        $syncStatus = $this->sync->statusSummary();

        return [
            'ok' => true,
            'summary' => [
                'total_orders' => count($orderIds),
                'total_units' => $units,
                'gmv' => $canViewFinancials ? $gmv : null,
                'commission' => $canViewFinancials ? $commission : null,
            ],
            'orders' => $orders,
            'last_synced_at' => $syncStatus['last_synced_at'],
        ];
    }

    /**
     * Sinkronisasi pesanan affiliate terbaru langsung dari TikTok Shop (`POST /affiliate_seller/202410/orders/search`).
     *
     * @return array<string, mixed>
     */
    public function syncAffiliateOrders(?User $actor): array
    {
        $res = $this->sync->sync(daysBack: 30, force: true);
        if (($res['ok'] ?? false) && $actor !== null) {
            $this->activity->record(
                actor: $actor,
                module: 'Affiliate TikTok',
                message: 'Sinkronisasi pesanan affiliate TikTok Shop ('.((int) ($res['synced'] ?? 0)).' baris)',
                publicMessage: 'Menyinkronkan pesanan affiliate TikTok Shop',
                link: '/affiliates?platform=orders',
                action: 'affiliates.tiktok.orders.sync',
            );
        }

        return $res;
    }

    private function resolveCreatorOpenId(Channel $channel, string $normalizedHandle): ?string
    {
        if (Schema::hasTable('affiliate_submissions')) {
            $sub = AffiliateSubmission::query()
                ->whereRaw('LOWER(REPLACE(TRIM(COALESCE(tiktok_username, "")), "@", "")) = ?', [$normalizedHandle])
                ->whereNotNull('tiktok_creator_id')
                ->where('tiktok_creator_id', '!=', '')
                ->first(['tiktok_creator_id']);
            if ($sub !== null && trim((string) $sub->tiktok_creator_id) !== '') {
                return trim((string) $sub->tiktok_creator_id);
            }
        }

        $lookup = $this->tiktok->lookupMarketplaceCreator($channel, $normalizedHandle);
        if (($lookup['ok'] ?? false) && ($lookup['found'] ?? false) && is_array($lookup['creator'] ?? null)) {
            $id = trim((string) ($lookup['creator']['creator_open_id'] ?? $lookup['creator']['creator_user_id'] ?? ''));
            if ($id !== '') {
                return $id;
            }
        }

        return null;
    }

    /**
     * @return array<string, array{title: string, sku: string|null}>
     */
    private function listingProductSkuMap(Channel $channel): array
    {
        if (! Schema::hasTable('channel_listings')) {
            return [];
        }

        $map = [];
        $rows = ChannelListing::query()
            ->with('masterSku:id,sku,name')
            ->where('channel_id', $channel->id)
            ->whereNotNull('external_product_id')
            ->get(['external_product_id', 'external_sku', 'external_name', 'master_sku_id']);

        foreach ($rows as $row) {
            $pid = trim((string) $row->external_product_id);
            if ($pid === '' || isset($map[$pid])) {
                continue;
            }
            $map[$pid] = [
                'title' => trim((string) ($row->external_name ?: $row->masterSku?->name ?: 'Produk TikTok #'.$pid)),
                'sku' => $row->masterSku?->sku ?? ($row->external_sku ?: null),
            ];
        }

        return $map;
    }
}
