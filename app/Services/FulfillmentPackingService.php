<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Models\OmnichannelOrder;
use App\Models\QcPackage;
use App\Models\User;
use App\Services\Agents\QcService;
use App\Services\Channels\TikTokShopAdapter;
use Illuminate\Support\Facades\Schema;

/**
 * Alur Cetak Label Resi Massal dan Verifikasi Scan Barcode/Resi saat Packing Gudang.
 */
class FulfillmentPackingService
{
    public function __construct(
        private readonly TikTokShopAdapter $tiktok,
        private readonly QcService $qc,
        private readonly ActivityService $activity,
    ) {}

    /**
     * Siapkan data label resi massal (URL PDF resmi TikTok jika ada + data cetak termal A6 siap cetak).
     *
     * @param  list<int>  $orderIds
     * @return array<string, mixed>
     */
    public function buildBatchLabels(array $orderIds): array
    {
        $orders = OmnichannelOrder::query()
            ->with(['channel', 'items.masterSku'])
            ->whereIn('id', $orderIds)
            ->orderBy('id')
            ->get();

        $labels = [];
        foreach ($orders as $order) {
            $officialDocUrl = null;
            if ($order->channel?->code === ChannelCode::TikTok && is_array($order->raw_payload)) {
                $packageId = (string) ($order->raw_payload['packages'][0]['id'] ?? $order->raw_payload['package_id'] ?? '');
                if ($packageId !== '' && $this->tiktok->isConfigured($order->channel)) {
                    $doc = $this->tiktok->fetchShippingDocumentUrl($order->channel, $packageId);
                    if ($doc['ok']) {
                        $officialDocUrl = $doc['doc_url'];
                    }
                }
            }

            $labels[] = [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'channel_code' => $order->channel?->code?->value ?? 'web_junso',
                'channel_name' => $order->channel?->name ?? 'Toko',
                'buyer_name' => $order->buyer_name ?: 'Pembeli',
                'buyer_phone' => $order->buyer_phone ?: '-',
                'shipping_city' => $order->shipping_city ?: '-',
                'shipping_provider' => strtoupper((string) ($order->shipping_service ?: $order->shipping_provider ?: 'REGULER')),
                'airwaybill_number' => $order->airwaybill_number ?: $order->order_number,
                'official_pdf_url' => $officialDocUrl,
                'ordered_at' => $order->ordered_at?->toIso8601String(),
                'items' => $order->items->map(static fn ($it): array => [
                    'sku' => (string) ($it->masterSku?->sku ?? $it->sku ?? '-'),
                    'barcode' => (string) ($it->masterSku?->barcode ?? $it->masterSku?->sku ?? $it->sku ?? ''),
                    'product_name' => (string) $it->product_name,
                    'variant_name' => $it->variant_name,
                    'qty' => (int) $it->qty,
                ])->values()->all(),
            ];
        }

        return [
            'ok' => true,
            'count' => count($labels),
            'labels' => $labels,
        ];
    }

    /**
     * Cari pesanan berdasarkan hasil scan barcode resi, nomor pesanan, atau external_order_id.
     *
     * @return array<string, mixed>
     */
    public function lookupByScanCode(string $code): array
    {
        $clean = trim($code);
        if ($clean === '') {
            return ['ok' => false, 'message' => 'Masukkan atau scan nomor resi/pesanan terlebih dahulu.', 'order' => null];
        }

        $order = OmnichannelOrder::query()
            ->with(['channel:id,code,name', 'items.masterSku:id,sku,barcode,name'])
            ->where('airwaybill_number', $clean)
            ->orWhere('order_number', $clean)
            ->orWhere('external_order_id', $clean)
            ->first();

        if ($order === null) {
            return ['ok' => false, 'message' => "Pesanan atau resi \"{$clean}\" tidak ditemukan.", 'order' => null];
        }

        $qcPkg = Schema::hasTable('qc_packages')
            ? QcPackage::query()->where('omnichannel_order_id', $order->id)->latest('id')->first()
            : null;

        return [
            'ok' => true,
            'message' => 'Pesanan ditemukan. Lanjutkan scan tiap SKU produk.',
            'order' => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'channel_name' => $order->channel?->name ?? 'Toko',
                'status_unified' => $order->status_unified->value,
                'buyer_name' => $order->buyer_name,
                'shipping_city' => $order->shipping_city,
                'airwaybill_number' => $order->airwaybill_number,
                'qc_status' => $qcPkg?->status,
                'items' => $order->items->map(static fn ($it): array => [
                    'id' => $it->id,
                    'sku' => (string) ($it->masterSku?->sku ?? $it->sku ?? ''),
                    'barcode' => (string) ($it->masterSku?->barcode ?: ($it->masterSku?->sku ?? $it->sku ?? '')),
                    'product_name' => (string) $it->product_name,
                    'variant_name' => $it->variant_name,
                    'qty' => (int) $it->qty,
                ])->values()->all(),
            ],
        ];
    }

    /**
     * Verifikasi hasil scan barcode resi dan seluruh SKU item, lalu catat otomatis ke QC Paket.
     *
     * @param  array<string, int>  $scannedCounts  peta SKU/barcode -> jumlah hasil scan
     * @return array{ok: bool, message: string, qc_package_id: int|null, qc_status: string|null}
     */
    public function verifyPackingScan(OmnichannelOrder $order, string $scannedAwb, array $scannedCounts, User $actor): array
    {
        $order->loadMissing(['channel', 'items.masterSku']);

        // Cocokkan seluruh SKU dan jumlahnya agar nol salah kirim varian.
        $mismatches = [];
        foreach ($order->items as $item) {
            $sku = strtoupper(trim((string) ($item->masterSku?->sku ?? $item->sku ?? '')));
            $barcode = strtoupper(trim((string) ($item->masterSku?->barcode ?? '')));
            $scanned = 0;
            foreach ($scannedCounts as $k => $v) {
                $kn = strtoupper(trim((string) $k));
                if ($kn !== '' && ($kn === $sku || ($barcode !== '' && $kn === $barcode))) {
                    $scanned += max(0, (int) $v);
                }
            }
            if ($scanned !== (int) $item->qty) {
                $mismatches[] = "{$item->product_name} ({$sku}): wajib {$item->qty}, hasil scan {$scanned}";
            }
        }

        if ($mismatches !== []) {
            return [
                'ok' => false,
                'message' => 'Jumlah scan SKU belum cocok: '.implode('; ', $mismatches),
                'qc_package_id' => null,
                'qc_status' => null,
            ];
        }

        $cleanAwb = trim($scannedAwb);
        if ($cleanAwb !== '' && ($order->airwaybill_number === null || $order->airwaybill_number === '')) {
            $order->update(['airwaybill_number' => $cleanAwb]);
        }

        $qcPackage = null;
        if (Schema::hasTable('qc_packages')) {
            $qcPackage = QcPackage::query()->where('omnichannel_order_id', $order->id)->latest('id')->first();
            $source = match ($order->channel?->code) {
                ChannelCode::TikTok => 'tiktok',
                ChannelCode::Shopee => 'shopee',
                ChannelCode::WebJunso => 'website',
                default => 'lainnya',
            };
            if ($qcPackage === null) {
                $qcPackage = $this->qc->create([
                    'source' => $source,
                    'omnichannel_order_id' => $order->id,
                    'order_ref' => $order->order_number,
                    'awb_expected' => $order->airwaybill_number ?: $cleanAwb,
                    'packer_user_id' => $actor->id,
                    'items' => $order->items->map(static fn ($it): array => [
                        'sku' => (string) ($it->masterSku?->sku ?? $it->sku ?? '-'),
                        'name' => (string) $it->product_name,
                        'qty' => (int) $it->qty,
                    ])->values()->all(),
                ], $actor);
            }

            if ($qcPackage->status !== 'diserahkan') {
                $this->qc->recordCheck($qcPackage, $actor, [
                    'awb_scanned' => $cleanAwb ?: ($order->airwaybill_number ?: $order->order_number),
                    'physical_check' => 'lolos',
                ]);
                $qcPackage->refresh();
            }
        }

        $this->activity->record(
            actor: $actor,
            module: 'Packing dan QC',
            message: "Verifikasi scan packing pesanan #{$order->order_number} selesai (SKU cocok 100%)",
            publicMessage: "Scan packing pesanan #{$order->order_number} terverifikasi cocok",
            link: "/orders/{$order->id}",
            action: 'orders.packing.scan_verified',
        );

        return [
            'ok' => true,
            'message' => "Scan packing pesanan #{$order->order_number} terverifikasi cocok dan dicatat ke antrean QC.",
            'qc_package_id' => $qcPackage?->id,
            'qc_status' => $qcPackage?->status,
        ];
    }
}
