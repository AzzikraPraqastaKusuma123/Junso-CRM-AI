<?php

namespace App\Http\Controllers;

use App\Models\ReturnInspection;
use App\Services\ReturnInspectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReturnInspectionController extends Controller
{
    public function index(Request $request, ReturnInspectionService $returns): JsonResponse
    {
        $disposition = (string) $request->query('disposition', 'all');
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        return response()->json($returns->listInspections($disposition, $canViewFinancials));
    }

    public function syncShopee(Request $request, ReturnInspectionService $returns): JsonResponse
    {
        $days = max(1, min(90, $request->integer('days', 30)));
        $res = $returns->syncShopeeReturns($days, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function store(Request $request, ReturnInspectionService $returns): JsonResponse
    {
        $validated = $request->validate([
            'channel_code' => ['required', 'in:tiktok,shopee,web_junso,offline_event'],
            'order_number' => ['required', 'string', 'max:100'],
            'master_sku_id' => ['nullable', 'integer', 'exists:master_skus,id'],
            'sku' => ['nullable', 'string', 'max:80'],
            'product_name' => ['required', 'string', 'max:200'],
            'qty' => ['required', 'integer', 'min:1', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $record = $returns->createManualReturn($validated, $request->user());

        return response()->json(['ok' => true, 'message' => 'Retur fisik masuk ke antrean inspeksi gudang.', 'id' => $record->id]);
    }

    public function decide(Request $request, ReturnInspection $inspection, ReturnInspectionService $returns): JsonResponse
    {
        $validated = $request->validate([
            'condition' => ['required', 'in:good,damaged,expired'],
            'disposition' => ['required', 'in:restocked,write_off'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $res = $returns->decide(
            inspection: $inspection,
            condition: (string) $validated['condition'],
            disposition: (string) $validated['disposition'],
            notes: isset($validated['notes']) ? (string) $validated['notes'] : null,
            actor: $request->user(),
        );

        return response()->json([
            'ok' => $res['ok'],
            'message' => $res['message'],
            'disposition' => $res['inspection']->disposition,
        ], $res['ok'] ? 200 : 422);
    }
}
