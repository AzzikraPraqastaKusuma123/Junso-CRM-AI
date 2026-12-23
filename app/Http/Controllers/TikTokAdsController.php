<?php

namespace App\Http\Controllers;

use App\Services\MetaAdsSyncService;
use App\Services\TikTokAdsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TikTokAdsController extends Controller
{
    public function summary(Request $request, TikTokAdsService $ads): JsonResponse
    {
        $days = max(7, min(90, $request->integer('days', 30)));

        return response()->json($ads->blendedRoasSummary($days));
    }

    public function sync(Request $request, TikTokAdsService $ads): JsonResponse
    {
        $days = max(1, min(90, $request->integer('days', 30)));
        $res = $ads->syncCampaignMetrics($days, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function syncMeta(Request $request, MetaAdsSyncService $metaAds): JsonResponse
    {
        $days = max(1, min(90, $request->integer('days', 30)));
        $res = $metaAds->syncAdSpend($days, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function storeManual(Request $request, TikTokAdsService $ads): JsonResponse
    {
        $validated = $request->validate([
            'platform' => ['required', 'in:tiktok_ads,meta_ads,shopee_ads'],
            'campaign_name' => ['required', 'string', 'max:200'],
            'stat_date' => ['required', 'date'],
            'spend' => ['required', 'integer', 'min:0'],
            'attributed_gmv' => ['nullable', 'integer', 'min:0'],
            'impressions' => ['nullable', 'integer', 'min:0'],
            'clicks' => ['nullable', 'integer', 'min:0'],
            'conversions' => ['nullable', 'integer', 'min:0'],
        ]);

        $record = $ads->storeManualRecord($validated);

        return response()->json(['ok' => true, 'message' => 'Data biaya iklan tersimpan.', 'id' => $record->id]);
    }
}
