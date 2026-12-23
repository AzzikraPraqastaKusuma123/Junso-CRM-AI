<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\ContentPost;
use App\Models\DailyTask;
use App\Models\LiveSession;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\User;
use App\Services\Channels\ShopeeAdapter;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\MarketingImportService;
use App\Services\OmnichannelSyncService;
use App\Services\SalesAnalyticsService;
use App\Services\ShopeeContentLiveService;
use App\Services\ShopeeFinanceSyncService;
use App\Services\TikTokContentService;
use App\Support\XlsxWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Analisis Penjualan: pcs per produk & kanal, tren, proyeksi stok, serta
 * pencatatan sesi Live & konten video.
 *
 * Hak akses (route group owner,karyawan; Administrator tidak punya akses):
 * - Owner   : lihat semua termasuk rupiah (omzet, laba kotor, GMV, iklan, ROAS),
 *             kelola semua catatan, jadikan evaluasi sebagai Tugas (NOT).
 * - Karyawan: lihat pcs/order/penonton/stok tanpa rupiah, input & ubah catatan
 *             miliknya sendiri; nilai rupiah yang dikirim Karyawan diabaikan.
 */
class SalesAnalyticsController extends Controller
{
    private const PERIODS = ['7d' => 7, '30d' => 30, '90d' => 90, '365d' => 365];

    public function index(
        Request $request,
        SalesAnalyticsService $analytics,
        TikTokShopAdapter $tiktok,
        ShopeeAdapter $shopee,
        CrmSettingsService $settings,
        TikTokContentService $tiktokContent,
        ShopeeContentLiveService $shopeeMedia,
    ): Response {
        /** @var User $user */
        $user = $request->user();
        $isOwner = $user->canViewFinancialReports();
        [$period, $start, $end] = $this->resolveRange($request);

        $data = $analytics->build($start, $end, $isOwner, $user->id, $isOwner);
        $tiktokChannel = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
        $tiktokConnected = $tiktokChannel !== null && $tiktok->isConfigured($tiktokChannel);
        $shopeeChannel = Channel::query()->where('code', ChannelCode::Shopee->value)->first();
        $shopeeConnected = $shopeeChannel !== null && $shopee->isConfigured($shopeeChannel);
        $webChannel = Channel::query()->where('code', ChannelCode::WebJunso->value)->first();
        $webUrl = rtrim((string) $settings->get('junso_web_base_url'), '/');
        $webSecret = trim((string) $settings->get('junso_bridge_secret'));
        $webConnected = $webChannel !== null
            && $webChannel->is_active
            && $webUrl !== ''
            && $webSecret !== ''
            && $webChannel->last_synced_at !== null;

        return Inertia::render('sales-analytics/index', [
            ...$data,
            'realtimeStatus' => [
                'web_connected' => $webConnected,
                'web_source_url' => $webUrl !== '' ? $webUrl : 'https://junso.id',
                'web_last_synced_at' => $webChannel?->last_synced_at?->toIso8601String(),
                'tiktok_connected' => $tiktokConnected,
                'tiktok_mode' => $tiktokConnected ? 'live' : 'disconnected',
                'tiktok_last_synced_at' => $tiktokChannel?->last_synced_at?->toIso8601String(),
                'auto_sync_analytics' => (bool) $settings->get('tiktok_auto_sync_analytics'),
                'tiktok_content_connected' => $tiktokContent->isConnected(),
                'tiktok_content_synced_at' => $tiktokContent->status()['last_synced_at'],
                'shopee_connected' => $shopeeConnected,
                'shopee_last_synced_at' => $shopeeChannel?->last_synced_at?->toIso8601String(),
                'shopee_live_connected' => $shopeeMedia->isLiveConnected(),
                'shopee_video_connected' => $shopeeMedia->isVideoConnected(),
                'server_time' => now()->toIso8601String(),
            ],
            'filters' => [
                'period' => $period,
                'from' => $data['range']['start'],
                'to' => $data['range']['end'],
                'tab' => in_array($request->query('tab'), ['produk', 'live', 'konten', 'evaluasi'], true) ? $request->query('tab') : 'produk',
            ],
            'canViewFinancials' => $isOwner,
            'canCreateTask' => $isOwner,
            'skuOptions' => MasterSku::query()
                ->where('is_sellable', true)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'sku', 'name'])
                ->map(fn (MasterSku $s): array => ['id' => $s->id, 'sku' => $s->sku, 'name' => $s->name])
                ->all(),
            'pillars' => ContentPost::PILLARS,
            'assignees' => $isOwner
                ? User::query()->where('role', UserRole::Karyawan->value)->orderBy('name')->get(['id', 'name'])->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->all()
                : [],
            'feeRatePct' => ($rate = $analytics->tiktokFeeRate()) !== null ? round($rate * 100, 1) : null,
        ]);
    }

    public function storeLive(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $this->validateLive($request);

        DB::transaction(function () use ($data, $user): void {
            $session = LiveSession::query()->create([
                ...$this->liveAttributes($data, $user, null),
                'created_by' => $user->id,
                'source' => 'manual',
            ]);
            $session->products()->sync($this->productSync($data));
        });

        try {
            app(\App\Services\Not\NotReportService::class)->dailyLiveFeed();
        } catch (Throwable) {
            // Jangan gagalkan simpan LIVE bila feed grup sedang sibuk.
        }

        return back()->with('success', 'Sesi Live tersimpan.');
    }

    /**
     * Tarik pembaruan real-time produk, pelanggan, pesanan, Live, dan konten dari Website junso.id & TikTok Shop.
     */
    public function syncRealtime(
        Request $request,
        OmnichannelSyncService $sync,
        TikTokShopAdapter $tiktok,
        ShopeeAdapter $shopee,
        CrmSettingsService $settings,
        ShopeeFinanceSyncService $shopeeFinance,
        ShopeeContentLiveService $shopeeMedia,
    ): RedirectResponse {
        $sync->ensureDefaultChannels();
        $webChannel = Channel::query()->where('code', ChannelCode::WebJunso->value)->first();
        $tiktokChannel = Channel::query()->where('code', ChannelCode::TikTok->value)->first();
        $shopeeChannel = Channel::query()->where('code', ChannelCode::Shopee->value)->first();
        $days = max(1, min(29, (int) $request->input('days', 29)));

        $summaries = [];
        $errors = [];

        $webConfigured = $webChannel !== null
            && $webChannel->is_active
            && trim((string) $settings->get('junso_web_base_url')) !== ''
            && trim((string) $settings->get('junso_bridge_secret')) !== '';

        if ($webConfigured) {
            try {
                $webProd = $sync->syncProducts($webChannel);
                $webCust = $sync->syncCustomersFromWeb($webChannel);
                $webOrd = $sync->syncOrders($webChannel);
                $summaries[] = "Website junso.id ({$webProd['synced']} produk, {$webCust['synced']} pelanggan, {$webOrd['synced']} pesanan)";
            } catch (Throwable $e) {
                $errors[] = 'Website junso.id: '.$e->getMessage();
            }
        }

        $tiktokConfigured = $tiktokChannel !== null && $tiktok->isConfigured($tiktokChannel);
        if ($tiktokConfigured) {
            try {
                $prod = $sync->syncProducts($tiktokChannel);
                $ord = $sync->syncOrders($tiktokChannel);
                $analytics = $sync->syncTikTokAnalytics($tiktokChannel, $days);
                $histNote = '';
                if ($days >= 14) {
                    $officialHist = $sync->syncTikTokOfficialHistory($tiktokChannel, 360);
                    $histNote = ", riwayat {$officialHist['videos_synced']} video & {$officialHist['lives_synced']} LIVE";
                }
                $summaries[] = "TikTok Shop ({$prod['synced']} produk, {$ord['synced']} pesanan, {$analytics['live_synced']} LIVE, {$analytics['video_synced']} konten{$histNote})";
            } catch (Throwable $e) {
                $errors[] = 'TikTok Shop: '.$e->getMessage();
            }
        }

        $shopeeConfigured = $shopeeChannel !== null && $shopee->isConfigured($shopeeChannel);
        if ($shopeeConfigured) {
            try {
                $spProd = $sync->syncProducts($shopeeChannel);
                $spOrd = $sync->syncOrders($shopeeChannel);
                $shopeeFinance->sync(90, 100);
                $spVidNote = '';
                if ($shopeeMedia->isVideoConnected()) {
                    $vRes = $shopeeMedia->syncVideos(10);
                    if ($vRes['ok']) {
                        $spVidNote = ", {$vRes['synced']} video";
                    }
                }
                $summaries[] = "Shopee ({$spProd['synced']} produk, {$spOrd['synced']} pesanan{$spVidNote})";
            } catch (Throwable $e) {
                $errors[] = 'Shopee: '.$e->getMessage();
            }
        }

        if (! $webConfigured && ! $tiktokConfigured && ! $shopeeConfigured) {
            return back()->with('error', 'Belum ada kanal API aktif (Website junso.id / TikTok Shop / Shopee). Minta Administrator melengkapi kredensial di Setelan API dan menghubungkan akun di Toko Online.');
        }

        if ($summaries !== []) {
            try {
                app(\App\Services\Not\NotReportService::class)->dailyLiveFeed();
            } catch (Throwable) {
                // Jangan gagalkan hasil sinkron bila notifikasi grup sedang sibuk.
            }

            $suffix = $errors !== [] ? ' | Kendala sebagian: '.implode('; ', $errors) : '.';

            return back()->with('success', 'Sinkron real-time selesai: '.implode(' · ', $summaries).$suffix);
        }

        return back()->with('error', 'Kendala sinkron API (Administrator telah diberi alert): '.implode('; ', $errors));
    }

    public function updateLive(Request $request, LiveSession $liveSession): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeRecord($user, $liveSession->created_by);
        $data = $this->validateLive($request);

        DB::transaction(function () use ($data, $user, $liveSession): void {
            $liveSession->update($this->liveAttributes($data, $user, $liveSession));
            $liveSession->products()->sync($this->productSync($data));
        });

        return back()->with('success', 'Sesi Live diperbarui.');
    }

    public function destroyLive(Request $request, LiveSession $liveSession): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeRecord($user, $liveSession->created_by);
        $liveSession->delete();

        return back()->with('success', 'Sesi Live dihapus.');
    }

    public function storeContent(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $this->validateContent($request);

        DB::transaction(function () use ($data, $user): void {
            $post = ContentPost::query()->create([
                ...$this->contentAttributes($data, $user, null),
                'created_by' => $user->id,
                'source' => 'manual',
            ]);
            $post->products()->sync($this->productSync($data));
        });

        try {
            app(\App\Services\Not\NotReportService::class)->dailyLiveFeed();
        } catch (Throwable) {
            // Jangan gagalkan simpan konten bila feed grup sedang sibuk.
        }

        return back()->with('success', 'Konten tersimpan.');
    }

    public function updateContent(Request $request, ContentPost $contentPost): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeRecord($user, $contentPost->created_by);
        $data = $this->validateContent($request);

        DB::transaction(function () use ($data, $user, $contentPost): void {
            $contentPost->update($this->contentAttributes($data, $user, $contentPost));
            $contentPost->products()->sync($this->productSync($data));
        });

        return back()->with('success', 'Konten diperbarui.');
    }

    public function destroyContent(Request $request, ContentPost $contentPost): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeRecord($user, $contentPost->created_by);
        $contentPost->delete();

        return back()->with('success', 'Konten dihapus.');
    }

    public function import(Request $request, MarketingImportService $importer): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(['live', 'content'])],
            'file' => ['required', 'file', 'max:5120', 'mimes:xlsx,csv,txt'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $result = $importer->import($validated['type'], $request->file('file'), $user);

        $label = $validated['type'] === 'live' ? 'sesi Live' : 'konten';
        $message = "Impor {$label}: {$result['imported']} baris masuk, {$result['skipped']} dilewati (sudah ada).";

        if ($result['errors'] !== []) {
            return back()->with('error', $message.' Masalah: '.implode(' | ', array_slice($result['errors'], 0, 5)));
        }

        return back()->with('success', $message);
    }

    public function template(Request $request, string $type, MarketingImportService $importer): BinaryFileResponse
    {
        abort_unless(in_array($type, ['live', 'content'], true), 404);

        /** @var User $user */
        $user = $request->user();
        $rows = $importer->template($type, $user->canViewFinancialReports());

        $sheet = new XlsxWriter($type === 'live' ? 'Impor Live' : 'Impor Konten');
        foreach ($rows as $i => $row) {
            $i === 0 ? $sheet->header($row) : $sheet->row($row);
        }

        return $sheet->download("template-{$type}-junso.xlsx");
    }

    /**
     * Owner menjadikan satu poin evaluasi sebagai Tugas (NOT) untuk tim.
     */
    public function createTask(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:2000'],
            'assigned_to' => ['nullable', 'integer', Rule::exists('users', 'id')->where('role', UserRole::Karyawan->value)],
            'area' => ['nullable', Rule::in(['produk', 'stok', 'live', 'konten'])],
        ]);

        /** @var User $user */
        $user = $request->user();

        DailyTask::query()->create([
            'created_by' => $user->id,
            'assigned_to' => $validated['assigned_to'] ?? null,
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'category' => ($validated['area'] ?? null) === 'stok' ? 'cek_stok' : 'konten_live',
            'priority' => TaskPriority::High->value,
            'status' => TaskStatus::Pending->value,
            'task_date' => now(SalesAnalyticsService::TZ)->toDateString(),
            'source_path' => '/sales-analytics?tab=evaluasi',
            'source_label' => 'Analisis Penjualan',
        ]);

        return back()->with('success', 'Evaluasi dijadikan Tugas di menu NOT.');
    }

    /**
     * @return array{0: string, 1: Carbon, 2: Carbon}
     */
    private function resolveRange(Request $request): array
    {
        $hasExplicitPeriod = $request->filled('period');
        $period = (string) $request->query('period', '30d');
        $today = now(SalesAnalyticsService::TZ)->startOfDay();
        $endTomorrow = $today->copy()->addDay()->utc();

        if (! $hasExplicitPeriod) {
            $thirtyStart = $today->copy()->subDays(29)->utc();
            $hasRecentOrders = OmnichannelOrder::query()
                ->where('status_unified', '!=', 'cancelled')
                ->where('ordered_at', '>=', $thirtyStart)
                ->exists();
            if (! $hasRecentOrders && OmnichannelOrder::query()->where('status_unified', '!=', 'cancelled')->exists()) {
                $period = 'all';
            }
        }

        if ($period === 'all') {
            $earliest = OmnichannelOrder::query()
                ->where('status_unified', '!=', 'cancelled')
                ->min('ordered_at');
            $from = $earliest
                ? Carbon::parse((string) $earliest)->timezone(SalesAnalyticsService::TZ)->startOfDay()
                : $today->copy()->subDays(364);
            if ($from->diffInDays($today) > 1095) {
                $from = $today->copy()->subDays(1095);
            }

            return ['all', $from->utc(), $endTomorrow];
        }

        if ($period === 'custom') {
            try {
                $from = Carbon::parse((string) $request->query('from'), SalesAnalyticsService::TZ)->startOfDay();
                $to = Carbon::parse((string) $request->query('to'), SalesAnalyticsService::TZ)->startOfDay();
                if ($to->lessThan($from)) {
                    [$from, $to] = [$to, $from];
                }
                if ($from->diffInDays($to) > 1095) {
                    $from = $to->copy()->subDays(1095);
                }

                return ['custom', $from->utc(), $to->addDay()->utc()];
            } catch (Throwable) {
                $period = '30d';
            }
        }

        if ($period === 'month') {
            return ['month', $today->copy()->startOfMonth()->utc(), $endTomorrow];
        }

        $days = self::PERIODS[$period] ?? 30;
        $period = array_search($days, self::PERIODS, true) ?: '30d';

        return [$period, $today->copy()->subDays($days - 1)->utc(), $endTomorrow];
    }

    private function authorizeRecord(User $user, ?int $createdBy): void
    {
        if ($user->canViewFinancialReports()) {
            return;
        }

        abort_unless($createdBy !== null && $createdBy === $user->id, 403, 'Anda hanya dapat mengubah catatan yang Anda buat sendiri.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateLive(Request $request): array
    {
        return $request->validate([
            'host_name' => ['required', 'string', 'max:120'],
            'title' => ['nullable', 'string', 'max:180'],
            'platform' => ['nullable', Rule::in(['tiktok', 'shopee', 'instagram'])],
            'started_at' => ['required', 'date'],
            'ended_at' => ['required', 'date', 'after:started_at'],
            'views_total' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'unique_viewers' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'viewers_total' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'peak_viewers' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'avg_watch_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'new_followers' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'likes_count' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'comments_count' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'shares_count' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'product_clicks' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'orders_count' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'buyers_count' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'units_sold' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'gmv' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'ad_spend' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'products' => ['nullable', 'array', 'max:30'],
            'products.*.id' => ['required', 'integer', 'exists:master_skus,id'],
            'products.*.units' => ['nullable', 'integer', 'min:0', 'max:10000000'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateContent(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'url' => ['nullable', 'url', 'max:500'],
            'platform' => ['nullable', Rule::in(['tiktok', 'instagram', 'shopee', 'youtube'])],
            'pillar' => ['required', Rule::in(array_column(ContentPost::PILLARS, 'value'))],
            'posted_at' => ['required', 'date'],
            'views' => ['nullable', 'integer', 'min:0', 'max:10000000000'],
            'likes' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'comments' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'shares' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'product_clicks' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'orders_count' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'units_sold' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'gmv' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'ad_spend' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'products' => ['nullable', 'array', 'max:30'],
            'products.*.id' => ['required', 'integer', 'exists:master_skus,id'],
            'products.*.units' => ['nullable', 'integer', 'min:0', 'max:10000000'],
        ]);
    }

    /**
     * Nilai rupiah hanya diterima dari Owner; untuk Karyawan nilai lama dipertahankan.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function moneyFields(array $data, User $user, LiveSession|ContentPost|null $existing): array
    {
        if ($user->canViewFinancialReports()) {
            return ['gmv' => (int) ($data['gmv'] ?? 0), 'ad_spend' => (int) ($data['ad_spend'] ?? 0)];
        }

        return $existing === null ? ['gmv' => 0, 'ad_spend' => 0] : [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function liveAttributes(array $data, User $user, ?LiveSession $existing): array
    {
        $productUnits = (int) collect($data['products'] ?? [])->sum(fn (array $p): int => (int) ($p['units'] ?? 0));
        $viewsInput = (int) ($data['views_total'] ?? 0);
        $uniqueInput = (int) ($data['unique_viewers'] ?? 0);
        $viewersInput = (int) ($data['viewers_total'] ?? 0);
        $uniqueViewers = $uniqueInput > 0 ? $uniqueInput : $viewersInput;
        $viewsTotal = $viewsInput > 0 ? $viewsInput : ($viewersInput > 0 ? $viewersInput : $uniqueViewers);
        $viewersTotal = $viewersInput > 0 ? $viewersInput : ($uniqueViewers > 0 ? $uniqueViewers : $viewsTotal);

        return [
            'platform' => $data['platform'] ?? 'tiktok',
            'host_name' => trim((string) $data['host_name']),
            'title' => $data['title'] ?? null,
            'started_at' => Carbon::parse((string) $data['started_at'], SalesAnalyticsService::TZ)->utc(),
            'ended_at' => Carbon::parse((string) $data['ended_at'], SalesAnalyticsService::TZ)->utc(),
            'is_live' => false,
            'views_total' => $viewsTotal,
            'unique_viewers' => $uniqueViewers,
            'viewers_total' => $viewersTotal,
            'peak_viewers' => (int) ($data['peak_viewers'] ?? 0),
            'avg_watch_seconds' => (int) ($data['avg_watch_seconds'] ?? 0),
            'new_followers' => (int) ($data['new_followers'] ?? 0),
            'likes_count' => (int) ($data['likes_count'] ?? 0),
            'comments_count' => (int) ($data['comments_count'] ?? 0),
            'shares_count' => (int) ($data['shares_count'] ?? 0),
            'product_clicks' => (int) ($data['product_clicks'] ?? 0),
            'orders_count' => (int) ($data['orders_count'] ?? 0),
            'buyers_count' => (int) ($data['buyers_count'] ?? 0),
            'orders_count' => (int) ($data['orders_count'] ?? 0),
            'units_sold' => (int) ($data['units_sold'] ?? 0) ?: $productUnits,
            'notes' => $data['notes'] ?? null,
            ...$this->moneyFields($data, $user, $existing),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function contentAttributes(array $data, User $user, ?ContentPost $existing): array
    {
        $productUnits = (int) collect($data['products'] ?? [])->sum(fn (array $p): int => (int) ($p['units'] ?? 0));

        return [
            'platform' => $data['platform'] ?? 'tiktok',
            'title' => trim((string) $data['title']),
            'url' => $data['url'] ?? null,
            'pillar' => $data['pillar'],
            'posted_at' => Carbon::parse((string) $data['posted_at'], SalesAnalyticsService::TZ)->utc(),
            'views' => (int) ($data['views'] ?? 0),
            'likes' => (int) ($data['likes'] ?? 0),
            'comments' => (int) ($data['comments'] ?? 0),
            'shares' => (int) ($data['shares'] ?? 0),
            'product_clicks' => (int) ($data['product_clicks'] ?? 0),
            'orders_count' => (int) ($data['orders_count'] ?? 0),
            'units_sold' => (int) ($data['units_sold'] ?? 0) ?: $productUnits,
            'notes' => $data['notes'] ?? null,
            ...$this->moneyFields($data, $user, $existing),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array{units_sold: int}>
     */
    private function productSync(array $data): array
    {
        $sync = [];
        foreach ($data['products'] ?? [] as $p) {
            $id = (int) $p['id'];
            $sync[$id] = ['units_sold' => ($sync[$id]['units_sold'] ?? 0) + (int) ($p['units'] ?? 0)];
        }

        return $sync;
    }
}
