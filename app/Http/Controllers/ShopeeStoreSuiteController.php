<?php

namespace App\Http\Controllers;

use App\Services\ShopeeStoreSuiteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShopeeStoreSuiteController extends Controller
{
    public function listings(ShopeeStoreSuiteService $suite): JsonResponse
    {
        return response()->json($suite->listings());
    }

    public function productDetail(string $itemId, ShopeeStoreSuiteService $suite): JsonResponse
    {
        return response()->json($suite->productDetail($itemId));
    }

    public function aiCopy(Request $request, ShopeeStoreSuiteService $suite): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:3000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json($suite->generateAiProductCopy(
            currentTitle: (string) $validated['title'],
            currentDescription: (string) ($validated['description'] ?? ''),
            notes: (string) ($validated['notes'] ?? ''),
        ));
    }

    public function updateProduct(Request $request, string $itemId, ShopeeStoreSuiteService $suite): JsonResponse
    {
        $validated = $request->validate([
            'item_name' => ['required', 'string', 'min:5', 'max:120'],
            'description' => ['required', 'string', 'min:20', 'max:5000'],
        ]);

        $res = $suite->updateProduct(
            itemId: $itemId,
            itemName: (string) $validated['item_name'],
            description: (string) $validated['description'],
            actor: $request->user(),
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function analytics(Request $request, ShopeeStoreSuiteService $suite): JsonResponse
    {
        $days = max(7, min(90, $request->integer('days', 30)));
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        return response()->json($suite->analytics($days, $canViewFinancials));
    }

    public function diagnose(Request $request, ShopeeStoreSuiteService $suite): JsonResponse
    {
        $days = max(7, min(90, $request->integer('days', 30)));
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        return response()->json($suite->diagnoseAnalytics($days, $canViewFinancials));
    }

    public function affiliate(ShopeeStoreSuiteService $suite): JsonResponse
    {
        return response()->json($suite->affiliateOverview());
    }
}
