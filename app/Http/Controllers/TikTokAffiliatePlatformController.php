<?php

namespace App\Http\Controllers;

use App\Services\AffiliateFormService;
use App\Services\TikTokAffiliatePlatformService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoint JSON untuk pusat kendali resmi TikTok Shop Affiliate Seller Platform di `/affiliates`:
 * - Open Collaboration (daftar, tambah/ubah komisi, hapus produk) — ubah/hapus khusus Owner dan Administrator
 * - Target Collaboration (daftar, buat kampanye undangan kreator) — buat khusus Owner dan Administrator
 * - Sample Applications (daftar, setujui/tolak pengajuan sampel) — Owner, Administrator, Karyawan
 * - Creator Marketplace Discovery (cari kreator dan simpan ke CRM) — Owner, Administrator, Karyawan
 * - Affiliate Inbox Chat (daftar percakapan, baca pesan, mulai chat, kirim balasan) — Owner, Administrator, Karyawan
 *
 * Isolasi keuangan ketat: GMV dan nominal Rupiah HANYA ditampilkan bila `$user->canViewFinancialReports()` (khusus Owner).
 */
class TikTokAffiliatePlatformController extends Controller
{
    public function bootstrap(TikTokAffiliatePlatformService $platform): JsonResponse
    {
        return response()->json($platform->platformBootstrap());
    }

    public function liveCounts(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        return response()->json($platform->livePlatformCounts($request->boolean('fresh')));
    }

    public function openCollaborations(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $search = trim((string) $request->query('search', ''));

        return response()->json($platform->listOpenCollaborations($search !== '' ? $search : null, $canViewFinancials));
    }

    public function saveOpenCollaboration(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'string', 'max:64', 'regex:/^[0-9A-Za-z_\-]+$/'],
            'commission_percent' => ['required', 'numeric', 'min:1', 'max:80'],
            'require_approval' => ['nullable', 'boolean'],
        ], [
            'product_id.required' => 'Pilih produk TikTok Shop JUNSO terlebih dahulu.',
            'commission_percent.min' => 'Komisi Open Collaboration minimal 1%.',
            'commission_percent.max' => 'Komisi Open Collaboration maksimal 80%.',
        ]);

        $res = $platform->saveOpenCollaboration(
            productId: (string) $validated['product_id'],
            commissionPercent: (float) $validated['commission_percent'],
            requireApproval: (bool) ($validated['require_approval'] ?? false),
            actor: $request->user(),
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function deleteOpenCollaboration(
        Request $request,
        string $productId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,64}$/', $productId)) {
            return response()->json(['ok' => false, 'message' => 'ID produk tidak valid.'], 422);
        }

        $res = $platform->removeOpenCollaboration($productId, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function targetCollaborations(TikTokAffiliatePlatformService $platform): JsonResponse
    {
        return response()->json($platform->listTargetCollaborations());
    }

    public function createTargetCollaboration(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'message' => ['nullable', 'string', 'max:500'],
            'has_free_sample' => ['nullable', 'boolean'],
            'is_sample_approval_exempt' => ['nullable', 'boolean'],
            'products' => ['required', 'array', 'min:1', 'max:30'],
            'products.*.product_id' => ['required', 'string', 'max:64'],
            'products.*.commission_percent' => ['required', 'numeric', 'min:1', 'max:80'],
            'creators' => ['nullable', 'array', 'max:50'],
            'creators.*' => ['string', 'max:100'],
        ], [
            'name.required' => 'Nama kampanye Target Collaboration wajib diisi.',
            'products.required' => 'Pilih minimal 1 produk JUNSO untuk kampanye ini.',
            'end_date.after_or_equal' => 'Tanggal berakhir harus sama atau setelah tanggal mulai.',
        ]);

        $res = $platform->createTargetCollaboration($validated, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function sampleApplications(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $status = trim((string) $request->query('status', 'ALL'));

        return response()->json($platform->listSampleApplications($status, $canViewFinancials));
    }

    public function reviewSampleApplication(
        Request $request,
        string $applicationId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,80}$/', $applicationId)) {
            return response()->json(['ok' => false, 'message' => 'ID pengajuan sampel tidak valid.'], 422);
        }

        $validated = $request->validate([
            'decision' => ['required', 'in:APPROVE,REJECT'],
            'reject_reason' => ['nullable', 'string', 'max:200'],
        ]);

        $res = $platform->reviewSampleApplication(
            applicationId: $applicationId,
            decision: (string) $validated['decision'],
            rejectReason: isset($validated['reject_reason']) ? (string) $validated['reject_reason'] : null,
            actor: $request->user(),
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function discoverCreators(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $canViewFinancials = $request->user()?->canViewFinancialReports() ?? false;
        $keyword = trim((string) $request->query('keyword', ''));
        $minFollowers = $request->filled('min_followers') ? max(0, $request->integer('min_followers')) : null;

        return response()->json($platform->discoverCreators($keyword, $minFollowers, $canViewFinancials));
    }

    public function importDiscoveredCreator(
        Request $request,
        TikTokAffiliatePlatformService $platform,
        AffiliateFormService $formService,
    ): JsonResponse {
        $validated = $request->validate([
            'username' => ['required', 'string', 'max:80'],
            'nickname' => ['nullable', 'string', 'max:120'],
            'creator_open_id' => ['nullable', 'string', 'max:120'],
            'creator_user_id' => ['nullable', 'string', 'max:120'],
            'avatar_url' => ['nullable', 'string', 'max:500'],
            'creator_level' => ['nullable', 'integer', 'min:0', 'max:100'],
            'followers' => ['nullable', 'integer', 'min:0'],
            'avg_video_views' => ['nullable', 'integer', 'min:0'],
            'avg_live_views' => ['nullable', 'integer', 'min:0'],
            'gmv' => ['nullable', 'integer', 'min:0'],
        ]);

        $res = $platform->importDiscoveredCreator($validated, $formService, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function conversations(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $status = strtoupper(trim((string) $request->query('status', 'ALL')));
        if (! in_array($status, ['ALL', 'UNREAD', 'UNREPLIED'], true)) {
            $status = 'ALL';
        }

        return response()->json($platform->listConversations($status));
    }

    public function startConversation(Request $request, TikTokAffiliatePlatformService $platform): JsonResponse
    {
        $validated = $request->validate([
            'creator' => ['required', 'string', 'max:120'],
        ], [
            'creator.required' => 'Pilih atau ketik @username kreator terlebih dahulu.',
        ]);

        $res = $platform->startConversation((string) $validated['creator']);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function conversationMessages(
        string $conversationId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,120}$/', $conversationId)) {
            return response()->json(['ok' => false, 'message' => 'ID percakapan tidak valid.', 'messages' => []], 422);
        }

        return response()->json($platform->listConversationMessages($conversationId));
    }

    public function sendMessage(
        Request $request,
        string $conversationId,
        TikTokAffiliatePlatformService $platform,
    ): JsonResponse {
        if (! preg_match('/^[0-9A-Za-z_\-]{1,120}$/', $conversationId)) {
            return response()->json(['ok' => false, 'message' => 'ID percakapan tidak valid.'], 422);
        }

        $validated = $request->validate([
            'content' => ['required', 'string', 'min:1', 'max:1000'],
        ], [
            'content.required' => 'Tulis isi pesan terlebih dahulu.',
        ]);

        $res = $platform->sendMessage($conversationId, (string) $validated['content'], $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }
}
