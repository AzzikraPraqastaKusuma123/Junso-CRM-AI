<?php

namespace App\Services;

use App\Models\BoothEvent;
use App\Models\BoothEventItem;
use App\Models\BoothEventStockLog;
use App\Models\MasterSku;
use App\Models\StockCheckout;
use App\Models\StockCheckoutItem;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Acara event: Owner membuat acara, menginput stok produk yang dibawa,
 * memulai acara, lalu menutupnya. Stok acara tetap berada di gudang Acara Event
 * tetapi ditahan khusus untuk acara itu sampai acara ditutup.
 */
class BoothEventService
{
    /**
     * @param  array{name: string, location?: ?string, starts_on: string, ends_on?: ?string, note?: ?string}  $data
     */
    public function create(array $data, User $user): BoothEvent
    {
        return DB::transaction(fn (): BoothEvent => BoothEvent::query()->create([
            'code' => $this->nextCode(),
            'name' => trim($data['name']),
            'location' => ($data['location'] ?? null) ?: null,
            'starts_on' => $data['starts_on'],
            'ends_on' => ($data['ends_on'] ?? null) ?: null,
            'note' => ($data['note'] ?? null) ?: null,
            'status' => BoothEvent::PREPARING,
            'created_by' => $user->id,
        ]));
    }

    /**
     * Tambah stok produk ke acara. Jumlahnya tidak boleh melebihi stok bebas gudang Acara Event,
     * yaitu stok gudang dikurangi stok yang sudah ditahan acara lain yang belum ditutup.
     *
     * @param  list<array{master_sku_id: int, qty: int}>  $items
     *
     * @throws ValidationException
     */
    public function addStock(BoothEvent $event, array $items, User $user, ?string $note = null): int
    {
        return DB::transaction(function () use ($event, $items, $user, $note): int {
            $event = BoothEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if (! $event->isOpen()) {
                throw ValidationException::withMessages(['event' => "Acara {$event->name} sudah selesai, stok tidak bisa ditambah."]);
            }

            $warehouse = Warehouse::event();
            $skus = MasterSku::query()
                ->whereIn('id', array_column($items, 'master_sku_id'))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $free = $this->freeStock($warehouse);

            foreach ($items as $i => $item) {
                $sku = $skus->get((int) $item['master_sku_id']);
                $qty = (int) $item['qty'];
                if ($sku === null || $sku->is_bundle) {
                    throw ValidationException::withMessages(["items.{$i}.master_sku_id" => 'Pilih produk satuan, bukan paket.']);
                }
                $have = $free[$sku->id] ?? 0;
                if ($qty > $have) {
                    throw ValidationException::withMessages([
                        "items.{$i}.qty" => "Stok {$sku->name} di gudang {$warehouse->name} yang belum dipakai acara lain tinggal {$have}. Pindahkan stok dari Toko Online dulu kalau kurang.",
                    ]);
                }
            }

            foreach ($items as $item) {
                $row = BoothEventItem::query()->firstOrCreate(
                    ['booth_event_id' => $event->id, 'master_sku_id' => (int) $item['master_sku_id']],
                    ['qty_allocated' => 0],
                );
                $row->increment('qty_allocated', (int) $item['qty']);

                BoothEventStockLog::query()->create([
                    'booth_event_id' => $event->id,
                    'master_sku_id' => (int) $item['master_sku_id'],
                    'qty' => (int) $item['qty'],
                    'user_id' => $user->id,
                    'note' => ($note ?? null) ?: null,
                ]);
            }

            return count($items);
        });
    }

    /**
     * @throws ValidationException
     */
    public function start(BoothEvent $event, User $user): BoothEvent
    {
        if ($event->status !== BoothEvent::PREPARING) {
            throw ValidationException::withMessages(['event' => "Acara {$event->name} tidak dalam tahap persiapan."]);
        }
        if ((int) $event->items()->sum('qty_allocated') <= 0) {
            throw ValidationException::withMessages(['event' => 'Input stok produk acara dulu sebelum acara dimulai.']);
        }

        $event->update(['status' => BoothEvent::RUNNING, 'started_by' => $user->id, 'started_at' => now()]);

        return $event;
    }

    /**
     * Tutup acara. Semua checkout harus sudah dikonfirmasi atau dibatalkan.
     * Sisa stok otomatis kembali bebas di gudang Acara Event.
     *
     * @throws ValidationException
     */
    public function close(BoothEvent $event, User $user): BoothEvent
    {
        return DB::transaction(function () use ($event, $user): BoothEvent {
            $event = BoothEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if (! $event->isOpen()) {
                throw ValidationException::withMessages(['event' => "Acara {$event->name} sudah selesai."]);
            }

            $waiting = $event->checkouts()->where('status', StockCheckout::WAITING)->count();
            if ($waiting > 0) {
                throw ValidationException::withMessages([
                    'event' => "Masih ada {$waiting} checkout yang menunggu konfirmasi. Konfirmasi COD atau batalkan dulu.",
                ]);
            }

            $used = $this->usage([$event->id])[$event->id] ?? [];
            foreach ($event->items as $item) {
                $sold = (int) ($used[$item->master_sku_id]['sold'] ?? 0);
                $item->update([
                    'qty_sold' => $sold,
                    'qty_returned' => max(0, $item->qty_allocated - $sold),
                ]);
            }

            $event->update(['status' => BoothEvent::CLOSED, 'closed_by' => $user->id, 'closed_at' => now()]);

            return $event;
        });
    }

    /**
     * Sisa stok acara per produk yang masih bisa di-checkout.
     *
     * @return array<int, int>
     */
    public function remaining(BoothEvent $event): array
    {
        $used = $this->usage([$event->id])[$event->id] ?? [];

        return $event->items()->get()->mapWithKeys(fn (BoothEventItem $item): array => [
            $item->master_sku_id => max(0, $item->qty_allocated
                - (int) ($used[$item->master_sku_id]['sold'] ?? 0)
                - (int) ($used[$item->master_sku_id]['waiting'] ?? 0)),
        ])->all();
    }

    /**
     * Stok yang sedang ditahan semua acara yang belum ditutup, per produk.
     *
     * @return array<int, int>
     */
    public function reserved(?int $exceptEventId = null): array
    {
        $events = BoothEvent::query()
            ->where('status', '!=', BoothEvent::CLOSED)
            ->when($exceptEventId !== null, fn ($q) => $q->whereKeyNot($exceptEventId))
            ->with('items')
            ->get();
        $usage = $this->usage($events->pluck('id')->all());
        $reserved = [];

        foreach ($events as $event) {
            foreach ($event->items as $item) {
                $used = $usage[$event->id][$item->master_sku_id] ?? ['sold' => 0, 'waiting' => 0];
                $left = max(0, $item->qty_allocated - $used['sold'] - $used['waiting']);
                $reserved[$item->master_sku_id] = ($reserved[$item->master_sku_id] ?? 0) + $left;
            }
        }

        return $reserved;
    }

    /**
     * Stok gudang Acara Event yang belum ditahan acara mana pun.
     *
     * @return array<int, int>
     */
    public function freeStock(Warehouse $warehouse): array
    {
        $reserved = $this->reserved();
        $free = [];
        foreach ($warehouse->qtyMap() as $skuId => $qty) {
            $free[$skuId] = max(0, (int) $qty - ($reserved[$skuId] ?? 0));
        }

        return $free;
    }

    /**
     * Jumlah terjual dan menunggu per acara per produk dari checkout yang tidak dibatalkan.
     *
     * @param  list<int>  $eventIds
     * @return array<int, array<int, array{sold: int, waiting: int}>>
     */
    public function usage(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }

        $rows = StockCheckoutItem::query()
            ->join('stock_checkouts', 'stock_checkouts.id', '=', 'stock_checkout_items.stock_checkout_id')
            ->whereIn('stock_checkouts.booth_event_id', $eventIds)
            ->whereIn('stock_checkouts.status', [StockCheckout::WAITING, StockCheckout::DONE])
            ->groupBy('stock_checkouts.booth_event_id', 'stock_checkout_items.master_sku_id', 'stock_checkouts.status')
            ->selectRaw('stock_checkouts.booth_event_id as event_id, stock_checkout_items.master_sku_id as sku_id, stock_checkouts.status as status, SUM(stock_checkout_items.qty) as qty')
            ->get();

        // Uraikan SKU bundle ke komponen fisiknya agar pemakaian & sisa alokasi acara akurat.
        $skuIds = $rows->pluck('sku_id')->unique()->filter()->all();
        $bundles = $skuIds !== []
            ? MasterSku::query()->with('bundleItems')->whereIn('id', $skuIds)->where('is_bundle', true)->get()->keyBy('id')
            : collect();

        $usage = [];
        foreach ($rows as $row) {
            $key = $row->status === StockCheckout::DONE ? 'sold' : 'waiting';
            $eventId = (int) $row->event_id;
            $skuId = (int) $row->sku_id;
            $qty = (int) $row->qty;

            $bundle = $bundles->get($skuId);
            if ($bundle !== null && $bundle->bundleItems->isNotEmpty()) {
                foreach ($bundle->bundleItems as $part) {
                    $compId = (int) $part->component_sku_id;
                    $usage[$eventId][$compId] ??= ['sold' => 0, 'waiting' => 0];
                    $usage[$eventId][$compId][$key] += $qty * max(1, (int) $part->qty);
                }

                continue;
            }

            $usage[$eventId][$skuId] ??= ['sold' => 0, 'waiting' => 0];
            $usage[$eventId][$skuId][$key] += $qty;
        }

        return $usage;
    }

    /**
     * Data halaman: daftar acara dengan hitungan per produk dan pilihan produk untuk input stok.
     *
     * @return array{events: list<array<string, mixed>>, skus: list<array<string, mixed>>, warehouse: string}
     */
    public function pageData(): array
    {
        $events = BoothEvent::query()
            ->with(['items.masterSku:id,sku,name,price', 'creator:id,name', 'starter:id,name', 'closer:id,name', 'stockLogs' => fn ($q) => $q->with(['masterSku:id,name', 'user:id,name'])->latest('id')])
            ->orderByRaw('CASE status WHEN ? THEN 0 WHEN ? THEN 1 ELSE 2 END', [BoothEvent::RUNNING, BoothEvent::PREPARING])
            ->latest('starts_on')
            ->latest('id')
            ->limit(30)
            ->get();

        $usage = $this->usage($events->pluck('id')->all());
        $money = StockCheckout::query()
            ->whereIn('booth_event_id', $events->pluck('id'))
            ->whereIn('status', [StockCheckout::WAITING, StockCheckout::DONE])
            ->groupBy('booth_event_id', 'status')
            ->selectRaw('booth_event_id, status, COUNT(*) as total, SUM(total_amount) as amount')
            ->get()
            ->groupBy('booth_event_id');

        $rows = $events->map(function (BoothEvent $e) use ($usage, $money): array {
            $items = $e->items->map(function (BoothEventItem $i) use ($usage, $e): array {
                $used = $usage[$e->id][$i->master_sku_id] ?? ['sold' => 0, 'waiting' => 0];

                return [
                    'master_sku_id' => $i->master_sku_id,
                    'sku' => $i->masterSku?->sku,
                    'name' => $i->masterSku?->name ?? 'Produk',
                    'price' => (int) ($i->masterSku?->price ?? 0),
                    'allocated' => $i->qty_allocated,
                    'sold' => $used['sold'],
                    'waiting' => $used['waiting'],
                    'remaining' => max(0, $i->qty_allocated - $used['sold'] - $used['waiting']),
                    'returned' => $i->qty_returned,
                ];
            })->sortBy('name')->values()->all();

            $byStatus = ($money->get($e->id) ?? collect())->keyBy('status');

            return [
                'id' => $e->id,
                'code' => $e->code,
                'name' => $e->name,
                'location' => $e->location,
                'starts_on' => $e->starts_on?->toDateString(),
                'ends_on' => $e->ends_on?->toDateString(),
                'note' => $e->note,
                'status' => $e->status,
                'status_label' => BoothEvent::STATUS_LABELS[$e->status] ?? $e->status,
                'created_by' => $e->creator?->name,
                'created_at' => $e->created_at?->toIso8601String(),
                'started_by' => $e->starter?->name,
                'started_at' => $e->started_at?->toIso8601String(),
                'closed_by' => $e->closer?->name,
                'closed_at' => $e->closed_at?->toIso8601String(),
                'items' => $items,
                'totals' => [
                    'allocated' => array_sum(array_column($items, 'allocated')),
                    'sold' => array_sum(array_column($items, 'sold')),
                    'waiting' => array_sum(array_column($items, 'waiting')),
                    'remaining' => array_sum(array_column($items, 'remaining')),
                    'buyers' => (int) ($byStatus->get(StockCheckout::DONE)?->total ?? 0),
                    'cod_total' => (int) ($byStatus->get(StockCheckout::DONE)?->amount ?? 0),
                    'waiting_checkouts' => (int) ($byStatus->get(StockCheckout::WAITING)?->total ?? 0),
                ],
                'logs' => $e->stockLogs->take(30)->map(fn (BoothEventStockLog $l): array => [
                    'name' => $l->masterSku?->name ?? 'Produk',
                    'qty' => $l->qty,
                    'by' => $l->user?->name,
                    'note' => $l->note,
                    'at' => $l->created_at?->toIso8601String(),
                ])->values()->all(),
            ];
        })->values()->all();

        $warehouse = Warehouse::event();
        $map = $warehouse->qtyMap();
        $reserved = $this->reserved();

        $skus = MasterSku::query()
            ->where('is_active', true)
            ->where('is_bundle', false)
            ->orderByRaw('CASE WHEN is_sellable = 1 THEN 0 ELSE 1 END')
            ->orderBy('name')
            ->get(['id', 'sku', 'name'])
            ->map(fn (MasterSku $s): array => [
                'id' => $s->id,
                'sku' => $s->sku,
                'name' => $s->name,
                'warehouse_qty' => (int) ($map[$s->id] ?? 0),
                'reserved' => (int) ($reserved[$s->id] ?? 0),
                'free' => max(0, (int) ($map[$s->id] ?? 0) - (int) ($reserved[$s->id] ?? 0)),
            ])
            ->values()
            ->all();

        return ['events' => $rows, 'skus' => $skus, 'warehouse' => $warehouse->name];
    }

    private function nextCode(): string
    {
        $prefix = 'ACR-'.now('Asia/Jakarta')->format('Ymd').'-';
        $count = BoothEvent::query()->where('code', 'like', $prefix.'%')->lockForUpdate()->count();

        return $prefix.str_pad((string) ($count + 1), 2, '0', STR_PAD_LEFT);
    }
}
