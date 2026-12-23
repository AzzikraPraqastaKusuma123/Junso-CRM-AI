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
 * - Open Collaboration (komisi terbuka produk JUNSO)
 * - Target Collaboration (kampanye undangan kreator terpilih)
 * - Sample Applications (tinjau, setujui, tolak sampel kreator)
 * - Creator Marketplace Discovery (cari kreator dan simpan ke CRM)
 * - Affiliate Inbox Chat (DM resmi dengan kreator TikTok)
 */
class TikTokAffiliatePlatformService
{
    public function __construct(
        private readonly TikTokShopAdapter $tiktok,
        private readonly TikTokAffiliateSyncService $sync,
        private readonly ActivityService $activity,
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
     * @return array<string, mixed>
     */
    public function listTargetCollaborations(): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'items' => []];
        }

        $res = $this->tiktok->fetchTargetCollaborations($channel);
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
    public function discoverCreators(string $keyword, ?int $minFollowers, bool $canViewFinancials): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'creators' => []];
        }

        $res = $this->tiktok->discoverMarketplaceCreators($channel, $keyword, $minFollowers);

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
     * @return array<string, mixed>
     */
    public function listConversations(string $status = 'ALL'): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'conversations' => []];
        }

        return $this->tiktok->fetchAffiliateConversations($channel, $status);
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
    public function listConversationMessages(string $conversationId): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message' => 'TikTok Shop belum terhubung ke Live API.', 'messages' => []];
        }

        return $this->tiktok->fetchAffiliateConversationMessages($channel, $conversationId);
    }

    /**
     * @return array<string, mixed>
     */
    public function sendMessage(string $conversationId, string $content, ?User $actor): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'scope_missing' => false, 'message_id' => null, 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        $res = $this->tiktok->sendAffiliateMessage($channel, $conversationId, $content);

        if ($res['ok']) {
            $this->activity->record(
                actor: $actor,
                module: 'Affiliate TikTok',
                message: 'Mengirim pesan balasan ke kreator di Inbox TikTok Affiliate',
                publicMessage: 'Mengirim pesan balasan ke kreator di Inbox TikTok Affiliate',
                link: '/affiliates?platform=inbox',
                action: 'affiliates.tiktok.inbox.send',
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
