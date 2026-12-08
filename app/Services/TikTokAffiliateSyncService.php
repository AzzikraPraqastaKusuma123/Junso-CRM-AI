<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\AffiliateSubmission;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\ContentPost;
use App\Models\CrmSetting;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\SyncLog;
use App\Models\SystemAlert;
use App\Models\TikTokAffiliateOrder;
use App\Services\Channels\TikTokShopAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Sinkronisasi & pencocokan otomatis order Affiliate TikTok Shop dengan data
 * pendaftar formulir `/f/affiliate-junso` berdasarkan `@username` TikTok.
 * Nol data dummy: seluruh angka ditarik dari TikTok Shop Affiliate Seller API.
 */
class TikTokAffiliateSyncService
{
    public const SETTING_LAST_SYNCED = 'tiktok_affiliate_last_synced_at';

    public const SETTING_SYNC_STATUS = 'tiktok_affiliate_sync_status';

    public const SETTING_SYNC_MESSAGE = 'tiktok_affiliate_sync_message';

    public const SETTING_SCOPE_MISSING = 'tiktok_affiliate_scope_missing';

    public const SETTING_MARKETPLACE_SCOPE_MISSING = 'tiktok_marketplace_scope_missing';

    public const SETTING_MARKETPLACE_MESSAGE = 'tiktok_marketplace_message';

    public function __construct(
        private readonly TikTokShopAdapter $tiktok,
        private readonly ?SystemAlertService $alerts = null,
    ) {}

    private function alerts(): SystemAlertService
    {
        return $this->alerts ?? app(SystemAlertService::class);
    }

    /**
     * @return array{ok: bool, synced: int, matched: int, scope_missing: bool, message: string, skipped?: bool}
     */
    public function sync(int $daysBack = 30, bool $force = false): array
    {
        if (! Schema::hasTable('tiktok_affiliate_orders')) {
            return [
                'ok' => false,
                'synced' => 0,
                'matched' => 0,
                'scope_missing' => false,
                'message' => 'Tabel tiktok_affiliate_orders belum dimigrasi.',
            ];
        }

        $channel = Channel::query()
            ->where('code', ChannelCode::TikTok->value)
            ->where('is_active', true)
            ->first();

        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            $msg = 'TikTok Shop belum terhubung ke Live API.';
            $this->saveStatus('disconnected', $msg, false);

            return [
                'ok' => false,
                'synced' => 0,
                'matched' => 0,
                'scope_missing' => false,
                'message' => $msg,
            ];
        }

        if (! $force && Cache::has('junso.tiktok_affiliate.recent')) {
            return [
                'ok' => CrmSetting::get(self::SETTING_SYNC_STATUS) === 'ok',
                'synced' => 0,
                'matched' => 0,
                'scope_missing' => CrmSetting::get(self::SETTING_SCOPE_MISSING) === '1',
                'message' => (string) (CrmSetting::get(self::SETTING_SYNC_MESSAGE) ?? 'Sinkronisasi baru saja berjalan.'),
                'skipped' => true,
            ];
        }

        $lock = Cache::lock('junso.tiktok_affiliate.lock', 30);
        if (! $lock->get()) {
            return [
                'ok' => true,
                'synced' => 0,
                'matched' => 0,
                'scope_missing' => CrmSetting::get(self::SETTING_SCOPE_MISSING) === '1',
                'message' => 'Sinkronisasi affiliate sedang berlangsung di latar belakang.',
                'skipped' => true,
            ];
        }

        try {
            $totalDays = max(1, min(365, $daysBack));
            $windowEnd = now();
            $targetStart = now()->subDays($totalDays);
            $allOrders = [];
            $seenKeys = [];
            $res = [
                'ok' => false,
                'scope_missing' => false,
                'message' => 'Tidak dapat menghubungi TikTok Shop Affiliate Seller API.',
                'orders' => [],
            ];
            $chunksTried = 0;

            while ($windowEnd->gt($targetStart) && $chunksTried < 5) {
                $chunkStart = $windowEnd->copy()->subDays(min(89, $totalDays));
                if ($chunkStart->lt($targetStart)) {
                    $chunkStart = $targetStart->copy();
                }

                $chunkRes = $this->tiktok->fetchAffiliateOrders($channel, $chunkStart, $windowEnd);
                $chunksTried++;

                if (! $chunkRes['ok']) {
                    if ($chunksTried === 1) {
                        $res = $chunkRes;
                    }
                    break;
                }

                $res = $chunkRes;
                foreach ($chunkRes['orders'] as $row) {
                    $dedup = ($row['external_order_id'] ?? '').'|'.($row['external_line_id'] ?? '');
                    if (! isset($seenKeys[$dedup])) {
                        $seenKeys[$dedup] = true;
                        $allOrders[] = $row;
                    }
                }

                $windowEnd = $chunkStart->copy();
                if ($totalDays <= 89) {
                    break;
                }
            }

            if ($res['ok']) {
                $res['orders'] = $allOrders;
                $res['message'] = count($allOrders) > 0
                    ? count($allOrders)." transaksi affiliate ({$totalDays} hari) berhasil ditarik dari TikTok Shop."
                    : "Terhubung ke TikTok Affiliate API (0 transaksi affiliate dalam {$totalDays} hari terakhir).";
            }

            if (! $res['ok']) {
                $status = $res['scope_missing'] ? 'scope_missing' : 'error';
                $alreadyKnown = $res['scope_missing'] && CrmSetting::get(self::SETTING_SYNC_STATUS) === 'scope_missing';
                $this->saveStatus($status, $res['message'], $res['scope_missing']);
                Cache::put('junso.tiktok_affiliate.recent', true, now()->addMinutes($res['scope_missing'] ? 60 : 3));

                // Izin yang sama belum aktif: jangan menumpuk log gagal identik setiap kali dicek.
                if (! $alreadyKnown) {
                    SyncLog::query()->create([
                        'channel_id' => $channel->id,
                        'direction' => 'inbound',
                        'topic' => 'affiliate.orders_sync',
                        'external_id' => 'tiktok',
                        'status' => 'failed',
                        'message' => $res['message'],
                        'payload' => [
                            'scope_missing' => $res['scope_missing'],
                            'raw_code' => $res['raw_code'] ?? null,
                            'raw_message' => $res['raw_message'] ?? null,
                        ],
                        'created_at' => now(),
                    ]);
                }

                $this->alerts()->report(
                    code: 'tiktok.affiliate_sync_failed',
                    title: $res['scope_missing']
                        ? 'Izin API TikTok Affiliate (Scope 733764) belum aktif'
                        : 'Sinkron TikTok Affiliate API gagal',
                    message: $res['message'],
                    channel: $channel,
                    severity: $res['scope_missing'] ? SystemAlert::SEVERITY_WARNING : SystemAlert::SEVERITY_CRITICAL,
                    actionHint: $res['scope_missing']
                        ? 'Aktifkan Scope 733764 di TikTok Partner Center → Publish changes → Sambungkan Ulang Akun TikTok Shop di Toko Online.'
                        : 'Periksa koneksi internet/token TikTok Shop lalu klik Refresh API.',
                    actionUrl: '/channels',
                );

                return [
                    'ok' => false,
                    'synced' => 0,
                    'matched' => 0,
                    'scope_missing' => $res['scope_missing'],
                    'message' => $res['message'],
                ];
            }

            // Siapkan lookup handle -> submission_id dan product/sku -> master_sku_id.
            $submissionMap = $this->buildSubmissionHandleMap();
            $listingSkuMap = ChannelListing::query()
                ->where('channel_id', $channel->id)
                ->whereNotNull('master_sku_id')
                ->get(['external_product_id', 'external_variant_id', 'external_sku', 'master_sku_id']);

            $byExtSku = [];
            $byExtProd = [];
            foreach ($listingSkuMap as $l) {
                if ($l->external_variant_id) {
                    $byExtSku[(string) $l->external_variant_id] = $l->master_sku_id;
                }
                if ($l->external_sku) {
                    $byExtSku[(string) $l->external_sku] = $l->master_sku_id;
                }
                if ($l->external_product_id) {
                    $byExtProd[(string) $l->external_product_id] = $l->master_sku_id;
                }
            }
            $bySellerSku = MasterSku::query()->pluck('id', 'sku')->all();

            $synced = 0;
            $matched = 0;

            foreach ($res['orders'] as $row) {
                $normalized = TikTokAffiliateOrder::normalizeHandle($row['creator_username'] ?? null);
                $submissionId = $normalized !== null ? ($submissionMap[$normalized] ?? null) : null;
                if ($submissionId !== null) {
                    $matched++;
                }

                $masterSkuId = null;
                if (! empty($row['sku_id']) && isset($byExtSku[(string) $row['sku_id']])) {
                    $masterSkuId = $byExtSku[(string) $row['sku_id']];
                } elseif (! empty($row['seller_sku']) && isset($bySellerSku[(string) $row['seller_sku']])) {
                    $masterSkuId = $bySellerSku[(string) $row['seller_sku']];
                } elseif (! empty($row['product_id']) && isset($byExtProd[(string) $row['product_id']])) {
                    $masterSkuId = $byExtProd[(string) $row['product_id']];
                }

                TikTokAffiliateOrder::query()->updateOrCreate(
                    [
                        'channel_id' => $channel->id,
                        'external_order_id' => (string) $row['external_order_id'],
                        'external_line_id' => (string) $row['external_line_id'],
                    ],
                    [
                        'affiliate_submission_id' => $submissionId,
                        'master_sku_id' => $masterSkuId,
                        'creator_username' => $row['creator_username'],
                        'creator_username_normalized' => $normalized,
                        'creator_open_id' => $row['creator_open_id'],
                        'product_id' => $row['product_id'],
                        'product_name' => $row['product_name'] ?: null,
                        'sku_id' => $row['sku_id'],
                        'seller_sku' => $row['seller_sku'],
                        'content_type' => $row['content_type'] ?: null,
                        'content_id' => $row['content_id'],
                        'collaboration_type' => $row['collaboration_type'] ?: null,
                        'order_status' => $row['order_status'] ?: 'UNKNOWN',
                        'quantity' => (int) ($row['quantity'] ?? 1),
                        'gross_amount' => (int) ($row['gross_amount'] ?? 0),
                        'commission_rate_bps' => (int) ($row['commission_rate_bps'] ?? 0),
                        'estimated_commission' => (int) ($row['estimated_commission'] ?? 0),
                        'actual_commission' => (int) ($row['actual_commission'] ?? 0),
                        'ordered_at' => $row['ordered_at'] ?? now(),
                        'raw_payload' => $row['raw_payload'] ?? null,
                    ]
                );
                $synced++;
            }

            $msg = $res['message'];
            $this->saveStatus('ok', $msg, false);
            $this->alerts()->resolveByCode('tiktok.affiliate_sync_failed', $channel, 'Sinkron TikTok Affiliate API kembali normal.');
            Cache::put('junso.tiktok_affiliate.recent', true, now()->addMinutes(3));

            SyncLog::query()->create([
                'channel_id' => $channel->id,
                'direction' => 'inbound',
                'topic' => 'affiliate.orders_sync',
                'external_id' => 'tiktok',
                'status' => 'success',
                'message' => $msg,
                'payload' => ['synced' => $synced, 'matched' => $matched],
                'created_at' => now(),
            ]);

            return [
                'ok' => true,
                'synced' => $synced,
                'matched' => $matched,
                'scope_missing' => false,
                'message' => $msg,
            ];
        } catch (Throwable $e) {
            $this->saveStatus('error', $e->getMessage(), false);
            $this->alerts()->report(
                code: 'tiktok.affiliate_sync_failed',
                title: 'Sinkron TikTok Affiliate API mengalami error',
                message: $e->getMessage(),
                channel: $channel,
                severity: SystemAlert::SEVERITY_CRITICAL,
                actionHint: 'Periksa log sinkronisasi dan uji koneksi TikTok Shop di menu Toko Online.',
                actionUrl: '/channels',
            );

            return [
                'ok' => false,
                'synced' => 0,
                'matched' => 0,
                'scope_missing' => false,
                'message' => $e->getMessage(),
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Tautkan ulang order affiliate TikTok ketika anggota baru mendaftar atau username TikTok diubah.
     */
    public function relinkSubmission(AffiliateSubmission $submission): int
    {
        if (! Schema::hasTable('tiktok_affiliate_orders')) {
            return 0;
        }

        $handle = TikTokAffiliateOrder::normalizeHandle($submission->tiktok_username);

        // Lepaskan tautan lama jika handle berubah.
        TikTokAffiliateOrder::query()
            ->where('affiliate_submission_id', $submission->id)
            ->when($handle !== null, fn ($q) => $q->where('creator_username_normalized', '!=', $handle))
            ->update(['affiliate_submission_id' => null]);

        if ($handle === null) {
            return 0;
        }

        return TikTokAffiliateOrder::query()
            ->where('creator_username_normalized', $handle)
            ->update(['affiliate_submission_id' => $submission->id]);
    }

    /**
     * Cek & verifikasi akun TikTok anggota affiliate (validitas akun, foto profil,
     * followers, dan rata-rata viewers video/LIVE) via TikTok Creator Marketplace API.
     *
     * @return array{ok: bool, status: string, message: string}
     */
    public function verifySubmissionCreator(AffiliateSubmission $submission, bool $force = false): array
    {
        if (! Schema::hasColumn('affiliate_submissions', 'tiktok_verify_status')) {
            return ['ok' => false, 'status' => 'error', 'message' => 'Kolom verifikasi TikTok belum dimigrasi.'];
        }

        $handle = TikTokAffiliateOrder::normalizeHandle($submission->tiktok_username);
        if ($handle === null) {
            $submission->update([
                'tiktok_verify_status' => 'no_handle',
                'tiktok_creator_id' => null,
                'tiktok_nickname' => null,
                'tiktok_avatar_url' => null,
                'tiktok_creator_level' => null,
                'tiktok_followers' => null,
                'tiktok_avg_video_views' => null,
                'tiktok_avg_live_views' => null,
                'tiktok_creator_gmv' => null,
                'tiktok_verify_note' => 'Pendaftar belum mencantumkan username akun TikTok.',
                'tiktok_verified_at' => now(),
            ]);

            return ['ok' => true, 'status' => 'no_handle', 'message' => 'Pendaftar belum memiliki akun TikTok.'];
        }

        $channel = Channel::query()
            ->where('code', ChannelCode::TikTok->value)
            ->where('is_active', true)
            ->first();

        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            $submission->update([
                'tiktok_verify_status' => 'pending',
                'tiktok_verify_note' => 'Menunggu TikTok Shop terhubung ke Live API.',
            ]);

            return ['ok' => false, 'status' => 'pending', 'message' => 'TikTok Shop belum terhubung ke Live API.'];
        }

        if (! $force && $submission->tiktok_verified_at !== null && $submission->tiktok_verified_at->gt(now()->subHours(6))) {
            return [
                'ok' => $submission->tiktok_verify_status === 'verified',
                'status' => (string) $submission->tiktok_verify_status,
                'message' => (string) ($submission->tiktok_verify_note ?? 'Baru saja diperiksa.'),
            ];
        }

        $res = $this->tiktok->lookupMarketplaceCreator($channel, $handle);

        if ($res['status'] === 'verified' && is_array($res['creator'])) {
            $c = $res['creator'];
            CrmSetting::set(self::SETTING_MARKETPLACE_SCOPE_MISSING, '0');
            CrmSetting::set(self::SETTING_MARKETPLACE_MESSAGE, 'Verifikasi akun Creator Marketplace TikTok aktif.');
            $this->alerts()->resolveByCode('tiktok.creator_marketplace_failed', $channel, 'TikTok Creator Marketplace API aktif kembali.');

            $submission->update([
                'tiktok_verify_status' => 'verified',
                'tiktok_creator_id' => $c['creator_user_id'] ?: null,
                'tiktok_nickname' => $c['nickname'],
                'tiktok_avatar_url' => $c['avatar_url'],
                'tiktok_creator_level' => $c['creator_level'],
                'tiktok_followers' => $c['followers'],
                'tiktok_avg_video_views' => $c['avg_video_views'],
                'tiktok_avg_live_views' => $c['avg_live_views'],
                'tiktok_creator_gmv' => $c['gmv'],
                'tiktok_verify_note' => $res['message'],
                'tiktok_verified_at' => now(),
            ]);

            return ['ok' => true, 'status' => 'verified', 'message' => $res['message']];
        }

        if ($res['status'] === 'scope_missing') {
            CrmSetting::set(self::SETTING_MARKETPLACE_SCOPE_MISSING, '1');
            CrmSetting::set(self::SETTING_MARKETPLACE_MESSAGE, mb_substr($res['message'], 0, 500));
            $this->alerts()->report(
                code: 'tiktok.creator_marketplace_failed',
                title: 'Izin TikTok Creator Marketplace (Scope 925572) belum aktif',
                message: $res['message'],
                channel: $channel,
                severity: SystemAlert::SEVERITY_WARNING,
                actionHint: 'Aktifkan Read Creator Marketplace (925572) di Partner Center lalu Sambungkan Ulang di Toko Online.',
                actionUrl: '/channels',
            );
        } elseif ($res['status'] === 'not_found') {
            CrmSetting::set(self::SETTING_MARKETPLACE_SCOPE_MISSING, '0');
            CrmSetting::set(self::SETTING_MARKETPLACE_MESSAGE, 'Creator Marketplace API TikTok aktif.');
            $this->alerts()->resolveByCode('tiktok.creator_marketplace_failed', $channel, 'TikTok Creator Marketplace API aktif.');
        }

        // Jika kena rate limit sementara (code 36009002) pada akun yang sudah terverifikasi sebelumnya,
        // jangan menimpa status verified dan data followers yang sudah valid.
        $isRateLimit = $res['status'] === 'error'
            && (str_contains((string) $res['message'], '36009002') || str_contains(strtolower((string) $res['message']), 'too many requests'));

        if ($isRateLimit && $submission->tiktok_verify_status === 'verified' && $submission->tiktok_followers !== null) {
            return ['ok' => false, 'status' => 'verified', 'message' => 'Batas kecepatan TikTok API sementara tercapai; data followers tersimpan dipertahankan.'];
        }

        $submission->update([
            'tiktok_verify_status' => $res['status'],
            'tiktok_verify_note' => mb_substr($res['message'], 0, 255),
            'tiktok_verified_at' => now(),
        ]);

        return ['ok' => $res['ok'], 'status' => $res['status'], 'message' => $res['message']];
    }

    /**
     * Verifikasi otomatis batch pendaftar yang belum dicek atau datanya sudah lebih dari 24 jam.
     *
     * @return array{checked: int, verified: int, not_found: int, scope_missing: bool}
     */
    public function verifyPendingSubmissions(int $limit = 15, bool $force = false): array
    {
        if (! Schema::hasColumn('affiliate_submissions', 'tiktok_verify_status')) {
            return ['checked' => 0, 'verified' => 0, 'not_found' => 0, 'scope_missing' => false];
        }

        $query = AffiliateSubmission::query()
            ->whereNotNull('tiktok_username')
            ->where('tiktok_username', '!=', '');

        if (! $force) {
            $query->where(function ($q): void {
                $q->whereIn('tiktok_verify_status', ['pending', 'error'])
                    ->orWhereNull('tiktok_verified_at')
                    ->orWhereNull('tiktok_followers')
                    ->orWhere('tiktok_verified_at', '<', now()->subDay());
            });
        }

        $rows = $query->latest('id')->limit($limit)->get();
        $checked = 0;
        $verified = 0;
        $notFound = 0;
        $scopeMissing = false;

        foreach ($rows as $idx => $row) {
            if ($idx > 0 && ! app()->runningUnitTests()) {
                usleep(400_000);
            }
            $res = $this->verifySubmissionCreator($row, $force);
            $checked++;
            if ($res['status'] === 'verified') {
                $verified++;
            } elseif ($res['status'] === 'not_found') {
                $notFound++;
            } elseif ($res['status'] === 'scope_missing') {
                $scopeMissing = true;
                break;
            }
        }

        return [
            'checked' => $checked,
            'verified' => $verified,
            'not_found' => $notFound,
            'scope_missing' => $scopeMissing,
        ];
    }

    /**
     * Uji langsung koneksi Creator Marketplace API (Scope 925572) memakai 1 kreator terdeteksi
     * ketika belum ada anggota terdaftar, sehingga status chip langsung akurat.
     *
     * @return array{ok: bool, status: string, message: string}
     */
    public function probeMarketplaceAccess(): array
    {
        $channel = Channel::query()
            ->where('code', ChannelCode::TikTok->value)
            ->where('is_active', true)
            ->first();

        if ($channel === null || ! $this->tiktok->isConfigured($channel)) {
            return ['ok' => false, 'status' => 'disconnected', 'message' => 'TikTok Shop belum terhubung.'];
        }

        $detected = $this->analyticsAffiliateCreators(false)['creators'];
        $sampleHandle = isset($detected[0]['handle']) ? (string) $detected[0]['handle'] : 'junsoofficial';
        $res = $this->tiktok->lookupMarketplaceCreator($channel, $sampleHandle);

        if ($res['status'] === 'verified' || $res['status'] === 'not_found') {
            CrmSetting::set(self::SETTING_MARKETPLACE_SCOPE_MISSING, '0');
            CrmSetting::set(self::SETTING_MARKETPLACE_MESSAGE, 'Creator Marketplace API TikTok aktif.');

            return ['ok' => true, 'status' => $res['status'], 'message' => 'Creator Marketplace API TikTok aktif.'];
        }

        if ($res['status'] === 'scope_missing') {
            CrmSetting::set(self::SETTING_MARKETPLACE_SCOPE_MISSING, '1');
            CrmSetting::set(self::SETTING_MARKETPLACE_MESSAGE, mb_substr($res['message'], 0, 500));
        } else {
            SyncLog::query()->create([
                'channel_id' => $channel->id,
                'direction' => 'inbound',
                'topic' => 'affiliate.marketplace_probe',
                'external_id' => $sampleHandle,
                'status' => 'failed',
                'message' => mb_substr($res['message'], 0, 500),
                'payload' => ['status' => $res['status'], 'handle' => $sampleHandle],
                'created_at' => now(),
            ]);
        }

        return ['ok' => false, 'status' => $res['status'], 'message' => $res['message']];
    }

    /**
     * Status koneksi & sinkronisasi terakhir TikTok Affiliate Seller API.
     *
     * @return array{
     *   tiktok_connected: bool,
     *   shop_name: string|null,
     *   sync_status: string,
     *   sync_message: string,
     *   scope_missing: bool,
     *   last_synced_at: string|null
     * }
     */
    public function statusSummary(): array
    {
        $channel = Channel::query()
            ->where('code', ChannelCode::TikTok->value)
            ->where('is_active', true)
            ->first();

        $connected = $channel !== null && $this->tiktok->isConfigured($channel);
        $status = (string) (CrmSetting::get(self::SETTING_SYNC_STATUS) ?? ($connected ? 'pending' : 'disconnected'));
        $message = (string) (CrmSetting::get(self::SETTING_SYNC_MESSAGE) ?? (
            $connected
                ? 'Terhubung ke TikTok Shop. Sinkronisasi affiliate berjalan otomatis di latar belakang.'
                : 'TikTok Shop belum tersambung di menu Toko Online.'
        ));
        $scopeMissing = CrmSetting::get(self::SETTING_SCOPE_MISSING) === '1';
        $lastSynced = CrmSetting::get(self::SETTING_LAST_SYNCED);

        $analyticsSummary = $this->analyticsAffiliateCreators(false);
        $creds = is_array($channel?->credentials) ? $channel->credentials : [];
        $grantedScopes = isset($creds['granted_scopes']) && is_array($creds['granted_scopes'])
            ? array_values(array_map('strval', $creds['granted_scopes']))
            : [];

        return [
            'tiktok_connected' => $connected,
            'analytics_connected' => $connected && ($analyticsSummary['totals']['analytics_creators_count'] > 0 || $analyticsSummary['totals']['analytics_videos_count'] > 0),
            'analytics_creators_count' => $analyticsSummary['totals']['analytics_creators_count'],
            'analytics_videos_count' => $analyticsSummary['totals']['analytics_videos_count'],
            'shop_name' => $channel?->shop_name,
            'sync_status' => $status,
            'sync_message' => $message,
            'scope_missing' => $scopeMissing,
            'marketplace_scope_missing' => CrmSetting::get(self::SETTING_MARKETPLACE_SCOPE_MISSING) === '1',
            'marketplace_granted' => in_array('seller.creator_marketplace.read', $grantedScopes, true),
            'marketplace_message' => (string) (CrmSetting::get(self::SETTING_MARKETPLACE_MESSAGE) ?? ''),
            'last_synced_at' => $lastSynced ? (string) $lastSynced : null,
            'token_expires_at' => $channel?->token_expires_at?->toIso8601String(),
            'granted_scopes' => $grantedScopes,
        ];
    }

    /**
     * Impor satu kreator affiliate asli yang terdeteksi dari TikTok Shop Analytics API
     * ke daftar anggota `affiliate_submissions` (idempoten, nol duplikat).
     *
     * @return array{ok: bool, created: bool, submission: AffiliateSubmission|null, message: string}
     */
    public function importDetectedCreator(string $rawHandle, AffiliateFormService $formService): array
    {
        $norm = TikTokAffiliateOrder::normalizeHandle($rawHandle);
        if ($norm === null) {
            return ['ok' => false, 'created' => false, 'submission' => null, 'message' => 'Handle TikTok tidak valid.'];
        }

        $existingMap = $this->buildSubmissionHandleMap();
        if (isset($existingMap[$norm])) {
            $existing = AffiliateSubmission::query()->find($existingMap[$norm]);

            return [
                'ok' => true,
                'created' => false,
                'submission' => $existing,
                'message' => "@{$norm} sudah terdaftar di daftar Anggota Affiliate.",
            ];
        }

        $form = $formService->ensureDefaultForm();
        $submission = AffiliateSubmission::query()->create([
            'affiliate_form_id' => $form->id,
            'full_name' => '@'.$norm,
            'tiktok_username' => '@'.$norm,
            'tiktok_verify_status' => 'verified',
            'tiktok_verify_note' => 'Terdeteksi aktif mempromosikan produk JUNSO di TikTok Shop Analytics API.',
            'tiktok_verified_at' => now(),
            'consent_agreed' => true,
            'answers' => [
                'full_name' => '@'.$norm,
                'tiktok_username' => '@'.$norm,
                'source' => 'tiktok_shop_analytics_api',
            ],
            'status' => 'aktif',
            'internal_notes' => 'Diimpor otomatis dari kreator video affiliate TikTok Shop (data asli API).',
            'submitted_at' => now(),
        ]);

        $this->relinkSubmission($submission);

        return [
            'ok' => true,
            'created' => true,
            'submission' => $submission,
            'message' => "Kreator @{$norm} berhasil dimasukkan ke Anggota Affiliate Aktif.",
        ];
    }

    /**
     * Deteksi seluruh kreator affiliate asli yang sudah mempromosikan produk JUNSO
     * melalui video TikTok Shop Analytics (`content_posts` non-akun resmi toko).
     *
     * @return array{
     *   totals: array{analytics_creators_count: int, analytics_videos_count: int, analytics_views_total: int, analytics_likes_total: int},
     *   creators: list<array<string, mixed>>,
     *   per_submission_videos: array<int, array{videos_count: int, video_views: int, video_likes: int, video_comments: int, video_shares: int}>
     * }
     */
    public function analyticsAffiliateCreators(bool $canViewFinancials): array
    {
        $empty = [
            'totals' => [
                'analytics_creators_count' => 0,
                'analytics_videos_count' => 0,
                'analytics_views_total' => 0,
                'analytics_likes_total' => 0,
            ],
            'creators' => [],
            'per_submission_videos' => [],
        ];

        if (! Schema::hasTable('content_posts')) {
            return $empty;
        }

        $officialHandles = ['junsoofficial'];
        $extraOfficial = trim((string) (CrmSetting::get('tiktok_official_handles') ?? ''));
        if ($extraOfficial !== '') {
            foreach (explode(',', $extraOfficial) as $part) {
                $h = TikTokAffiliateOrder::normalizeHandle($part);
                if ($h !== null) {
                    $officialHandles[] = $h;
                }
            }
        }
        $officialSet = array_flip(array_unique($officialHandles));

        $submissionMap = $this->buildSubmissionHandleMap();
        $submissionNames = $submissionMap !== []
            ? AffiliateSubmission::query()->whereIn('id', array_values($submissionMap))->pluck('full_name', 'id')->all()
            : [];

        $posts = ContentPost::query()
            ->where('platform', 'tiktok')
            ->where('source', 'api')
            ->orderByDesc('posted_at')
            ->get(['id', 'title', 'url', 'posted_at', 'views', 'likes', 'comments', 'shares', 'orders_count', 'units_sold', 'gmv']);

        $grouped = [];
        $perSubVideos = [];
        $totalVideos = 0;
        $totalViews = 0;
        $totalLikes = 0;

        $ensureCreator = function (string $norm) use (&$grouped, $submissionMap, $submissionNames): void {
            if (! isset($grouped[$norm])) {
                $sid = $submissionMap[$norm] ?? null;
                $grouped[$norm] = [
                    'handle' => '@'.$norm,
                    'handle_normalized' => $norm,
                    'profile_url' => 'https://www.tiktok.com/@'.$norm,
                    'videos_count' => 0,
                    'lives_count' => 0,
                    'views_total' => 0,
                    'likes_total' => 0,
                    'comments_total' => 0,
                    'shares_total' => 0,
                    'orders_count' => 0,
                    'units_sold' => 0,
                    'gmv' => 0,
                    'latest_posted_at' => null,
                    'matched_submission_id' => $sid,
                    'matched_affiliate_name' => $sid !== null ? ($submissionNames[$sid] ?? null) : null,
                    'latest_videos' => [],
                ];
            }
        };

        foreach ($posts as $p) {
            if (! $p->url || preg_match('/tiktok\.com\/@([A-Za-z0-9._]+)/i', (string) $p->url, $m) !== 1) {
                continue;
            }
            $norm = strtolower($m[1]);
            if (isset($officialSet[$norm])) {
                continue;
            }

            $totalVideos++;
            $totalViews += (int) $p->views;
            $totalLikes += (int) $p->likes;

            $ensureCreator($norm);

            $grouped[$norm]['videos_count']++;
            $grouped[$norm]['views_total'] += (int) $p->views;
            $grouped[$norm]['likes_total'] += (int) $p->likes;
            $grouped[$norm]['comments_total'] += (int) $p->comments;
            $grouped[$norm]['shares_total'] += (int) $p->shares;
            $grouped[$norm]['orders_count'] += (int) $p->orders_count;
            $grouped[$norm]['units_sold'] += (int) $p->units_sold;
            $grouped[$norm]['gmv'] += (int) $p->gmv;

            $ts = $p->posted_at?->toIso8601String();
            if ($ts !== null && ($grouped[$norm]['latest_posted_at'] === null || $ts > $grouped[$norm]['latest_posted_at'])) {
                $grouped[$norm]['latest_posted_at'] = $ts;
            }

            if (count($grouped[$norm]['latest_videos']) < 3) {
                $grouped[$norm]['latest_videos'][] = [
                    'id' => $p->id,
                    'title' => (string) $p->title,
                    'url' => $p->url,
                    'posted_at' => $ts,
                    'views' => (int) $p->views,
                    'likes' => (int) $p->likes,
                    'comments' => (int) $p->comments,
                    'shares' => (int) $p->shares,
                ];
            }

            if (isset($submissionMap[$norm])) {
                $sid = $submissionMap[$norm];
                if (! isset($perSubVideos[$sid])) {
                    $perSubVideos[$sid] = [
                        'videos_count' => 0,
                        'video_views' => 0,
                        'video_likes' => 0,
                        'video_comments' => 0,
                        'video_shares' => 0,
                    ];
                }
                $perSubVideos[$sid]['videos_count']++;
                $perSubVideos[$sid]['video_views'] += (int) $p->views;
                $perSubVideos[$sid]['video_likes'] += (int) $p->likes;
                $perSubVideos[$sid]['video_comments'] += (int) $p->comments;
                $perSubVideos[$sid]['video_shares'] += (int) $p->shares;
            }
        }

        // Sertakan juga kreator affiliate yang melakukan TikTok LIVE mempromosikan produk JUNSO (non-akun resmi toko).
        if (Schema::hasTable('live_sessions')) {
            $affiliateLives = LiveSession::query()
                ->where('platform', 'tiktok')
                ->where('source', 'api')
                ->orderByDesc('started_at')
                ->get(['id', 'host_name', 'title', 'live_url', 'started_at', 'views_total', 'likes_count', 'comments_count', 'shares_count', 'orders_count', 'units_sold', 'gmv']);

            foreach ($affiliateLives as $ls) {
                $norm = null;
                if ($ls->live_url && preg_match('/tiktok\.com\/@([A-Za-z0-9._]+)/i', (string) $ls->live_url, $lm) === 1) {
                    $norm = strtolower($lm[1]);
                } else {
                    $norm = TikTokAffiliateOrder::normalizeHandle($ls->host_name);
                }
                if ($norm === null || $norm === 'hosttiktok' || isset($officialSet[$norm])) {
                    continue;
                }

                $ensureCreator($norm);
                $grouped[$norm]['lives_count']++;
                $grouped[$norm]['views_total'] += (int) $ls->views_total;
                $grouped[$norm]['likes_total'] += (int) $ls->likes_count;
                $grouped[$norm]['comments_total'] += (int) $ls->comments_count;
                $grouped[$norm]['shares_total'] += (int) $ls->shares_count;
                $grouped[$norm]['orders_count'] += (int) $ls->orders_count;
                $grouped[$norm]['units_sold'] += (int) $ls->units_sold;
                $grouped[$norm]['gmv'] += (int) $ls->gmv;

                $totalViews += (int) $ls->views_total;
                $totalLikes += (int) $ls->likes_count;

                $ts = $ls->started_at?->toIso8601String();
                if ($ts !== null && ($grouped[$norm]['latest_posted_at'] === null || $ts > $grouped[$norm]['latest_posted_at'])) {
                    $grouped[$norm]['latest_posted_at'] = $ts;
                }
            }
        }

        $creators = collect($grouped)
            ->sortByDesc('views_total')
            ->values()
            ->map(fn (array $row): array => [
                ...$row,
                'gmv' => $canViewFinancials ? $row['gmv'] : null,
            ])
            ->all();

        return [
            'totals' => [
                'analytics_creators_count' => count($creators),
                'analytics_videos_count' => $totalVideos,
                'analytics_views_total' => $totalViews,
                'analytics_likes_total' => $totalLikes,
            ],
            'creators' => $creators,
            'per_submission_videos' => $perSubVideos,
        ];
    }

    /**
     * Ringkasan performa affiliate asli dari `tiktok_affiliate_orders`.
     * Angka Rupiah (GMV & Komisi) HANYA disertakan bila `$canViewFinancials === true` (khusus Owner).
     *
     * @return array{
     *   totals: array<string, int|null>,
     *   per_submission: array<int, array<string, mixed>>,
     *   unregistered_creators: list<array<string, mixed>>,
     *   recent_orders: list<array<string, mixed>>
     * }
     */
    public function performanceSnapshot(bool $canViewFinancials): array
    {
        $analyticsCreators = $this->analyticsAffiliateCreators($canViewFinancials);

        if (! Schema::hasTable('tiktok_affiliate_orders')) {
            return [
                'totals' => [
                    'orders_count' => 0,
                    'units_sold' => 0,
                    'matched_creators' => 0,
                    'unregistered_creators' => 0,
                    'video_orders' => 0,
                    'live_orders' => 0,
                    'showcase_orders' => 0,
                    'gmv' => $canViewFinancials ? 0 : null,
                    'estimated_commission' => $canViewFinancials ? 0 : null,
                    'actual_commission' => $canViewFinancials ? 0 : null,
                    ...$analyticsCreators['totals'],
                ],
                'per_submission' => [],
                'unregistered_creators' => [],
                'recent_orders' => [],
                'analytics_creators' => $analyticsCreators['creators'],
            ];
        }

        $orders = TikTokAffiliateOrder::query()
            ->with(['masterSku:id,sku,name', 'affiliateSubmission:id,full_name,tiktok_username'])
            ->latest('ordered_at')
            ->latest('id')
            ->get();

        $validOrderIds = [];
        $totalUnits = 0;
        $videoOrders = 0;
        $liveOrders = 0;
        $showcaseOrders = 0;
        $totalGmv = 0;
        $totalEstComm = 0;
        $totalActComm = 0;

        $perSubmission = [];
        $unregistered = [];

        foreach ($orders as $o) {
            if ($o->isCancelled()) {
                continue;
            }

            $validOrderIds[$o->external_order_id] = true;
            $totalUnits += $o->quantity;
            $totalGmv += $o->gross_amount;
            $totalEstComm += $o->estimated_commission;
            $totalActComm += $o->actual_commission;

            $ct = strtoupper((string) $o->content_type);
            $isVideo = in_array($ct, ['VIDEO', 'SHORT_VIDEO'], true);
            $isLive = in_array($ct, ['LIVE', 'LIVESTREAM'], true);
            $isShowcase = in_array($ct, ['SHOWCASE', 'PRODUCT_CARD', 'SHOP_TAB'], true);

            if ($isVideo) {
                $videoOrders++;
            } elseif ($isLive) {
                $liveOrders++;
            } elseif ($isShowcase) {
                $showcaseOrders++;
            }

            $commValue = $o->actual_commission > 0 ? $o->actual_commission : $o->estimated_commission;

            if ($o->affiliate_submission_id !== null) {
                $sid = (int) $o->affiliate_submission_id;
                if (! isset($perSubmission[$sid])) {
                    $perSubmission[$sid] = [
                        'order_ids' => [],
                        'orders_count' => 0,
                        'units_sold' => 0,
                        'video_orders' => 0,
                        'live_orders' => 0,
                        'showcase_orders' => 0,
                        'last_order_at' => null,
                        'gmv' => 0,
                        'commission' => 0,
                    ];
                }
                $perSubmission[$sid]['order_ids'][$o->external_order_id] = true;
                $perSubmission[$sid]['orders_count'] = count($perSubmission[$sid]['order_ids']);
                $perSubmission[$sid]['units_sold'] += $o->quantity;
                if ($isVideo) {
                    $perSubmission[$sid]['video_orders']++;
                } elseif ($isLive) {
                    $perSubmission[$sid]['live_orders']++;
                } elseif ($isShowcase) {
                    $perSubmission[$sid]['showcase_orders']++;
                }
                $perSubmission[$sid]['gmv'] += $o->gross_amount;
                $perSubmission[$sid]['commission'] += $commValue;
                $ts = $o->ordered_at?->toIso8601String();
                if ($ts !== null && ($perSubmission[$sid]['last_order_at'] === null || $ts > $perSubmission[$sid]['last_order_at'])) {
                    $perSubmission[$sid]['last_order_at'] = $ts;
                }
            } elseif ($o->creator_username_normalized !== null) {
                $handle = $o->creator_username_normalized;
                if (! isset($unregistered[$handle])) {
                    $unregistered[$handle] = [
                        'handle' => '@'.$handle,
                        'profile_url' => $o->creatorProfileUrl(),
                        'order_ids' => [],
                        'orders_count' => 0,
                        'units_sold' => 0,
                        'last_order_at' => null,
                        'gmv' => 0,
                        'commission' => 0,
                    ];
                }
                $unregistered[$handle]['order_ids'][$o->external_order_id] = true;
                $unregistered[$handle]['orders_count'] = count($unregistered[$handle]['order_ids']);
                $unregistered[$handle]['units_sold'] += $o->quantity;
                $unregistered[$handle]['gmv'] += $o->gross_amount;
                $unregistered[$handle]['commission'] += $commValue;
                $ts = $o->ordered_at?->toIso8601String();
                if ($ts !== null && ($unregistered[$handle]['last_order_at'] === null || $ts > $unregistered[$handle]['last_order_at'])) {
                    $unregistered[$handle]['last_order_at'] = $ts;
                }
            }
        }

        // Bersihkan field sementara & terapkan batas RBAC (nol Rupiah untuk non-Owner),
        // sekaligus gabungkan performa video affiliate dari TikTok Shop Analytics API.
        $cleanPerSubmission = [];
        $allSubIds = array_unique(array_merge(
            array_keys($perSubmission),
            array_keys($analyticsCreators['per_submission_videos'])
        ));
        foreach ($allSubIds as $sid) {
            $row = $perSubmission[$sid] ?? [
                'orders_count' => 0,
                'units_sold' => 0,
                'video_orders' => 0,
                'live_orders' => 0,
                'showcase_orders' => 0,
                'last_order_at' => null,
                'gmv' => 0,
                'commission' => 0,
            ];
            $vid = $analyticsCreators['per_submission_videos'][$sid] ?? [
                'videos_count' => 0,
                'video_views' => 0,
                'video_likes' => 0,
                'video_comments' => 0,
                'video_shares' => 0,
            ];
            $cleanPerSubmission[$sid] = [
                'orders_count' => $row['orders_count'],
                'units_sold' => $row['units_sold'],
                'video_orders' => $row['video_orders'],
                'live_orders' => $row['live_orders'],
                'showcase_orders' => $row['showcase_orders'],
                'last_order_at' => $row['last_order_at'],
                'gmv' => $canViewFinancials ? $row['gmv'] : null,
                'commission' => $canViewFinancials ? $row['commission'] : null,
                'videos_count' => $vid['videos_count'],
                'video_views' => $vid['video_views'],
                'video_likes' => $vid['video_likes'],
            ];
        }

        $cleanUnregistered = collect($unregistered)
            ->sortByDesc('orders_count')
            ->values()
            ->take(15)
            ->map(fn (array $row): array => [
                'handle' => $row['handle'],
                'profile_url' => $row['profile_url'],
                'orders_count' => $row['orders_count'],
                'units_sold' => $row['units_sold'],
                'last_order_at' => $row['last_order_at'],
                'gmv' => $canViewFinancials ? $row['gmv'] : null,
                'commission' => $canViewFinancials ? $row['commission'] : null,
            ])
            ->all();

        $recentOrders = $orders->take(20)->map(function (TikTokAffiliateOrder $o) use ($canViewFinancials): array {
            $comm = $o->actual_commission > 0 ? $o->actual_commission : $o->estimated_commission;

            return [
                'id' => $o->id,
                'external_order_id' => $o->external_order_id,
                'creator_username' => $o->creator_username ?: '—',
                'creator_profile_url' => $o->creatorProfileUrl(),
                'matched_affiliate_name' => $o->affiliateSubmission?->full_name,
                'product_name' => $o->masterSku?->name ?: ($o->product_name ?: 'Produk TikTok Shop'),
                'sku' => $o->masterSku?->sku ?: $o->seller_sku,
                'content_type_label' => $o->contentTypeLabel(),
                'collaboration_type' => $o->collaboration_type,
                'order_status' => $o->order_status,
                'is_cancelled' => $o->isCancelled(),
                'quantity' => $o->quantity,
                'commission_percent' => $canViewFinancials ? $o->commissionPercent() : null,
                'gross_amount' => $canViewFinancials ? $o->gross_amount : null,
                'commission_amount' => $canViewFinancials ? $comm : null,
                'ordered_at' => $o->ordered_at?->toIso8601String(),
            ];
        })->values()->all();

        return [
            'totals' => [
                'orders_count' => count($validOrderIds),
                'units_sold' => $totalUnits,
                'matched_creators' => count($cleanPerSubmission),
                'unregistered_creators' => count($unregistered),
                'video_orders' => $videoOrders,
                'live_orders' => $liveOrders,
                'showcase_orders' => $showcaseOrders,
                'gmv' => $canViewFinancials ? $totalGmv : null,
                'estimated_commission' => $canViewFinancials ? $totalEstComm : null,
                'actual_commission' => $canViewFinancials ? $totalActComm : null,
                ...$analyticsCreators['totals'],
            ],
            'per_submission' => $cleanPerSubmission,
            'unregistered_creators' => $cleanUnregistered,
            'recent_orders' => $recentOrders,
            'analytics_creators' => $analyticsCreators['creators'],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function buildSubmissionHandleMap(): array
    {
        $map = [];
        AffiliateSubmission::query()
            ->whereNotNull('tiktok_username')
            ->orderBy('id')
            ->get(['id', 'tiktok_username'])
            ->each(function (AffiliateSubmission $s) use (&$map): void {
                $norm = TikTokAffiliateOrder::normalizeHandle($s->tiktok_username);
                if ($norm !== null) {
                    $map[$norm] = $s->id;
                }
            });

        return $map;
    }

    private function saveStatus(string $status, string $message, bool $scopeMissing): void
    {
        CrmSetting::set(self::SETTING_SYNC_STATUS, $status);
        CrmSetting::set(self::SETTING_SYNC_MESSAGE, mb_substr($message, 0, 500));
        CrmSetting::set(self::SETTING_SCOPE_MISSING, $scopeMissing ? '1' : '0');
        CrmSetting::set(self::SETTING_LAST_SYNCED, now()->toIso8601String());
    }
}
