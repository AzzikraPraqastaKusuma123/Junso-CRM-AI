<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Support\SpreadsheetReader;
use App\Support\XlsxWriter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Impor CSV pesanan Shopee Seller Centre / TikTok Shop Seller Center, pencatatan order manual,
 * serta penautan produk jual ke kanal Shopee & TikTok Shop untuk Owner.
 */
class MarketplaceOrderImportService
{
    /**
     * @return array{imported: int, items: int, skipped: int, summary_message?: string}
     */
    public function importCsv(
        Channel $channel,
        UploadedFile $file,
        OmnichannelSyncService $sync,
    ): array {
        $sheets = SpreadsheetReader::xlsxSheets($file);
        if ($sheets !== []) {
            $reports = app(AccurateReportImportService::class);
            if ($reports->detectReportTypeFromSheets($sheets) === 'faktur_penjualan') {
                $res = $reports->importFakturPenjualan(
                    sheets: $sheets,
                    inventory: app(InventoryService::class),
                    settings: app(CrmSettingsService::class),
                    sync: $sync,
                );

                return [
                    'imported' => (int) $res['orders_imported'],
                    'items' => (int) $res['stock_deductions'],
                    'skipped' => (int) $res['orders_skipped_existing'],
                    'summary_message' => (string) $res['summary_message'],
                ];
            }
            $lines = $sheets[0]['rows'] ?? [];
        } else {
            // Excel .xlsx maupun CSV lama dibaca menjadi baris yang sama.
            $lines = SpreadsheetReader::rows($file);
        }

        if (count($lines) < 2) {
            return ['imported' => 0, 'items' => 0, 'skipped' => 0];
        }

        $headers = $lines[0];
        $colIndex = [];
        foreach ($headers as $idx => $h) {
            $norm = $this->normalizeHeader((string) $h);
            if ($norm !== '') {
                $colIndex[$norm] = $idx;
            }
        }

        $skusByCode = MasterSku::query()->get()->keyBy(fn (MasterSku $s): string => strtoupper($s->sku));
        $skusByAcc = MasterSku::query()->whereNotNull('accurate_code')->get()->keyBy(fn (MasterSku $s): string => strtoupper((string) $s->accurate_code));

        /** @var array<string, array<string, mixed>> $grouped */
        $grouped = [];
        $skipped = 0;

        for ($i = 1, $n = count($lines); $i < $n; $i++) {
            $row = $lines[$i];
            $orderNo = trim($this->pick($row, $colIndex, ['no_pesanan', 'order_id', 'order_number', 'nomor_pesanan']));
            if ($orderNo === '') {
                $skipped++;

                continue;
            }

            $skuRaw = strtoupper(trim($this->pick($row, $colIndex, [
                'nomor_referensi_sku', 'sku_induk', 'seller_sku', 'sku', 'kode_sku', 'kode_barang',
            ])));
            $productName = trim($this->pick($row, $colIndex, ['nama_produk', 'product_name', 'nama_barang'])) ?: ($skuRaw ?: 'Produk Junso');
            $qty = max(1, $this->parseInt($this->pick($row, $colIndex, ['jumlah', 'quantity', 'qty', 'sku_quantity'])) ?? 1);

            $matchedSku = $skuRaw !== '' ? ($skusByCode->get($skuRaw) ?? $skusByAcc->get($skuRaw)) : null;
            $unitPrice = $this->parseInt($this->pick($row, $colIndex, ['harga_satuan', 'harga_awal', 'sku_unit_original_price', 'unit_price']));
            if ($unitPrice === null || $unitPrice <= 0) {
                $unitPrice = $matchedSku?->price ?? 0;
            }

            $lineTotal = $this->parseInt($this->pick($row, $colIndex, ['total_harga_produk', 'sku_subtotal_after_discount', 'line_total'])) ?? ($unitPrice * $qty);
            $orderGross = $this->parseInt($this->pick($row, $colIndex, ['total_pembayaran', 'order_amount', 'gross_amount', 'total_pesanan']));
            $platformFee = $this->parseInt($this->pick($row, $colIndex, ['biaya_admin', 'platform_fee', 'commission_fee'])) ?? 0;
            $buyerName = trim($this->pick($row, $colIndex, ['username_pembeli', 'nama_penerima', 'buyer_username', 'buyer_name'])) ?: 'Pembeli '.$channel->code->label();
            $buyerPhone = trim($this->pick($row, $colIndex, ['no_telepon', 'nomor_telepon', 'buyer_phone', 'phone']));
            $city = trim($this->pick($row, $colIndex, ['kota_kabupaten', 'city', 'province', 'kota']));
            $awb = trim($this->pick($row, $colIndex, ['no_resi', 'tracking_id', 'airwaybill_number', 'resi']));
            $statusRaw = trim($this->pick($row, $colIndex, ['status_pesanan', 'order_status', 'status'])) ?: 'READY_TO_SHIP';
            $orderedAt = trim($this->pick($row, $colIndex, ['waktu_pesanan_dibuat', 'created_time', 'ordered_at', 'tanggal']));

            if (! isset($grouped[$orderNo])) {
                $grouped[$orderNo] = [
                    'external_order_id' => $orderNo,
                    'order_number' => $orderNo,
                    'status_unified' => $this->mapStatus($statusRaw),
                    'status_raw' => strtoupper($statusRaw),
                    'subtotal' => 0,
                    'discount_amount' => 0,
                    'platform_fee' => $platformFee,
                    'shipping_cost' => 0,
                    'gross_amount' => $orderGross ?? 0,
                    'net_payout' => null,
                    'shipping_provider' => $channel->code->value,
                    'airwaybill_number' => $awb !== '' ? $awb : null,
                    'buyer_name' => $buyerName,
                    'buyer_phone' => $buyerPhone !== '' ? $buyerPhone : null,
                    'shipping_city' => $city !== '' ? $city : null,
                    'ordered_at' => $orderedAt !== '' ? $orderedAt : now()->toIso8601String(),
                    'items' => [],
                    'raw_payload' => ['source' => 'csv_import', 'channel' => $channel->code->value],
                ];
            }

            $grouped[$orderNo]['items'][] = [
                'sku' => $matchedSku?->sku ?? ($skuRaw !== '' ? $skuRaw : 'UNKNOWN'),
                'product_name' => $matchedSku?->product_name ?? $productName,
                'variant_name' => $matchedSku?->variant_name,
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
            ];
            $grouped[$orderNo]['subtotal'] += $lineTotal;
        }

        $imported = 0;
        $totalItems = 0;
        foreach ($grouped as $payload) {
            if ($payload['gross_amount'] <= 0) {
                $payload['gross_amount'] = $payload['subtotal'];
            }
            // Potongan hanya dari kolom file (angka asli); tanpa angka → tidak ditebak.
            $payload['fee_source'] = $payload['platform_fee'] > 0 ? 'manual' : $this->unknownFeeSource($channel);
            $payload['platform_fee'] = max(0, $payload['platform_fee']);
            $payload['net_payout'] = max(0, $payload['gross_amount'] - $payload['platform_fee']);

            $sync->upsertNormalizedOrder($channel, $payload);
            $imported++;
            $totalItems += count($payload['items']);
        }

        SyncLog::query()->create([
            'channel_id' => $channel->id,
            'direction' => 'inbound',
            'topic' => 'orders.csv_import',
            'external_id' => $channel->code->value,
            'status' => 'success',
            'message' => "Impor CSV {$channel->name}: {$imported} pesanan ({$totalItems} baris produk) diproses.",
            'payload' => ['imported' => $imported, 'items' => $totalItems, 'skipped' => $skipped],
            'created_at' => now(),
        ]);

        return ['imported' => $imported, 'items' => $totalItems, 'skipped' => $skipped];
    }

    /**
     * Catat pesanan manual (1 produk atau multi-produk, termasuk Event / Acara Offline).
     *
     * @param  array<string, mixed>  $data
     */
    /**
     * @param  array<string, mixed>  $extraPayload  ditambahkan ke raw_payload, misalnya sumber checkout gudang
     */
    public function createManualOrder(Channel $channel, array $data, OmnichannelSyncService $sync, bool $affectStock = true, array $extraPayload = []): OmnichannelOrder
    {
        $rawItems = is_array($data['items'] ?? null) && $data['items'] !== []
            ? $data['items']
            : [[
                'master_sku_id' => (int) $data['master_sku_id'],
                'qty' => max(1, (int) ($data['qty'] ?? 1)),
                'unit_price' => $data['unit_price'] ?? null,
            ]];

        [$normalizedItems, $subtotal] = $this->normalizeManualItems($rawItems);

        $discount = max(0, min($subtotal, (int) ($data['discount_amount'] ?? 0)));
        $gross = max(0, $subtotal - $discount);

        $feeKnown = isset($data['platform_fee']) && $data['platform_fee'] !== null;
        $fee = $feeKnown ? max(0, (int) $data['platform_fee']) : 0;
        $feeSource = $feeKnown ? 'manual' : $this->unknownFeeSource($channel);

        $prefix = match ($channel->code) {
            ChannelCode::Shopee => 'SHP',
            ChannelCode::TikTok => 'TTS',
            ChannelCode::OfflineEvent => 'EVT',
            default => 'WEB',
        };
        $orderNo = trim((string) ($data['order_number'] ?? ''));
        if ($orderNo === '') {
            $orderNo = $prefix.'-'.now('Asia/Jakarta')->format('YmdHis').'-'.random_int(10, 99);
        }

        $defaultStatus = $channel->code === ChannelCode::OfflineEvent
            ? UnifiedOrderStatus::Completed
            : UnifiedOrderStatus::ReadyToShip;
        $status = UnifiedOrderStatus::tryFrom((string) ($data['status'] ?? $defaultStatus->value))
            ?? $defaultStatus;

        $eventName = isset($data['event_name']) && trim((string) $data['event_name']) !== ''
            ? trim((string) $data['event_name'])
            : null;
        $shippingProvider = isset($data['shipping_provider']) && trim((string) $data['shipping_provider']) !== ''
            ? trim((string) $data['shipping_provider'])
            : ($eventName ?: $channel->code->value);
        $paymentMethod = isset($data['payment_method']) && trim((string) $data['payment_method']) !== ''
            ? trim((string) $data['payment_method'])
            : null;
        $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
            ? trim((string) $data['notes'])
            : null;
        $orderedAtIso = isset($data['ordered_at']) && trim((string) $data['ordered_at']) !== ''
            ? Carbon::parse((string) $data['ordered_at'], 'Asia/Jakarta')->setTime(12, 0)->toIso8601String()
            : now()->toIso8601String();

        return $sync->upsertNormalizedOrder($channel, [
            'external_order_id' => $orderNo,
            'order_number' => $orderNo,
            'status_unified' => $status,
            'status_raw' => $channel->code === ChannelCode::OfflineEvent && $eventName !== null
                ? 'EVENT: '.mb_substr($eventName, 0, 50)
                : strtoupper($status->value),
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'platform_fee' => $fee,
            'shipping_cost' => 0,
            'gross_amount' => $gross,
            'net_payout' => max(0, $gross - $fee),
            'fee_source' => $feeSource,
            'shipping_provider' => $shippingProvider,
            'shipping_service' => $paymentMethod,
            'airwaybill_number' => isset($data['airwaybill_number']) && trim((string) $data['airwaybill_number']) !== ''
                ? trim((string) $data['airwaybill_number'])
                : null,
            'buyer_name' => trim((string) $data['buyer_name']) ?: ($channel->code === ChannelCode::OfflineEvent ? 'Pengunjung Event' : 'Pembeli'),
            'buyer_phone' => isset($data['buyer_phone']) && trim((string) $data['buyer_phone']) !== ''
                ? trim((string) $data['buyer_phone'])
                : null,
            'shipping_city' => isset($data['shipping_city']) && trim((string) $data['shipping_city']) !== ''
                ? trim((string) $data['shipping_city'])
                : null,
            'ordered_at' => $orderedAtIso,
            'items' => $normalizedItems,
            'raw_payload' => array_filter([
                'source' => 'manual_entry',
                'channel' => $channel->code->value,
                'event_name' => $eventName,
                'payment_method' => $paymentMethod,
                'notes' => $notes,
                ...$extraPayload,
            ], fn ($v): bool => $v !== null),
        ], $affectStock);
    }

    public function canEditOrder(OmnichannelOrder $order): bool
    {
        $order->loadMissing('channel');
        $source = is_array($order->raw_payload) ? (string) ($order->raw_payload['source'] ?? '') : '';

        // Pesanan dari checkout gudang diubah lewat tab Checkout barang supaya stok tidak terhitung dua kali.
        if ($source === 'stock_checkout') {
            return false;
        }

        if ($order->channel?->code === ChannelCode::OfflineEvent) {
            return true;
        }

        return in_array($source, ['manual_entry', 'accurate_faktur', 'csv_import'], true);
    }

    /**
     * Perbarui data pesanan Event / Acara (Offline) maupun order manual / Accurate,
     * serta selaraskan selisih stok gudang dan metrik RFM pelanggan secara atomik.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateManualOrder(
        OmnichannelOrder $order,
        array $data,
        InventoryService $inventory,
        RfmAnalyzerService $rfm,
    ): OmnichannelOrder {
        if (! $this->canEditOrder($order)) {
            throw ValidationException::withMessages([
                'order' => 'Hanya pesanan Event / Acara (Offline) dan pesanan manual/impor yang dapat diedit langsung.',
            ]);
        }

        $order->loadMissing(['channel', 'customer', 'items.masterSku.bundleItems.component']);
        $beforeCounts = $inventory->snapshotActiveSkuCounts($order);
        $channel = $order->channel;

        $status = UnifiedOrderStatus::tryFrom((string) ($data['status'] ?? $order->status_unified->value))
            ?? $order->status_unified;

        $hasItems = is_array($data['items'] ?? null) && $data['items'] !== [];
        if ($hasItems) {
            [$normalizedItems, $subtotal] = $this->normalizeManualItems($data['items']);
        } else {
            $normalizedItems = null;
            $subtotal = (int) $order->subtotal;
        }

        $discount = array_key_exists('discount_amount', $data) && $data['discount_amount'] !== null
            ? max(0, min($subtotal, (int) $data['discount_amount']))
            : max(0, min($subtotal, (int) $order->discount_amount));
        $gross = max(0, $subtotal - $discount);
        $fee = array_key_exists('platform_fee', $data) && $data['platform_fee'] !== null
            ? max(0, (int) $data['platform_fee'])
            : max(0, (int) $order->platform_fee);

        $rawPayload = is_array($order->raw_payload) ? $order->raw_payload : [];
        $eventName = array_key_exists('event_name', $data)
            ? (trim((string) $data['event_name']) !== '' ? trim((string) $data['event_name']) : null)
            : ($rawPayload['event_name'] ?? null);
        $paymentMethod = array_key_exists('payment_method', $data)
            ? (trim((string) $data['payment_method']) !== '' ? trim((string) $data['payment_method']) : null)
            : ($rawPayload['payment_method'] ?? $order->shipping_service);
        $notes = array_key_exists('notes', $data)
            ? (trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null)
            : ($rawPayload['notes'] ?? null);

        $updatedPayload = array_filter([
            ...$rawPayload,
            'event_name' => $eventName,
            'payment_method' => $paymentMethod,
            'notes' => $notes,
            'updated_manually_at' => now()->toIso8601String(),
        ], fn ($v): bool => $v !== null);

        $orderedAt = isset($data['ordered_at']) && trim((string) $data['ordered_at']) !== ''
            ? Carbon::parse((string) $data['ordered_at'], 'Asia/Jakarta')->setTime(12, 0)->utc()
            : $order->ordered_at;

        $shippingProvider = array_key_exists('shipping_provider', $data)
            ? (trim((string) $data['shipping_provider']) !== '' ? trim((string) $data['shipping_provider']) : ($eventName ?: ($channel?->code->value ?? 'offline_event')))
            : ($order->shipping_provider ?: ($eventName ?: ($channel?->code->value ?? 'offline_event')));

        $buyerName = array_key_exists('buyer_name', $data) && trim((string) $data['buyer_name']) !== ''
            ? trim((string) $data['buyer_name'])
            : $order->buyer_name;

        DB::transaction(function () use (
            $order,
            $status,
            $normalizedItems,
            $subtotal,
            $discount,
            $gross,
            $fee,
            $eventName,
            $paymentMethod,
            $channel,
            $updatedPayload,
            $orderedAt,
            $shippingProvider,
            $buyerName,
            $data,
        ): void {
            $order->update([
                'status_unified' => $status,
                'status_raw' => $channel?->code === ChannelCode::OfflineEvent && $eventName !== null
                    ? 'EVENT: '.mb_substr($eventName, 0, 50)
                    : strtoupper($status->value),
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'platform_fee' => $fee,
                'gross_amount' => $gross,
                'net_payout' => max(0, $gross - $fee),
                'shipping_provider' => $shippingProvider,
                'shipping_service' => $paymentMethod,
                'airwaybill_number' => array_key_exists('airwaybill_number', $data)
                    ? (trim((string) $data['airwaybill_number']) !== '' ? trim((string) $data['airwaybill_number']) : null)
                    : $order->airwaybill_number,
                'buyer_name' => $buyerName,
                'buyer_phone' => array_key_exists('buyer_phone', $data)
                    ? (trim((string) $data['buyer_phone']) !== '' ? trim((string) $data['buyer_phone']) : null)
                    : $order->buyer_phone,
                'shipping_city' => array_key_exists('shipping_city', $data)
                    ? (trim((string) $data['shipping_city']) !== '' ? trim((string) $data['shipping_city']) : null)
                    : $order->shipping_city,
                'ordered_at' => $orderedAt,
                'completed_at' => $status === UnifiedOrderStatus::Completed ? ($order->completed_at ?? now()) : $order->completed_at,
                'cancelled_at' => $status === UnifiedOrderStatus::Cancelled ? ($order->cancelled_at ?? now()) : null,
                'raw_payload' => $updatedPayload,
            ]);

            if ($normalizedItems !== null) {
                $order->items()->delete();
                foreach ($normalizedItems as $item) {
                    $masterSku = MasterSku::query()->where('sku', $item['sku'])->first();
                    $order->items()->create([
                        'master_sku_id' => $masterSku?->id,
                        'sku' => $item['sku'],
                        'product_name' => $item['product_name'],
                        'variant_name' => $item['variant_name'],
                        'qty' => $item['qty'],
                        'unit_price' => $item['unit_price'],
                        'line_total' => $item['line_total'],
                    ]);
                }
            }

            if ($order->customer !== null) {
                $order->customer->update([
                    'name' => $buyerName,
                    'city' => $order->shipping_city,
                ]);
            }
        });

        $freshOrder = $order->fresh(['channel', 'customer', 'items.masterSku.bundleItems.component']) ?? $order;
        $inventory->reconcileEditedOrder($freshOrder, $beforeCounts);
        if ($freshOrder->customer !== null) {
            $rfm->recalculate($freshOrder->customer);
        }

        return $freshOrder;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawItems
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function normalizeManualItems(array $rawItems): array
    {
        $normalizedItems = [];
        $subtotal = 0;

        foreach ($rawItems as $row) {
            /** @var MasterSku $sku */
            $sku = MasterSku::query()->findOrFail((int) $row['master_sku_id']);
            $qty = max(1, (int) ($row['qty'] ?? 1));
            $unitPrice = isset($row['unit_price']) && $row['unit_price'] !== null && (int) $row['unit_price'] >= 0
                ? (int) $row['unit_price']
                : max(0, $sku->price);
            $rawLine = $unitPrice * $qty;
            $itemDiscount = max(0, min($rawLine, (int) ($row['discount_amount'] ?? 0)));
            $lineTotal = max(0, $rawLine - $itemDiscount);
            $subtotal += $lineTotal;

            $normalizedItems[] = [
                'sku' => $sku->sku,
                'product_name' => $sku->product_name,
                'variant_name' => $sku->variant_name,
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
            ];
        }

        return [$normalizedItems, $subtotal];
    }

    public function linkAllSellableSkus(Channel $channel): int
    {
        if (! $channel->code->isOnlineApi()) {
            return 0;
        }

        $sellable = MasterSku::query()
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->get();

        $linked = 0;
        foreach ($sellable as $sku) {
            ChannelListing::query()->updateOrCreate(
                [
                    'channel_id' => $channel->id,
                    'external_product_id' => strtoupper($channel->code->value).'-'.$sku->id,
                    'external_variant_id' => '',
                ],
                [
                    'master_sku_id' => $sku->id,
                    'external_sku' => $sku->sku,
                    'external_name' => $sku->name,
                    'channel_price' => $sku->price,
                    'sync_stock' => true,
                    'last_synced_stock' => max(0, $sku->effectiveStock() - $sku->safety_buffer),
                    'last_synced_at' => now(),
                ]
            );
            $linked++;
        }

        return $linked;
    }

    public function exportOrderTemplate(): BinaryFileResponse
    {
        return (new XlsxWriter('Impor Pesanan'))
            ->header([
                'order_number', 'sku', 'nama_produk', 'qty', 'harga_satuan', 'total_pembayaran',
                'biaya_admin', 'status_pesanan', 'buyer_name', 'buyer_phone', 'kota', 'no_resi',
            ])
            ->row([
                'SHP-20261204-001', 'JUNSOFW', 'Junso Daily Face Cleanser', 2, 279000, 558000,
                36270, 'READY_TO_SHIP', 'Sinta Dewi', '081234567890', 'Jakarta Selatan', 'SPXID0123456',
            ])
            ->row([
                'TTS-20261204-001', 'JUNSOSS', 'Junso Sun Shield Spray', 1, 389000, 389000,
                31120, 'COMPLETED', 'Budi Hartono', '081298765432', 'Bandung', 'JX99887766',
            ])
            ->download('template-impor-order-shopee-tiktok.xlsx');
    }

    private function mapStatus(string $raw): UnifiedOrderStatus
    {
        $u = strtoupper(trim($raw));
        if (str_contains($u, 'BATAL') || str_contains($u, 'CANCEL')) {
            return UnifiedOrderStatus::Cancelled;
        }
        if (str_contains($u, 'SELESAI') || str_contains($u, 'COMPLET') || str_contains($u, 'DELIVERED')) {
            return UnifiedOrderStatus::Completed;
        }
        if (str_contains($u, 'KIRIM') || str_contains($u, 'SHIPPED') || str_contains($u, 'TRANSIT')) {
            return UnifiedOrderStatus::Shipped;
        }
        if (str_contains($u, 'BELUM BAYAR') || str_contains($u, 'UNPAID') || str_contains($u, 'AWAITING_PAYMENT')) {
            return UnifiedOrderStatus::Unpaid;
        }
        if (str_contains($u, 'PROSES') || str_contains($u, 'PROCESS')) {
            return UnifiedOrderStatus::Processing;
        }

        return UnifiedOrderStatus::ReadyToShip;
    }

    private function normalizeHeader(string $header): string
    {
        $clean = strtolower(trim($header));
        $clean = preg_replace('/[^a-z0-9]+/', '_', $clean) ?? $clean;

        return trim($clean, '_');
    }

    /**
     * @param  array<int, string|null>  $row
     * @param  array<string, int>  $colIndex
     * @param  list<string>  $candidates
     */
    private function pick(array $row, array $colIndex, array $candidates): string
    {
        foreach ($candidates as $key) {
            if (isset($colIndex[$key])) {
                return (string) ($row[$colIndex[$key]] ?? '');
            }
        }

        return '';
    }

    private function parseInt(string $raw): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $clean = str_ireplace(['rp', 'idr', ' '], '', $trimmed);
        if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $clean) === 1) {
            return (int) round((float) str_replace(',', '.', str_replace('.', '', $clean)));
        }
        if (preg_match('/^-?\d+(,\d{1,4})$/', $clean) === 1) {
            return (int) round((float) str_replace(',', '.', $clean));
        }
        if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $clean) === 1) {
            return (int) round((float) str_replace(',', '', $clean));
        }
        if (preg_match('/^-?\d+(\.\d+)?$/', $clean) === 1) {
            return (int) round((float) $clean);
        }

        $clean = preg_replace('/[^\d\-]/', '', $clean) ?? '';

        return $clean !== '' && is_numeric($clean) ? (int) $clean : null;
    }

    /** Kanal marketplace tanpa angka potongan → pending (belum diketahui); kanal lain tidak dipotong. */
    private function unknownFeeSource(Channel $channel): string
    {
        return in_array($channel->code, [ChannelCode::TikTok, ChannelCode::Shopee], true) ? 'pending' : 'none';
    }
}
