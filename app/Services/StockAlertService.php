<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\ActivityEvent;
use App\Models\MasterSku;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\Push\WebPushService;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Pemantau stok menipis (<= batas minimum) dan stok habis (0 pcs).
 * Mengirim pemberitahuan anti-spam ke Lonceng Notifikasi, Alert Sistem (Telegram/Email),
 * dan Push HP, lalu otomatis menutup peringatan ketika stok diisi ulang.
 */
class StockAlertService
{
    /** Batas minimum bawaan untuk produk jual aktif jika safety_buffer belum diset (0). */
    public const DEFAULT_LOW_THRESHOLD = 5;

    /** Jeda minimal antar notifikasi lonceng/push untuk SKU & level yang sama. */
    private const NOTIFY_COOLDOWN_HOURS = 6;

    public function __construct(
        private readonly SystemAlertService $alerts,
        private readonly ActivityService $activity,
        private readonly WebPushService $webPush,
    ) {}

    public function thresholdFor(MasterSku $sku): int
    {
        if ($sku->safety_buffer > 0) {
            return (int) $sku->safety_buffer;
        }

        return $sku->is_sellable ? self::DEFAULT_LOW_THRESHOLD : 0;
    }

    /**
     * @return 'out_of_stock'|'low_stock'|'ok'
     */
    public function statusFor(MasterSku $sku): string
    {
        if (! $sku->is_active) {
            return 'ok';
        }

        $stock = $sku->effectiveStock();
        $threshold = $this->thresholdFor($sku);

        if ($sku->is_sellable && $stock <= 0) {
            return 'out_of_stock';
        }

        if ($threshold > 0 && $stock <= $threshold) {
            return 'low_stock';
        }

        return 'ok';
    }

    /**
     * Evaluasi 1 SKU (beserta bundle yang memakai SKU ini sebagai komponen).
     *
     * @return array{out_of_stock: int, low_stock: int, resolved: int}
     */
    public function evaluateSku(MasterSku $sku, bool $sendPush = true): array
    {
        if (! Schema::hasTable('master_skus')) {
            return ['out_of_stock' => 0, 'low_stock' => 0, 'resolved' => 0];
        }

        $sku->loadMissing(['bundleItems.component', 'usedInBundles.bundle.bundleItems.component']);

        $targets = collect([$sku]);
        foreach ($sku->usedInBundles as $usage) {
            if ($usage->bundle !== null) {
                $targets->push($usage->bundle);
            }
        }

        $stats = ['out_of_stock' => 0, 'low_stock' => 0, 'resolved' => 0];

        foreach ($targets->unique('id') as $target) {
            $res = $this->evaluateSingle($target, $sendPush);
            if ($res === 'out_of_stock') {
                $stats['out_of_stock']++;
            } elseif ($res === 'low_stock') {
                $stats['low_stock']++;
            } elseif ($res === 'resolved') {
                $stats['resolved']++;
            }
        }

        return $stats;
    }

    /**
     * Pindai seluruh SKU aktif (untuk scheduler berkala atau pengecekan menyeluruh).
     *
     * @return array{out_of_stock: int, low_stock: int, resolved: int}
     */
    public function evaluateAll(bool $sendPush = false): array
    {
        if (! Schema::hasTable('master_skus')) {
            return ['out_of_stock' => 0, 'low_stock' => 0, 'resolved' => 0];
        }

        $stats = ['out_of_stock' => 0, 'low_stock' => 0, 'resolved' => 0];

        $skus = MasterSku::query()
            ->with('bundleItems.component')
            ->get();

        foreach ($skus as $sku) {
            $res = $this->evaluateSingle($sku, $sendPush);
            if ($res === 'out_of_stock') {
                $stats['out_of_stock']++;
            } elseif ($res === 'low_stock') {
                $stats['low_stock']++;
            } elseif ($res === 'resolved') {
                $stats['resolved']++;
            }
        }

        return $stats;
    }

    /**
     * Ringkasan stok habis & menipis untuk dropdown lonceng dan banner halaman Gudang.
     *
     * @return array{
     *   out_of_stock_count: int,
     *   low_stock_count: int,
     *   total_count: int,
     *   items: list<array{id: int, sku: string, name: string, stock: int, threshold: int, status: string}>
     * }
     */
    public function summary(int $limit = 6): array
    {
        if (! Schema::hasTable('master_skus')) {
            return [
                'out_of_stock_count' => 0,
                'low_stock_count' => 0,
                'total_count' => 0,
                'items' => [],
            ];
        }

        $skus = MasterSku::query()
            ->with('bundleItems.component')
            ->where('is_active', true)
            ->get(['id', 'sku', 'name', 'stock_on_hand', 'safety_buffer', 'is_bundle', 'is_sellable', 'is_active']);

        $flagged = [];
        $outCount = 0;
        $lowCount = 0;

        foreach ($skus as $sku) {
            $status = $this->statusFor($sku);
            if ($status === 'ok') {
                continue;
            }

            if ($status === 'out_of_stock') {
                $outCount++;
            } else {
                $lowCount++;
            }

            $flagged[] = [
                'id' => $sku->id,
                'sku' => $sku->sku,
                'name' => $sku->name,
                'stock' => $sku->effectiveStock(),
                'threshold' => $this->thresholdFor($sku),
                'status' => $status,
            ];
        }

        usort($flagged, static function (array $a, array $b): int {
            $prioA = $a['status'] === 'out_of_stock' ? 0 : 1;
            $prioB = $b['status'] === 'out_of_stock' ? 0 : 1;
            if ($prioA !== $prioB) {
                return $prioA <=> $prioB;
            }

            return $a['stock'] <=> $b['stock'];
        });

        return [
            'out_of_stock_count' => $outCount,
            'low_stock_count' => $lowCount,
            'total_count' => $outCount + $lowCount,
            'items' => array_slice($flagged, 0, max(1, $limit)),
        ];
    }

    /**
     * @return 'out_of_stock'|'low_stock'|'resolved'|'unchanged'
     */
    private function evaluateSingle(MasterSku $sku, bool $sendPush): string
    {
        $status = $this->statusFor($sku);
        $stock = $sku->effectiveStock();
        $threshold = $this->thresholdFor($sku);
        $outCode = "stock.out.{$sku->id}";
        $lowCode = "stock.low.{$sku->id}";

        if ($status === 'ok') {
            $resolved = $this->alerts->resolveByCode($outCode, null, "Stok {$sku->sku} pulih kembali ({$stock} pcs).")
                + $this->alerts->resolveByCode($lowCode, null, "Stok {$sku->sku} kembali aman ({$stock} pcs).");

            return $resolved > 0 ? 'resolved' : 'unchanged';
        }

        if ($status === 'out_of_stock') {
            $title = "Stok habis: {$sku->name} ({$sku->sku})";
            $message = "Stok {$sku->name} ({$sku->sku}) sudah habis (0 pcs). Segera isi stok atau buat PO agar penjualan tidak terhenti.";

            $this->alerts->report(
                code: $outCode,
                title: $title,
                message: $message,
                channel: null,
                severity: SystemAlert::SEVERITY_CRITICAL,
                actionHint: 'Buka Stok Gudang lalu tambah stok atau buat PO di Gudang dan Acara.',
                actionUrl: '/inventory?filter=low_stock',
                context: ['master_sku_id' => $sku->id, 'sku' => $sku->sku, 'stock' => $stock, 'threshold' => $threshold],
            );
            $this->alerts->resolveByCode($lowCode, null, 'Meningkat menjadi peringatan stok habis (0 pcs).');

            $this->notifyRolesIfDue(
                actionKey: $outCode,
                title: $title,
                message: $message,
                sendPush: $sendPush,
            );

            return 'out_of_stock';
        }

        $title = "Stok mau habis: {$sku->name} ({$sku->sku})";
        $message = "Sisa stok {$sku->name} ({$sku->sku}) tinggal {$stock} pcs (batas minimum {$threshold} pcs). Segera siapkan restok.";

        $this->alerts->report(
            code: $lowCode,
            title: $title,
            message: $message,
            channel: null,
            severity: SystemAlert::SEVERITY_WARNING,
            actionHint: 'Buka Stok Gudang untuk cek perkiraan habis dan siapkan restok.',
            actionUrl: '/inventory?filter=low_stock',
            context: ['master_sku_id' => $sku->id, 'sku' => $sku->sku, 'stock' => $stock, 'threshold' => $threshold],
        );
        $this->alerts->resolveByCode($outCode, null, "Stok {$sku->sku} tidak lagi 0 pcs (sisa {$stock} pcs).");

        $this->notifyRolesIfDue(
            actionKey: $lowCode,
            title: $title,
            message: $message,
            sendPush: $sendPush,
        );

        return 'low_stock';
    }

    private function notifyRolesIfDue(string $actionKey, string $title, string $message, bool $sendPush): void
    {
        if (! Schema::hasTable('activity_events')) {
            return;
        }

        $recentlyNotified = ActivityEvent::query()
            ->where('action', $actionKey)
            ->where('created_at', '>=', now()->subHours(self::NOTIFY_COOLDOWN_HOURS))
            ->exists();

        if ($recentlyNotified) {
            return;
        }

        $link = '/inventory?filter=low_stock';
        $this->activity->record(null, 'Stok', $message, $message, $link, null, UserRole::Owner, $actionKey);
        $this->activity->record(null, 'Stok', $message, $message, $link, null, UserRole::Karyawan, $actionKey);

        if ($sendPush && ! app()->runningUnitTests()) {
            try {
                $userIds = User::query()
                    ->where('is_active', true)
                    ->whereIn('role', [UserRole::Owner->value, UserRole::Karyawan->value])
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();

                if ($userIds !== []) {
                    $this->webPush->sendToUsers($userIds, [
                        'title' => $title,
                        'body' => $message,
                        'url' => $link,
                        'tag' => $actionKey,
                    ]);
                }
            } catch (Throwable) {
                // Jangan ganggu transaksi stok bila layanan push sedang tidak terjangkau.
            }
        }
    }
}
