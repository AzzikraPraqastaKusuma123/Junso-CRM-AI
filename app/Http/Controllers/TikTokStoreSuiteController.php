<?php

namespace App\Http\Controllers;

use App\Services\TikTokStoreIntelligenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Controller JSON untuk 4 fitur lanjutan TikTok Shop (menggunakan scope aktif di JUNSO STORE):
 * 1. Editor Penjelasan/Deskripsi, Judul, dan Detail Produk TikTok + Bantu Tulis AI
 * 2. Analisis Performa Toko, Produk, Trafik, dan Bestselling TikTok + Diagnosis AI
 * 3. Sinkron Retur dan Refund TikTok ke Modul QC dan Komplain
 * 4. Pantauan Konten Kreator dan Pengingat Sampel Belum Upload Video
 */
class TikTokStoreSuiteController extends Controller
{
    public function productDetail(
        Request $request,
        string $productId,
        TikTokStoreIntelligenceService $suite,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,64}$/', $productId)) {
            return response()->json(['ok' => false, 'message' => 'ID produk tidak valid.', 'product' => null], 422);
        }

        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        return response()->json($suite->productDetail($productId, $canViewFinancials));
    }

    public function diagnoseProduct(
        string $productId,
        TikTokStoreIntelligenceService $suite,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,64}$/', $productId)) {
            return response()->json(['ok' => false, 'message' => 'ID produk tidak valid.', 'diagnosis' => null], 422);
        }

        return response()->json($suite->diagnoseProduct($productId));
    }

    public function generateAiProductCopy(
        Request $request,
        TikTokStoreIntelligenceService $suite,
    ): JsonResponse {
        $validated = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:255'],
            'current_description' => ['nullable', 'string', 'max:10000'],
            'category_path' => ['nullable', 'string', 'max:255'],
            'brand_name' => ['nullable', 'string', 'max:100'],
            'focus_notes' => ['nullable', 'string', 'max:500'],
        ], [
            'title.required' => 'Judul produk wajib diisi agar AI bisa menyusun penjelasan produk.',
        ]);

        return response()->json($suite->generateAiProductCopy($validated));
    }

    public function saveProductContent(
        Request $request,
        string $productId,
        TikTokStoreIntelligenceService $suite,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,64}$/', $productId)) {
            return response()->json(['ok' => false, 'message' => 'ID produk tidak valid.'], 422);
        }

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'min:5', 'max:255'],
            'description' => ['nullable', 'string', 'min:20', 'max:15000'],
            'package_weight_value' => ['nullable', 'numeric', 'min:1', 'max:100000'],
            'package_weight_unit' => ['nullable', 'in:GRAM,KILOGRAM,POUND'],
            'is_cod_allowed' => ['nullable', 'boolean'],
            'status_action' => ['nullable', 'in:activate,deactivate'],
        ]);

        $res = $suite->saveProductContent($productId, $validated, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function analytics(
        Request $request,
        TikTokStoreIntelligenceService $suite,
    ): JsonResponse {
        $days = max(7, min(30, $request->integer('days', 14)));
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        return response()->json($suite->analyticsOverview($days, $canViewFinancials));
    }

    public function diagnoseAnalytics(
        Request $request,
        TikTokStoreIntelligenceService $suite,
    ): JsonResponse {
        $days = max(7, min(30, $request->integer('days', 14)));
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        $res = $suite->diagnoseAnalytics($days, $canViewFinancials);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function returns(
        Request $request,
        TikTokStoreIntelligenceService $suite,
    ): JsonResponse {
        $days = max(7, min(90, $request->integer('days', 30)));
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;

        return response()->json($suite->listReturns($days, $canViewFinancials));
    }

    public function syncReturnsToQc(
        Request $request,
        TikTokStoreIntelligenceService $suite,
    ): JsonResponse {
        $days = max(7, min(90, $request->integer('days', 30)));
        $res = $suite->syncReturnsToQc($days, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function reviewReturn(
        Request $request,
        string $returnId,
        TikTokStoreIntelligenceService $suite,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,80}$/', $returnId)) {
            return response()->json(['ok' => false, 'message' => 'ID retur tidak valid.'], 422);
        }

        $validated = $request->validate([
            'action' => ['required', 'in:approve,reject'],
            'decision' => ['nullable', 'string', 'max:60'],
            'reject_reason' => ['nullable', 'string', 'max:120'],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);

        $res = $suite->reviewReturn(
            returnId: $returnId,
            action: (string) $validated['action'],
            decision: isset($validated['decision']) ? (string) $validated['decision'] : null,
            rejectReason: isset($validated['reject_reason']) ? (string) $validated['reject_reason'] : null,
            comment: isset($validated['comment']) ? (string) $validated['comment'] : null,
            actor: $request->user(),
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function reviewCancellation(
        Request $request,
        string $cancelId,
        TikTokStoreIntelligenceService $suite,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,80}$/', $cancelId)) {
            return response()->json(['ok' => false, 'message' => 'ID pembatalan tidak valid.'], 422);
        }

        $validated = $request->validate([
            'action' => ['required', 'in:approve,reject'],
            'reject_reason' => ['nullable', 'string', 'max:120'],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);

        $res = $suite->reviewCancellation(
            cancelId: $cancelId,
            action: (string) $validated['action'],
            rejectReason: isset($validated['reject_reason']) ? (string) $validated['reject_reason'] : null,
            comment: isset($validated['comment']) ? (string) $validated['comment'] : null,
            actor: $request->user(),
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function creatorContent(TikTokStoreIntelligenceService $suite): JsonResponse
    {
        return response()->json($suite->creatorContentMonitor());
    }

    public function remindPendingSamples(
        Request $request,
        TikTokStoreIntelligenceService $suite,
    ): JsonResponse {
        $res = $suite->notifyPendingSampleCreators($request->user(), true);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }
}
