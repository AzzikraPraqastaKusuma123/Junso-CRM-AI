<?php

namespace App\Http\Controllers;

use App\Enums\UnifiedOrderStatus;
use App\Models\OmnichannelOrder;
use App\Services\FulfillmentPackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class FulfillmentPackingController extends Controller
{
    public function shippingLabels(Request $request, FulfillmentPackingService $packing): Response
    {
        $rawIds = trim((string) $request->query('ids', ''));
        $ids = array_values(array_filter(array_map('intval', explode(',', $rawIds)), static fn (int $n): bool => $n > 0));

        if ($ids === []) {
            $ids = OmnichannelOrder::query()
                ->whereIn('status_unified', [UnifiedOrderStatus::ReadyToShip->value, UnifiedOrderStatus::Shipped->value])
                ->latest('ordered_at')
                ->limit(30)
                ->pluck('id')
                ->all();
        }

        $batch = $packing->buildBatchLabels(array_slice($ids, 0, 50));

        return Inertia::render('orders/shipping-labels', [
            'labels' => $batch['labels'],
            'printedAt' => now('Asia/Jakarta')->toIso8601String(),
        ]);
    }

    public function lookupScan(Request $request, FulfillmentPackingService $packing): JsonResponse
    {
        $code = (string) $request->query('code', '');

        return response()->json($packing->lookupByScanCode($code));
    }

    public function verifyScan(Request $request, OmnichannelOrder $order, FulfillmentPackingService $packing): JsonResponse
    {
        $validated = $request->validate([
            'scanned_awb' => ['nullable', 'string', 'max:120'],
            'scanned_counts' => ['required', 'array', 'min:1'],
            'scanned_counts.*' => ['integer', 'min:0', 'max:999'],
        ]);

        $res = $packing->verifyPackingScan(
            order: $order,
            scannedAwb: (string) ($validated['scanned_awb'] ?? ''),
            scannedCounts: (array) $validated['scanned_counts'],
            actor: $request->user(),
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }
}
