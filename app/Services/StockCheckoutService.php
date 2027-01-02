<?php

namespace App\Services;

use App\Enums\ChannelCode;
use App\Enums\UnifiedOrderStatus;
use App\Models\BoothEvent;
use App\Models\Channel;
use App\Models\InventoryMovement;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\StockCheckout;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Checkout COD di acara event: rekap pembelian dengan nama pembeli dan list barang.
 * Stok acara ditahan saat dibuat, gudang menekan Konfirmasi COD sehingga pesanan Selesai
 * dan masuk omzet. Batal mengembalikan stok ke acara.
 */
class StockCheckoutService
{
    public const SOURCE = 'checkout';

    public const SOURCE_CANCEL = 'checkout_cancel';

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly WarehouseService $warehouses,
        private readonly MarketplaceOrderImportService $orders,
        private readonly OmnichannelSyncService $sync,
        private readonly RfmAnalyzerService $rfm,
        private readonly BoothEventService $events,
    ) {}

    /**
     * @param  array{buyer_name: string, buyer_phone?: ?string, note?: ?string, items: list<array{master_sku_id: int, qty: int, unit_price?: ?int}>}  $data
     *
     * @throws ValidationException
     */
    public function create(BoothEvent $event, array $data, User $user): StockCheckout
    {
        $items = $data['items'];
        $warehouse = Warehouse::event();

        return DB::transaction(function () use ($event, $warehouse, $data, $items, $user): StockCheckout {
            // Kunci acara dan SKU dulu supaya dua checkout bersamaan tidak memakai stok yang sama.
            $event = BoothEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($event->status !== BoothEvent::RUNNING) {
                throw ValidationException::withMessages([
                    'booth_event_id' => $event->status === BoothEvent::PREPARING
                        ? "Acara {$event->name} belum dimulai."
                        : "Acara {$event->name} sudah selesai.",
                ]);
            }

            $needs = $this->warehouses->physicalNeeds($items);
            MasterSku::query()->whereIn('id', array_keys($needs))->lockForUpdate()->get();

            $remaining = $this->events->remaining($event);
            $short = [];
            foreach ($needs as $id => $need) {
                if (! array_key_exists($id, $remaining)) {
                    $short[] = "{$need['sku']->name} belum diinput ke stok acara";
                } elseif ($need['qty'] > $remaining[$id]) {
                    $short[] = "{$need['sku']->name} butuh {$need['qty']}, sisa {$remaining[$id]}";
                }
            }
            if ($short !== []) {
                throw ValidationException::withMessages(['items' => "Stok acara {$event->name} kurang: ".implode('; ', $short).'.']);
            }

            $shortage = $this->warehouses->shortage($warehouse, $items);
            if ($shortage !== null) {
                throw ValidationException::withMessages(['items' => $shortage]);
            }

            $skus = MasterSku::query()->whereIn('id', array_column($items, 'master_sku_id'))->get()->keyBy('id');
            $rows = [];
            $totalQty = 0;
            $totalAmount = 0;
            foreach ($items as $item) {
                $sku = $skus->get((int) $item['master_sku_id']);
                $qty = (int) $item['qty'];
                $price = max(0, (int) ($item['unit_price'] ?? $sku?->price ?? 0));
                $rows[] = ['master_sku_id' => (int) $item['master_sku_id'], 'qty' => $qty, 'unit_price' => $price, 'line_total' => $qty * $price];
                $totalQty += $qty;
                $totalAmount += $qty * $price;
            }

            $checkout = StockCheckout::query()->create([
                'checkout_number' => $this->nextNumber(),
                'buyer_name' => trim($data['buyer_name']),
                'buyer_phone' => ($data['buyer_phone'] ?? null) ?: null,
                'warehouse_id' => $warehouse->id,
                'booth_event_id' => $event->id,
                'status' => StockCheckout::WAITING,
                'payment_method' => 'cod',
                'note' => ($data['note'] ?? null) ?: null,
                'total_qty' => $totalQty,
                'total_amount' => $totalAmount,
                'created_by' => $user->id,
            ]);
            $checkout->items()->createMany($rows);

            foreach ($needs as $need) {
                $this->inventory->adjustStock(
                    sku: $need['sku'],
                    delta: -$need['qty'],
                    source: self::SOURCE,
                    referenceId: $checkout->checkout_number.':sku:'.$need['sku']->sku,
                    note: "Checkout {$checkout->checkout_number} acara {$event->name} untuk {$checkout->buyer_name} oleh {$user->name}",
                    idempotent: true,
                    warehouse: $warehouse,
                    pushToChannels: false,
                );
            }

            $order = $this->createOrder($checkout, $event, $rows, $user);
            $checkout->update(['omnichannel_order_id' => $order->id]);

            return $checkout;
        });
    }

    /**
     * @throws ValidationException
     */
    public function complete(StockCheckout $checkout, User $user): StockCheckout
    {
        return DB::transaction(function () use ($checkout, $user): StockCheckout {
            /** @var StockCheckout $locked */
            $locked = StockCheckout::query()->lockForUpdate()->findOrFail($checkout->id);
            $this->ensureWaiting($locked);

            $locked->update([
                'status' => StockCheckout::DONE,
                'completed_by' => $user->id,
                'completed_at' => now(),
            ]);
            $this->syncOrderStatus($locked, UnifiedOrderStatus::Completed);

            return $locked->refresh();
        });
    }

    /**
     * Batal hanya sebelum Selesai. Stok kembali ke gudang yang dulu dipotong.
     *
     * @throws ValidationException
     */
    public function cancel(StockCheckout $checkout, User $user): StockCheckout
    {
        $restored = [];
        $result = DB::transaction(function () use ($checkout, $user, &$restored): StockCheckout {
            /** @var StockCheckout $locked */
            $locked = StockCheckout::query()->lockForUpdate()->findOrFail($checkout->id);
            $this->ensureWaiting($locked);

            $movements = InventoryMovement::query()
                ->with(['masterSku', 'warehouse'])
                ->where('source', self::SOURCE)
                ->where('reference_id', 'like', $locked->checkout_number.':sku:%')
                ->get();

            foreach ($movements as $movement) {
                if ($movement->masterSku === null || $movement->delta === 0) {
                    continue;
                }

                $this->inventory->adjustStock(
                    sku: $movement->masterSku,
                    delta: -$movement->delta,
                    source: self::SOURCE_CANCEL,
                    referenceId: $movement->reference_id,
                    note: "Batal checkout {$locked->checkout_number} oleh {$user->name}",
                    idempotent: true,
                    warehouse: $movement->warehouse,
                    pushToChannels: false,
                );
                $restored[] = $movement;
            }

            $locked->update([
                'status' => StockCheckout::CANCELLED,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
            ]);
            $this->syncOrderStatus($locked, UnifiedOrderStatus::Cancelled);

            return $locked->refresh();
        });

        foreach ($restored as $movement) {
            if ($movement->warehouse !== null) {
                $this->warehouses->pushIfOnlineChanged([$movement->warehouse], [$movement->masterSku]);
            }
        }

        return $result;
    }

    /**
     * Data halaman: daftar checkout beserta list barangnya.
     *
     * @return array{checkouts: list<array<string, mixed>>, counts: array<string, int>}
     */
    public function pageData(): array
    {
        $checkouts = StockCheckout::query()
            ->with(['items.masterSku:id,sku,name', 'warehouse:id,code,name', 'boothEvent:id,code,name', 'creator:id,name', 'completer:id,name', 'canceller:id,name'])
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [StockCheckout::WAITING])
            ->latest('id')
            ->limit(60)
            ->get()
            ->map(fn (StockCheckout $c): array => [
                'id' => $c->id,
                'checkout_number' => $c->checkout_number,
                'order_id' => $c->omnichannel_order_id,
                'buyer_name' => $c->buyer_name,
                'buyer_phone' => $c->buyer_phone,
                'warehouse' => $c->warehouse?->name,
                'warehouse_code' => $c->warehouse?->code,
                'event_id' => $c->booth_event_id,
                'event' => $c->boothEvent?->name,
                'payment_method' => $c->payment_method,
                'status' => $c->status,
                'status_label' => StockCheckout::STATUS_LABELS[$c->status] ?? $c->status,
                'note' => $c->note,
                'total_qty' => $c->total_qty,
                'total_amount' => $c->total_amount,
                'created_by' => $c->creator?->name,
                'created_at' => $c->created_at?->toIso8601String(),
                'completed_by' => $c->completer?->name,
                'completed_at' => $c->completed_at?->toIso8601String(),
                'cancelled_by' => $c->canceller?->name,
                'cancelled_at' => $c->cancelled_at?->toIso8601String(),
                'items' => $c->items->map(fn ($i): array => [
                    'name' => $i->masterSku?->name ?? 'Barang',
                    'sku' => $i->masterSku?->sku,
                    'qty' => $i->qty,
                    'unit_price' => $i->unit_price,
                    'line_total' => $i->line_total,
                ])->values()->all(),
            ])
            ->all();

        $counts = StockCheckout::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($n): int => (int) $n)
            ->all();

        return ['checkouts' => $checkouts, 'counts' => $counts];
    }

    /**
     * Catat checkout sebagai pesanan kanal Offline Event berstatus Belum dibayar.
     * Setelah Konfirmasi COD statusnya Selesai sehingga baru masuk omzet.
     * Stok tidak dipotong lagi karena checkout sudah menahannya.
     *
     * @param  list<array{master_sku_id: int, qty: int, unit_price: int, line_total: int}>  $rows
     */
    private function createOrder(StockCheckout $checkout, BoothEvent $event, array $rows, User $user): OmnichannelOrder
    {
        $this->sync->ensureDefaultChannels();
        /** @var Channel $channel */
        $channel = Channel::query()->where('code', ChannelCode::OfflineEvent->value)->firstOrFail();

        $notes = trim(($checkout->note ? $checkout->note.' · ' : '')."Checkout COD acara {$event->name} oleh {$user->name}");

        return $this->orders->createManualOrder($channel, [
            'order_number' => $checkout->checkout_number,
            'status' => UnifiedOrderStatus::Unpaid->value,
            'buyer_name' => $checkout->buyer_name,
            'buyer_phone' => $checkout->buyer_phone,
            'shipping_provider' => 'Acara '.$event->name,
            'event_name' => $event->name,
            'payment_method' => 'COD',
            'notes' => $notes,
            'items' => array_map(fn (array $r): array => [
                'master_sku_id' => $r['master_sku_id'],
                'qty' => $r['qty'],
                'unit_price' => $r['unit_price'],
            ], $rows),
        ], $this->sync, affectStock: false, extraPayload: [
            'source' => 'stock_checkout',
            'checkout_number' => $checkout->checkout_number,
            'warehouse' => Warehouse::EVENT,
            'booth_event_id' => $event->id,
        ]);
    }

    private function syncOrderStatus(StockCheckout $checkout, UnifiedOrderStatus $status): void
    {
        $order = $checkout->order()->with('customer')->first();
        if ($order === null) {
            return;
        }

        $order->update([
            'status_unified' => $status->value,
            'status_raw' => strtoupper($status->value),
        ]);

        if ($order->customer !== null) {
            $this->rfm->recalculate($order->customer);
        }
    }

    private function ensureWaiting(StockCheckout $checkout): void
    {
        if ($checkout->status !== StockCheckout::WAITING) {
            throw ValidationException::withMessages([
                'checkout' => "Checkout {$checkout->checkout_number} sudah ".mb_strtolower(StockCheckout::STATUS_LABELS[$checkout->status] ?? $checkout->status).'.',
            ]);
        }
    }

    private function nextNumber(): string
    {
        $prefix = 'CKO-'.now('Asia/Jakarta')->format('Ymd').'-';
        $last = StockCheckout::query()->where('checkout_number', 'like', $prefix.'%')->lockForUpdate()->count();

        return $prefix.str_pad((string) ($last + 1), 3, '0', STR_PAD_LEFT);
    }
}
