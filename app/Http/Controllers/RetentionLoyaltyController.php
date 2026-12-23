<?php

namespace App\Http\Controllers;

use App\Models\RetentionCampaign;
use App\Services\RetentionAndLoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class RetentionLoyaltyController extends Controller
{
    public function overview(RetentionAndLoyaltyService $service): JsonResponse
    {
        return response()->json($service->overview());
    }

    public function storeCampaign(Request $request, RetentionAndLoyaltyService $service): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'trigger_type' => ['required', 'in:repurchase_30d,at_risk_45d,vip_reward,abandoned_unpaid'],
            'min_days_since_order' => ['required', 'integer', 'min:0', 'max:365'],
            'max_days_since_order' => ['nullable', 'integer', 'min:1', 'max:730'],
            'voucher_code' => ['nullable', 'string', 'max:60'],
            'discount_label' => ['nullable', 'string', 'max:80'],
            'message_template' => ['required', 'string', 'min:10', 'max:1500'],
            'channel' => ['nullable', 'in:wa_private,log_only'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $camp = $service->storeCampaign($validated, $request->user());

        return response()->json(['ok' => true, 'message' => 'Kampanye retensi berhasil dibuat.', 'id' => $camp->id]);
    }

    public function toggleCampaign(RetentionCampaign $campaign): JsonResponse
    {
        $campaign->update(['is_active' => ! $campaign->is_active]);

        return response()->json(['ok' => true, 'is_active' => $campaign->is_active]);
    }

    public function runCampaign(Request $request, RetentionCampaign $campaign, RetentionAndLoyaltyService $service): JsonResponse
    {
        $dryRun = $request->boolean('dry_run', false);
        $res = $service->runCampaign($campaign, $request->user(), $dryRun);

        return response()->json($res);
    }

    public function destroyCampaign(RetentionCampaign $campaign): JsonResponse
    {
        $campaign->delete();

        return response()->json(['ok' => true, 'message' => 'Kampanye retensi dihapus.']);
    }

    /** Halaman publik klaim poin Skin Club dan voucher repeat order untuk pembeli Shopee/TikTok/Website. */
    public function publicClaimForm(): Response
    {
        return Inertia::render('public/loyalty-claim');
    }

    public function submitPublicClaim(Request $request, RetentionAndLoyaltyService $service): JsonResponse
    {
        $validated = $request->validate([
            'order_number' => ['required', 'string', 'min:4', 'max:100'],
            'phone' => ['required', 'string', 'min:8', 'max:32'],
            'email' => ['nullable', 'email', 'max:160'],
            'buyer_name' => ['nullable', 'string', 'max:120'],
        ], [
            'order_number.required' => 'Masukkan nomor pesanan Shopee, TikTok Shop, atau website junso.id Anda.',
            'phone.required' => 'Masukkan nomor WhatsApp aktif Anda.',
        ]);

        $res = $service->submitPublicClaim(
            orderNumber: (string) $validated['order_number'],
            phone: (string) $validated['phone'],
            email: isset($validated['email']) ? (string) $validated['email'] : null,
            buyerName: isset($validated['buyer_name']) ? (string) $validated['buyer_name'] : null,
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }
}
