<?php

namespace App\Services\AiMarketing;

use App\Enums\UnifiedOrderStatus;
use App\Models\AiMarketingJob;
use App\Models\AiProductFact;
use App\Models\ContentPost;
use App\Models\LiveSchedule;
use App\Models\MasterSku;
use App\Models\OmnichannelOrderItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Data nyata CRM untuk Tim AI Marketing. Hanya angka ringkasan, nama produk,
 * dan judul konten. Tidak ada nama pembeli, nomor HP, atau alamat.
 */
final class ContextBuilder
{
    /**
     * Produk jual utama. Listing salinan dari TikTok tidak ditampilkan
     * supaya pilihan produk tidak dobel.
     *
     * @return Collection<int, MasterSku>
     */
    public function products(): Collection
    {
        return MasterSku::query()
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->where('sku', 'not like', 'TIKTOK-%')
            ->orderBy('name')
            ->get(['id', 'sku', 'name', 'price', 'stock_on_hand', 'safety_buffer', 'is_bundle']);
    }

    /** @return Collection<int, AiProductFact> */
    public function facts(): Collection
    {
        return AiProductFact::query()->get()->keyBy('master_sku_id');
    }

    /**
     * Fakta resmi untuk Cleo dan Ari: produk fokus saja, atau semua produk bila tanpa fokus.
     *
     * @return array{produk: list<array<string, mixed>>, ada_klaim_resmi: bool, terlarang: list<string>}
     */
    public function officialFacts(?MasterSku $focus): array
    {
        $facts = $this->facts();
        $products = $focus !== null ? collect([$focus]) : $this->products();
        $rows = [];
        $forbidden = [];
        $hasOfficial = false;

        foreach ($products as $product) {
            /** @var AiProductFact|null $fact */
            $fact = $facts->get($product->id);
            $claims = $fact?->officialClaims() ?? [];
            $hasOfficial = $hasOfficial || $claims !== [];
            $forbidden = [...$forbidden, ...($fact?->forbiddenClaims() ?? [])];

            $rows[] = [
                'produk' => $product->name,
                'nomor_bpom' => trim((string) $fact?->bpom_number) ?: 'belum diisi',
                'bahan_utama' => trim((string) $fact?->ingredients) ?: 'belum diisi',
                'klaim_resmi' => $claims,
                'klaim_terlarang' => $fact?->forbiddenClaims() ?? [],
                'catatan' => trim((string) $fact?->notes) ?: null,
            ];
        }

        return [
            'produk' => $rows,
            'ada_klaim_resmi' => $hasOfficial,
            'terlarang' => array_values(array_unique($forbidden)),
        ];
    }

    /**
     * Ringkasan data CRM untuk Raka.
     *
     * @return array<string, mixed>
     */
    public function forRaka(AiMarketingJob $job): array
    {
        $products = $this->products();
        $sold = $this->soldLast30Days();

        $catalog = $products->map(fn (MasterSku $p): array => [
            'produk' => $p->name,
            'harga' => (int) $p->price,
            'stok' => (int) $p->stock_on_hand,
            'stok_menipis' => (int) $p->stock_on_hand <= max(10, (int) $p->safety_buffer),
            'terjual_30_hari' => (int) ($sold[$p->id] ?? 0),
        ])->sortByDesc('terjual_30_hari')->values()->all();

        return [
            'katalog' => $catalog,
            'konten_terbaik' => $this->topContent(),
            'rata_rata_per_pilar' => $this->pillarAverages(),
            'jadwal_live' => $this->upcomingLive(),
            'pustaka_disetujui' => $this->approvedLibrary($job->id),
        ];
    }

    /**
     * Contoh gaya dari konten yang lolos pemeriksaan tim dan sudah dikirim ke NOT.
     *
     * @return list<array{judul: string, hook: string, caption: string}>
     */
    public function approvedLibrary(?int $exceptJobId = null, int $limit = 3): array
    {
        $out = [];
        $jobs = AiMarketingJob::query()
            ->where('status', AiMarketingJob::SENT)
            // Yang dikirim manual tanpa lolos pemeriksaan tidak dijadikan contoh.
            ->where(fn ($q) => $q->whereNull('decision')->orWhere('decision', '!=', 'send'))
            ->when($exceptJobId !== null, fn ($q) => $q->where('id', '!=', $exceptJobId))
            ->latest('finished_at')
            ->limit($limit)
            ->get();

        foreach ($jobs as $job) {
            $nara = $job->latestStep('nara');
            foreach (array_slice((array) ($nara?->output['konten'] ?? []), 0, 1) as $k) {
                $out[] = [
                    'judul' => mb_substr((string) ($k['judul'] ?? ''), 0, 120),
                    'hook' => mb_substr((string) ($k['hook'] ?? ''), 0, 200),
                    'caption' => mb_substr((string) ($k['caption'] ?? ''), 0, 300),
                ];
            }
        }

        return $out;
    }

    /** @return array<int, int> */
    private function soldLast30Days(): array
    {
        return OmnichannelOrderItem::query()
            ->join('omnichannel_orders as o', 'o.id', '=', 'omnichannel_order_items.omnichannel_order_id')
            ->where('o.ordered_at', '>=', now()->subDays(30))
            ->where('o.is_sample', false)
            ->whereNotIn('o.status_unified', [UnifiedOrderStatus::Cancelled->value, UnifiedOrderStatus::Unpaid->value])
            ->whereNotNull('omnichannel_order_items.master_sku_id')
            ->groupBy('omnichannel_order_items.master_sku_id')
            ->selectRaw('omnichannel_order_items.master_sku_id as sku_id, SUM(omnichannel_order_items.qty) as qty')
            ->pluck('qty', 'sku_id')
            ->map(fn ($q): int => (int) $q)
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function topContent(): array
    {
        if (! Schema::hasTable('content_posts')) {
            return [];
        }

        return ContentPost::query()
            ->official()
            ->where('posted_at', '>=', now()->subDays(90))
            ->orderByDesc('views')
            ->limit(5)
            ->get(['title', 'platform', 'views', 'likes', 'pillar'])
            ->map(fn (ContentPost $c): array => [
                'judul' => mb_substr((string) $c->title, 0, 120),
                'platform' => (string) $c->platform,
                'ditonton' => (int) $c->views,
                'suka' => (int) $c->likes,
                'pilar' => ContentPost::pillarLabel((string) $c->pillar),
            ])
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function pillarAverages(): array
    {
        if (! Schema::hasTable('content_posts')) {
            return [];
        }

        return ContentPost::query()
            ->official()
            ->where('posted_at', '>=', now()->subDays(90))
            ->groupBy('pillar')
            ->selectRaw('pillar, COUNT(*) as jumlah, AVG(views) as rata_tonton')
            ->get()
            ->map(fn ($r): array => [
                'pilar' => ContentPost::pillarLabel((string) $r->pillar),
                'jumlah_konten' => (int) $r->jumlah,
                'rata_rata_ditonton' => (int) round((float) $r->rata_tonton),
            ])
            ->sortByDesc('rata_rata_ditonton')
            ->values()
            ->all();
    }

    /** @return list<array<string, string>> */
    private function upcomingLive(): array
    {
        if (! Schema::hasTable('live_schedules')) {
            return [];
        }

        return LiveSchedule::query()
            ->whereBetween('scheduled_at', [now(), now()->addDays(14)])
            ->orderBy('scheduled_at')
            ->limit(5)
            ->get(['title', 'platform', 'scheduled_at'])
            ->map(fn (LiveSchedule $l): array => [
                'judul' => mb_substr((string) $l->title, 0, 120),
                'platform' => (string) $l->platform,
                'tanggal' => $l->scheduled_at?->timezone('Asia/Jakarta')->format('d M Y H:i') ?? '-',
            ])
            ->all();
    }
}
