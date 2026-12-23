<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\OmnichannelOrder;
use App\Models\OmnichannelOrderItem;
use App\Models\User;
use App\Services\Assistant\JunsoMarketingBrain;
use App\Services\Channels\ShopeeAdapter;
use Illuminate\Support\Facades\DB;

/**
 * Shopee Fitur Lanjutan (setara TikTok Shop Suite):
 * 1. Editor Deskripsi dan Judul Produk Shopee + Bantu Tulis AI
 * 2. Analisis Performa Produk dan Trafik Shopee + Diagnosis AI (isolasi Rupiah khusus Owner)
 * 3. Shopee Affiliate Marketing Solution (AMS)
 */
class ShopeeStoreSuiteService
{
    public function __construct(
        private readonly ShopeeAdapter $shopee,
        private readonly AiInsightService $ai,
        private readonly ActivityService $activity,
    ) {}

    public function activeChannel(): ?Channel
    {
        return Channel::query()->where('code', ChannelCode::Shopee->value)->where('is_active', true)->first();
    }

    /** @return array<string, mixed> */
    public function listings(): array
    {
        $channel = $this->activeChannel();
        if ($channel === null) {
            return ['ok' => true, 'connected' => false, 'items' => []];
        }

        $items = ChannelListing::query()
            ->with('masterSku:id,sku,name,stock_on_hand')
            ->where('channel_id', $channel->id)
            ->orderBy('external_name')
            ->limit(100)
            ->get()
            ->map(static fn (ChannelListing $l): array => [
                'listing_id' => $l->id,
                'item_id' => (string) ($l->external_product_id ?: $l->id),
                'title' => (string) ($l->external_name ?: $l->masterSku?->name ?: 'Produk Shopee'),
                'sku' => (string) ($l->masterSku?->sku ?: $l->external_sku ?: '-'),
                'stock' => (int) ($l->masterSku?->stock_on_hand ?? 0),
                'is_active' => (bool) $l->is_active,
            ])
            ->all();

        return [
            'ok' => true,
            'connected' => $this->shopee->isConfigured($channel),
            'items' => $items,
        ];
    }

    /** @return array<string, mixed> */
    public function productDetail(string $itemId): array
    {
        $channel = $this->activeChannel();
        if ($channel === null) {
            return ['ok' => false, 'message' => 'Kanal Shopee belum tersedia.', 'product' => null];
        }

        if ($this->shopee->isConfigured($channel)) {
            $res = $this->shopee->fetchProductDetail($channel, $itemId);
            if ($res['ok'] && is_array($res['product'])) {
                return $res;
            }
        }

        $listing = ChannelListing::query()
            ->with('masterSku')
            ->where('channel_id', $channel->id)
            ->where('external_product_id', $itemId)
            ->first();

        return [
            'ok' => $listing !== null,
            'message' => $listing ? 'Data katalog lokal dimuat.' : 'Produk Shopee tidak ditemukan.',
            'product' => $listing ? [
                'item_id' => (string) $listing->external_product_id,
                'item_name' => (string) ($listing->external_name ?: $listing->masterSku?->name ?: ''),
                'description' => '',
                'item_sku' => (string) ($listing->masterSku?->sku ?: $listing->external_sku ?: ''),
                'item_status' => $listing->is_active ? 'NORMAL' : 'UNLIST',
                'image_url' => $listing->masterSku?->image_url,
            ] : null,
        ];
    }

    /** @return array{ok: bool, message: string} */
    public function updateProduct(string $itemId, string $itemName, string $description, ?User $actor): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->shopee->isConfigured($channel)) {
            return ['ok' => false, 'message' => 'Akun Shopee belum aktif untuk memperbarui produk.'];
        }

        $res = $this->shopee->updateProductInfo($channel, $itemId, $itemName, $description);
        if ($res['ok']) {
            ChannelListing::query()
                ->where('channel_id', $channel->id)
                ->where('external_product_id', $itemId)
                ->update(['external_name' => mb_substr(trim($itemName), 0, 200)]);

            if ($actor !== null) {
                $this->activity->record(
                    actor: $actor,
                    module: 'Shopee Suite',
                    message: "Memperbarui judul dan deskripsi produk Shopee #{$itemId}",
                    publicMessage: 'Memperbarui deskripsi produk di Shopee',
                    link: '/inventory?tab=shopee',
                    action: 'shopee.product.update',
                );
            }
        }

        return $res;
    }

    /** @return array{ok: bool, provider: string, title: string, description: string, keywords: list<string>} */
    public function generateAiProductCopy(string $currentTitle, string $currentDescription, string $notes = ''): array
    {
        $prompt = implode("\n", [
            JunsoMarketingBrain::platformCore('shopee_copy', false),
            '',
            'Buat judul Shopee SEO-friendly (maksimal 120 karakter, tanpa simbol spam) dan deskripsi rapi terstruktur (Manfaat yang wajar, Cara Pakai, Info BPOM/Keamanan, Pengiriman).',
            'Judul saat ini: '.$currentTitle,
            $currentDescription !== '' ? 'Deskripsi saat ini: '.mb_substr($currentDescription, 0, 600) : '',
            $notes !== '' ? 'Catatan tambahan: '.$notes : '',
            'Balas JSON murni: {"title": "...", "description": "...", "keywords": ["kata1", "kata2", "kata3"]}',
        ]);

        $res = $this->ai->promptJson($prompt, 'shopee.product_ai_copy');
        if (is_array($res) && ! empty($res['title']) && ! empty($res['description'])) {
            return [
                'ok' => true,
                'provider' => 'gemini',
                'title' => mb_substr(trim((string) $res['title']), 0, 120),
                'description' => trim((string) $res['description']),
                'keywords' => array_values(array_map('strval', (array) ($res['keywords'] ?? []))),
            ];
        }

        return [
            'ok' => true,
            'provider' => 'local',
            'title' => mb_substr(trim($currentTitle).' — Resmi JUNSO BPOM', 0, 120),
            'description' => "Keunggulan {$currentTitle}:\n- Diformulasikan khusus untuk kulit pria Indonesia\n- Terdaftar resmi BPOM dan aman dipakai harian\n- Pengemasan rapi dengan proteksi penuh\n\nCara Pakai:\nGunakan rutin pagi dan malam untuk hasil optimal.",
            'keywords' => ['junso', 'skincare pria', 'grooming pria', 'bpom'],
        ];
    }

    /**
     * Analisis performa toko dan produk Shopee (30 hari terakhir), isolasi Rupiah khusus Owner.
     *
     * @return array<string, mixed>
     */
    public function analytics(int $days, bool $canViewFinancials): array
    {
        $channel = $this->activeChannel();
        $days = max(7, min(90, $days));
        $since = now()->subDays($days);

        if ($channel === null) {
            return [
                'ok' => true,
                'days' => $days,
                'summary' => ['orders' => 0, 'units' => 0, 'cancelled' => 0, 'cancel_rate_pct' => 0, 'gmv' => $canViewFinancials ? 0 : null, 'net_payout' => $canViewFinancials ? 0 : null],
                'products' => [],
            ];
        }

        $orders = OmnichannelOrder::query()
            ->where('channel_id', $channel->id)
            ->where('ordered_at', '>=', $since)
            ->get(['id', 'status_unified', 'gross_amount', 'net_payout']);

        $paidOrderIds = [];
        $cancelledCount = 0;
        $gmv = 0;
        $net = 0;
        foreach ($orders as $o) {
            if ($o->status_unified === UnifiedOrderStatus::Cancelled) {
                $cancelledCount++;
                continue;
            }
            if ($o->status_unified !== UnifiedOrderStatus::Unpaid) {
                $paidOrderIds[] = $o->id;
                $gmv += (int) $o->gross_amount;
                $net += (int) $o->net_payout;
            }
        }

        $productRows = $paidOrderIds === []
            ? []
            : OmnichannelOrderItem::query()
                ->whereIn('omnichannel_order_id', $paidOrderIds)
                ->select([
                    'sku',
                    'product_name',
                    DB::raw('SUM(qty) as units'),
                    DB::raw('COUNT(DISTINCT omnichannel_order_id) as orders'),
                    DB::raw('SUM(line_total) as gmv'),
                ])
                ->groupBy('sku', 'product_name')
                ->orderByDesc('units')
                ->limit(25)
                ->get()
                ->map(static fn ($r): array => [
                    'sku' => (string) ($r->sku ?: '-'),
                    'product_name' => (string) $r->product_name,
                    'units' => (int) $r->units,
                    'orders' => (int) $r->orders,
                    'gmv' => $canViewFinancials ? (int) $r->gmv : null,
                ])
                ->all();

        $totalUnits = array_sum(array_column($productRows, 'units'));
        $totalTracked = count($paidOrderIds) + $cancelledCount;

        return [
            'ok' => true,
            'days' => $days,
            'summary' => [
                'orders' => count($paidOrderIds),
                'units' => $totalUnits,
                'cancelled' => $cancelledCount,
                'cancel_rate_pct' => $totalTracked > 0 ? round(($cancelledCount / $totalTracked) * 100, 1) : 0.0,
                'gmv' => $canViewFinancials ? $gmv : null,
                'net_payout' => $canViewFinancials ? $net : null,
            ],
            'products' => $productRows,
        ];
    }

    /** @return array{ok: bool, provider: string, diagnosis: string, actions: list<string>} */
    public function diagnoseAnalytics(int $days, bool $canViewFinancials): array
    {
        $data = $this->analytics($days, $canViewFinancials);
        $s = $data['summary'];
        $topProducts = array_slice($data['products'], 0, 5);
        $prompt = implode("\n", [
            JunsoMarketingBrain::platformCore('shopee_analytics', $canViewFinancials),
            '',
            "Periode: {$days} hari terakhir.",
            'Ringkasan: '.json_encode($s, JSON_UNESCAPED_UNICODE),
            'Produk terlaris: '.json_encode($topProducts, JSON_UNESCAPED_UNICODE),
            'Balas JSON murni: {"diagnosis": "keputusan utama dan bukti dalam 2-3 kalimat natural", "actions": ["prioritas 1 + PIC", "prioritas 2 + PIC", "prioritas 3 + PIC"]}',
        ]);

        $res = $this->ai->promptJson($prompt, 'shopee.analytics_diagnosis');
        if (is_array($res) && ! empty($res['diagnosis'])) {
            return [
                'ok' => true,
                'provider' => 'gemini',
                'diagnosis' => trim((string) $res['diagnosis']),
                'actions' => array_values(array_map('strval', (array) ($res['actions'] ?? []))),
            ];
        }

        return [
            'ok' => true,
            'provider' => 'local',
            'diagnosis' => "Dalam {$days} hari terakhir tercatat {$s['orders']} pesanan lunas ({$s['units']} pcs) di Shopee dengan tingkat pembatalan {$s['cancel_rate_pct']}%.",
            'actions' => [
                'Optimalkan judul SEO dan foto utama pada 3 produk dengan penjualan terendah.',
                'Aktifkan promo bundling atau voucher ikuti toko untuk menaikkan nilai keranjang.',
                'Pantau stok produk terlaris agar tidak pernah kehabisan di puncak kampanye tanggal kembar.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function affiliateOverview(): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || ! $this->shopee->isConfigured($channel)) {
            return ['ok' => true, 'connected' => false, 'campaigns' => [], 'message' => 'Akun Shopee belum aktif.'];
        }

        $res = $this->shopee->fetchAffiliateCampaigns($channel);

        return [
            'ok' => $res['ok'],
            'connected' => true,
            'campaigns' => $res['campaigns'],
            'message' => $res['message'],
        ];
    }
}
