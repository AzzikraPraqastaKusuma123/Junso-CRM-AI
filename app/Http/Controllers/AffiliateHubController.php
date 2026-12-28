<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Enums\UserRole;
use App\Models\AffiliateForm;
use App\Models\AffiliateSubmission;
use App\Models\AffiliateTrackingLink;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\ContentPost;
use App\Models\MasterSku;
use App\Models\TikTokAffiliateOrder;
use App\Models\User;
use App\Services\AffiliateFormService;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use App\Services\OmnichannelSyncService;
use App\Services\TikTokAffiliateSyncService;
use App\Support\XlsxWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Hub Data Akun Affiliate, Performa TikTok Affiliate (Live Auto-Update), & Halaman Kelola Form terpisah.
 * - Owner: baca semua + lihat GMV/Komisi Affiliate + kelola form/pertanyaan & edit data affiliate.
 * - Administrator: baca data affiliate (tanpa Rupiah) + kelola form/pertanyaan & sinkron TikTok Affiliate.
 * - Karyawan: baca data akun affiliate, performa order/pcs TikTok (tanpa Rupiah), salin link, chat WA, & ekspor CSV.
 */
class AffiliateHubController extends Controller
{
    /**
     * Halaman 1: Data Anggota Affiliate & Performa TikTok Live (otomatis memperbarui tanpa refresh manual).
     */
    public function index(
        Request $request,
        AffiliateFormService $service,
        TikTokAffiliateSyncService $tiktokSync,
    ): Response {
        $service->ensureDefaultForm();

        return Inertia::render('affiliates/index', $this->buildLivePayload($request, $service, $tiktokSync));
    }

    /**
     * Halaman 2 (Terpisah): Kelola Link Formulir Publik & Editor Pertanyaan Dinamis.
     */
    public function forms(
        Request $request,
        AffiliateFormService $service,
        TikTokAffiliateSyncService $tiktokSync,
    ): Response {
        $service->ensureDefaultForm();

        $user = $request->user();
        $isOwnerOrAdmin = in_array($user?->userRole(), [UserRole::Owner, UserRole::Administrator], true);
        // Semua Karyawan boleh membuat dan mengubah formulir. Hapus formulir tetap Owner dan Admin.
        $canManage = self::canEdit($user);

        $forms = AffiliateForm::query()
            ->withCount('submissions')
            ->orderBy('id')
            ->get();

        return Inertia::render('affiliates/forms', [
            'canManage' => $canManage,
            'canDelete' => $isOwnerOrAdmin,
            'forms' => $this->mapForms($forms, $canManage),
            'totalSubmissions' => AffiliateSubmission::query()->count(),
            'publicFormHostConfigured' => trim((string) config('services.public_forms.host', '')) !== '',
            'tiktokStatus' => $tiktokSync->statusSummary(),
            'serverTime' => now()->toIso8601String(),
        ]);
    }

    /**
     * Endpoint JSON ringan untuk pembaruan data otomatis secara live (tanpa refresh/pencet manual).
     */
    public function live(
        Request $request,
        AffiliateFormService $service,
        TikTokAffiliateSyncService $tiktokSync,
    ): JsonResponse {
        $service->ensureDefaultForm();

        return response()
            ->json($this->buildLivePayload($request, $service, $tiktokSync))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    /**
     * Tarik paksa analitik video kreator affiliate + transaksi TikTok Affiliate Seller API & verifikasi akun (Owner & Administrator).
     */
    public function syncTikTok(
        TikTokAffiliateSyncService $tiktokSync,
        OmnichannelSyncService $omniSync,
        TikTokShopAdapter $tiktok,
    ): RedirectResponse {
        $analyticsMsg = '';
        $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->where('is_active', true)->first();
        if ($channel !== null && $tiktok->isConfigured($channel)) {
            try {
                $an = $omniSync->syncTikTokAnalytics($channel, 29);
                $hist = $omniSync->syncTikTokAffiliateHistory($channel, 360);
                if (! $an['skipped']) {
                    $analyticsMsg = "Analitik video dan LIVE TikTok diperbarui ({$an['video_synced']} video 29h, backfill {$hist['chunks_scanned']} jendela: {$hist['videos_synced']} video & {$hist['lives_synced']} LIVE affiliate). ";
                }
            } catch (\Throwable) {
                // Tetap lanjutkan sinkron affiliate orders.
            }
        }

        $res = $tiktokSync->sync(365, true);
        $ver = $tiktokSync->verifyPendingSubmissions(15, true);
        if ($ver['checked'] === 0) {
            $tiktokSync->probeMarketplaceAccess();
        }

        if ($res['ok']) {
            $extra = $ver['checked'] > 0
                ? " · Verifikasi akun: {$ver['verified']} valid dari {$ver['checked']} akun dicek."
                : '';

            return back()->with('success', $analyticsMsg.$res['message'].$extra);
        }

        if ($analyticsMsg !== '') {
            return back()->with('success', $analyticsMsg.'Catatan Order Affiliate (Scope 733764): '.$res['message']);
        }

        return back()->with('error', $res['message']);
    }

    /**
     * Impor 1 kreator affiliate asli yang terdeteksi dari TikTok Shop Analytics API ke daftar Anggota Affiliate.
     */
    public function importCreator(
        Request $request,
        TikTokAffiliateSyncService $tiktokSync,
        AffiliateFormService $formService,
    ): RedirectResponse {
        $validated = $request->validate([
            'handle' => ['required', 'string', 'max:80'],
        ]);

        $res = $tiktokSync->importDetectedCreator($validated['handle'], $formService);
        if ($res['ok'] && $res['submission'] !== null) {
            try {
                $tiktokSync->verifySubmissionCreator($res['submission'], true);
            } catch (\Throwable) {
                // Tetap simpan anggota walau API Creator Marketplace sedang lambat.
            }
        }

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    /**
     * Impor seluruh kreator affiliate asli yang terdeteksi dari TikTok Shop Analytics API sekaligus.
     */
    public function importAllDetected(
        TikTokAffiliateSyncService $tiktokSync,
        AffiliateFormService $formService,
    ): RedirectResponse {
        $detected = $tiktokSync->analyticsAffiliateCreators(false)['creators'];
        $created = 0;
        $verified = 0;
        foreach ($detected as $c) {
            if ($c['matched_submission_id'] !== null) {
                continue;
            }
            $res = $tiktokSync->importDetectedCreator((string) $c['handle'], $formService);
            if ($res['created']) {
                $created++;
                if ($res['submission'] !== null) {
                    try {
                        $ver = $tiktokSync->verifySubmissionCreator($res['submission'], true);
                        if ($ver['status'] === 'verified') {
                            $verified++;
                        }
                    } catch (\Throwable) {
                        // Lanjut ke kreator berikutnya.
                    }
                }
            }
        }

        if ($created === 0) {
            return back()->with('success', 'Seluruh kreator affiliate TikTok yang terdeteksi sudah masuk ke daftar Anggota Affiliate.');
        }

        $verMsg = $verified > 0 ? " ({$verified} akun terverifikasi Creator Marketplace)" : '';

        return back()->with('success', "{$created} kreator affiliate asli dari TikTok Shop berhasil dimasukkan ke daftar Anggota Affiliate Aktif{$verMsg}.");
    }

    /**
     * Cek ulang validitas 1 akun TikTok affiliate (followers & viewers) via Creator Marketplace API.
     */
    public function verifySubmission(
        AffiliateSubmission $submission,
        TikTokAffiliateSyncService $tiktokSync,
    ): RedirectResponse {
        $res = $tiktokSync->verifySubmissionCreator($submission, true);

        return back()->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    /**
     * Cek validitas, followers, & viewers seluruh akun affiliate terdaftar secara batch.
     */
    public function verifyAllSubmissions(TikTokAffiliateSyncService $tiktokSync): RedirectResponse
    {
        $res = $tiktokSync->verifyPendingSubmissions(25, true);

        if ($res['scope_missing']) {
            return back()->with(
                'error',
                'Izin Read Creator Marketplace (seller.creator_marketplace.read) belum aktif di TikTok Shop Partner Center atau akun TikTok Shop perlu disambungkan ulang.'
            );
        }

        if ($res['checked'] === 0) {
            return back()->with('success', 'Belum ada akun affiliate dengan username TikTok untuk diverifikasi.');
        }

        return back()->with(
            'success',
            "Verifikasi selesai: {$res['verified']} akun valid (followers dan viewers tercatat), {$res['not_found']} belum ditemukan di Creator Marketplace (dari {$res['checked']} akun dicek)."
        );
    }

    /**
     * Cek cepat @username TikTok mana pun (Followers, Avg Video/LIVE Views, Level, & GMV khusus Owner)
     * langsung dari TikTok Creator Marketplace API + performa lokal JUNSO.
     */
    public function lookupCreator(
        Request $request,
        TikTokShopAdapter $tiktok,
    ): JsonResponse {
        $validated = $request->validate([
            'username' => ['required', 'string', 'max:80'],
        ], [
            'username.required' => 'Masukkan @username TikTok terlebih dahulu.',
        ]);

        $handle = TikTokAffiliateOrder::normalizeHandle($validated['username']);
        if ($handle === null) {
            return response()->json([
                'ok' => false,
                'found' => false,
                'status' => 'invalid',
                'message' => 'Format username TikTok tidak valid (contoh: @junsoofficial).',
                'creator' => null,
            ], 422);
        }

        $canViewFinancials = $request->user()?->userRole()?->canViewFinancialReports() ?? false;
        $channel = Channel::query()->where('code', ChannelCode::TikTok->value)->where('is_active', true)->first();

        $apiRes = $channel !== null && $tiktok->isConfigured($channel)
            ? $tiktok->lookupMarketplaceCreator($channel, $handle)
            : [
                'ok' => false,
                'found' => false,
                'status' => 'disconnected',
                'message' => 'TikTok Shop belum terhubung ke Live API.',
                'creator' => null,
            ];

        $localOrders = Schema::hasTable('tiktok_affiliate_orders')
            ? TikTokAffiliateOrder::query()
                ->where('creator_username_normalized', $handle)
                ->get(['quantity', 'gross_amount', 'actual_commission', 'estimated_commission', 'order_status'])
                ->reject(fn (TikTokAffiliateOrder $o): bool => $o->isCancelled())
                ->values()
            : collect();

        $localMember = AffiliateSubmission::query()
            ->whereRaw('LOWER(REPLACE(TRIM(COALESCE(tiktok_username, "")), "@", "")) = ?', [$handle])
            ->first(['id', 'full_name', 'status']);

        $localClicks = Schema::hasTable('affiliate_tracking_links')
            ? (int) AffiliateTrackingLink::query()
                ->whereRaw('LOWER(REPLACE(TRIM(COALESCE(creator_username, "")), "@", "")) = ?', [$handle])
                ->sum('clicks_total')
            : 0;

        $localVideos = Schema::hasTable('content_posts')
            ? ContentPost::query()
                ->where('platform', 'tiktok')
                ->where('source', 'api')
                ->whereRaw('LOWER(COALESCE(url, "")) LIKE ?', ['%tiktok.com/@'.$handle.'/%'])
                ->get(['views', 'likes'])
            : collect();

        $creator = is_array($apiRes['creator'] ?? null) ? $apiRes['creator'] : null;

        return response()->json([
            'ok' => (bool) ($apiRes['ok'] ?? false),
            'found' => (bool) ($apiRes['found'] ?? false),
            'status' => (string) ($apiRes['status'] ?? 'error'),
            'message' => (string) ($apiRes['message'] ?? ''),
            'creator' => [
                'username' => '@'.$handle,
                'profile_url' => 'https://www.tiktok.com/@'.$handle,
                'nickname' => $creator['nickname'] ?? null,
                'avatar_url' => $creator['avatar_url'] ?? null,
                'creator_level' => $creator['creator_level'] ?? null,
                'followers' => $creator['followers'] ?? null,
                'avg_video_views' => $creator['avg_video_views'] ?? null,
                'avg_live_views' => $creator['avg_live_views'] ?? null,
                'creator_gmv' => $canViewFinancials ? ($creator['gmv'] ?? $creator['creator_gmv'] ?? null) : null,
                'matched_member_name' => $localMember?->full_name,
                'matched_member_status' => $localMember ? (AffiliateSubmission::STATUSES[$localMember->status] ?? $localMember->status) : null,
                'local_orders_count' => $localOrders->count(),
                'local_units_sold' => (int) $localOrders->sum('quantity'),
                'local_clicks' => $localClicks,
                'local_videos_count' => $localVideos->count(),
                'local_video_views' => (int) $localVideos->sum('views'),
                'local_video_likes' => (int) $localVideos->sum('likes'),
                'local_gmv' => $canViewFinancials ? (int) $localOrders->sum('gross_amount') : null,
                'local_commission' => $canViewFinancials
                    ? (int) $localOrders->sum(fn (TikTokAffiliateOrder $o) => (int) ($o->actual_commission > 0 ? $o->actual_commission : $o->estimated_commission))
                    : null,
            ],
        ]);
    }

    public function storeForm(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'slug' => ['nullable', 'string', 'max:80', 'regex:/^[a-z0-9-]+$/', 'unique:affiliate_forms,slug'],
            'description' => ['nullable', 'string', 'max:2000'],
            'thank_you_message' => ['nullable', 'string', 'max:1000'],
            'require_access_code' => ['nullable', 'boolean'],
            'access_code' => ['nullable', 'string', 'max:64'],
        ]);

        $slug = trim((string) ($validated['slug'] ?? ''));
        if ($slug === '') {
            $base = Str::slug($validated['title']);
            $slug = $base !== '' ? mb_substr($base, 0, 70) : 'form-affiliate';
            $try = $slug;
            $n = 2;
            while (AffiliateForm::query()->where('slug', $try)->exists()) {
                $try = mb_substr($slug, 0, 65).'-'.$n;
                $n++;
            }
            $slug = $try;
        }

        $form = AffiliateForm::query()->create([
            'slug' => $slug,
            'title' => trim($validated['title']),
            'description' => isset($validated['description']) && trim($validated['description']) !== '' ? trim($validated['description']) : null,
            'thank_you_message' => isset($validated['thank_you_message']) && trim($validated['thank_you_message']) !== ''
                ? trim($validated['thank_you_message'])
                : 'Terima kasih! Data Kakak berhasil disimpan oleh tim JUNSO.',
            'is_active' => true,
            'require_access_code' => (bool) ($validated['require_access_code'] ?? false),
            'access_code' => isset($validated['access_code']) && trim($validated['access_code']) !== '' ? trim($validated['access_code']) : null,
            'fields' => AffiliateFormService::defaultFields(),
            'created_by' => $request->user()?->id,
        ]);

        return back()->with('success', "Link formulir baru \"{$form->title}\" (/f/{$form->slug}) berhasil dibuat.");
    }

    public function updateForm(
        Request $request,
        AffiliateForm $affiliateForm,
        AffiliateFormService $service,
    ): RedirectResponse {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'slug' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9-]+$/', Rule::unique('affiliate_forms', 'slug')->ignore($affiliateForm->id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'thank_you_message' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['required', 'boolean'],
            'require_access_code' => ['required', 'boolean'],
            'access_code' => ['nullable', 'string', 'max:64'],
            'fields' => ['required', 'array', 'min:1', 'max:30'],
            'fields.*.key' => ['nullable', 'string', 'max:60'],
            'fields.*.label' => ['required', 'string', 'max:180'],
            'fields.*.type' => ['required', Rule::in(AffiliateFormService::FIELD_TYPES)],
            'fields.*.placeholder' => ['nullable', 'string', 'max:150'],
            'fields.*.helper' => ['nullable', 'string', 'max:220'],
            'fields.*.required' => ['nullable', 'boolean'],
            'fields.*.options' => ['nullable'],
            'fields.*.system_map' => ['nullable', 'string', 'max:40'],
        ]);

        $cleanFields = $service->sanitizeFields($validated['fields']);
        if ($cleanFields === []) {
            return back()->with('error', 'Minimal harus ada 1 pertanyaan aktif di dalam formulir.');
        }

        $requireCode = (bool) $validated['require_access_code'];
        $accessCode = isset($validated['access_code']) && trim((string) $validated['access_code']) !== ''
            ? trim((string) $validated['access_code'])
            : null;
        if ($requireCode && $accessCode === null) {
            return back()->with('error', 'Isi Kode Undangan Anggota jika fitur kunci kode akses diaktifkan.');
        }

        $affiliateForm->update([
            'slug' => trim($validated['slug']),
            'title' => trim($validated['title']),
            'description' => isset($validated['description']) && trim($validated['description']) !== '' ? trim($validated['description']) : null,
            'thank_you_message' => isset($validated['thank_you_message']) && trim($validated['thank_you_message']) !== '' ? trim($validated['thank_you_message']) : null,
            'is_active' => (bool) $validated['is_active'],
            'require_access_code' => $requireCode,
            'access_code' => $accessCode,
            'fields' => $cleanFields,
        ]);

        return back()->with('success', "Pertanyaan dan pengaturan formulir \"{$affiliateForm->title}\" berhasil disimpan.");
    }

    public function toggleForm(AffiliateForm $affiliateForm): RedirectResponse
    {
        $affiliateForm->update(['is_active' => ! $affiliateForm->is_active]);
        $state = $affiliateForm->is_active ? 'dibuka kembali' : 'ditutup sementara';

        return back()->with('success', "Formulir \"{$affiliateForm->title}\" {$state}.");
    }

    public function destroyForm(AffiliateForm $affiliateForm): RedirectResponse
    {
        if (AffiliateForm::query()->count() <= 1) {
            return back()->with('error', 'Minimal 1 formulir pendaftaran affiliate harus tetap dipertahankan.');
        }

        if ($affiliateForm->submissions()->exists()) {
            return back()->with('error', 'Formulir yang sudah memiliki data pendaftar tidak dapat dihapus agar riwayat anggota tetap utuh. Anda dapat menutupnya sementara.');
        }

        $title = $affiliateForm->title;
        $affiliateForm->delete();

        return back()->with('success', "Formulir \"{$title}\" berhasil dihapus.");
    }

    public function updateSubmission(
        Request $request,
        AffiliateSubmission $submission,
        AffiliateFormService $service,
        TikTokAffiliateSyncService $tiktokSync,
    ): RedirectResponse {
        $validated = $request->validate([
            'full_name' => ['required', 'string', 'max:150'],
            'age' => ['nullable', 'integer', 'min:10', 'max:120'],
            'whatsapp' => ['nullable', 'string', 'max:40'],
            'tiktok_username' => ['nullable', 'string', 'max:100'],
            'shopee_username' => ['nullable', 'string', 'max:100'],
            'status' => ['required', Rule::in(array_keys(AffiliateSubmission::STATUSES))],
            'internal_notes' => ['nullable', 'string', 'max:1000'],
            'answers' => ['nullable', 'array'],
            // SS profil TikTok: tambah gambar baru dan pilih gambar lama yang dihapus.
            'screenshots' => ['nullable', 'array', 'max:'.self::MAX_SCREENSHOTS],
            'screenshots.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif,heic,heif', 'max:'.self::SCREENSHOT_MAX_KB],
            'remove_screenshots' => ['nullable', 'array'],
            'remove_screenshots.*' => ['string', 'max:40'],
        ], [
            'screenshots.max' => 'Maksimal '.self::MAX_SCREENSHOTS.' SS profil TikTok untuk satu affiliate.',
            'screenshots.*.mimes' => 'SS profil TikTok harus berupa gambar JPG, PNG, WEBP, GIF, atau HEIC.',
            'screenshots.*.max' => 'Ukuran satu SS maksimal '.(self::SCREENSHOT_MAX_KB / 1024).' MB.',
            'screenshots.*.uploaded' => 'SS gagal terunggah. Coba gambar yang lebih kecil.',
        ]);

        $shots = $this->syncScreenshots(
            $submission,
            $request->user(),
            (array) ($validated['remove_screenshots'] ?? []),
            (array) $request->file('screenshots', []),
        );
        if ($shots === null) {
            return back()->withErrors(['screenshots' => 'Maksimal '.self::MAX_SCREENSHOTS.' SS profil TikTok untuk satu affiliate. Hapus yang lama dulu.']);
        }

        $answers = is_array($submission->answers) ? $submission->answers : [];
        if (is_array($validated['answers'] ?? null)) {
            foreach ($validated['answers'] as $k => $v) {
                $answers[(string) $k] = is_string($v) ? trim($v) : $v;
            }
        }
        $answers['full_name'] = trim($validated['full_name']);
        if (array_key_exists('age', $validated)) {
            $answers['age'] = $validated['age'];
        }
        if (array_key_exists('whatsapp', $validated)) {
            $answers['whatsapp'] = trim((string) ($validated['whatsapp'] ?? ''));
        }
        if (array_key_exists('tiktok_username', $validated)) {
            $answers['tiktok_username'] = trim((string) ($validated['tiktok_username'] ?? ''));
        }
        if (array_key_exists('shopee_username', $validated)) {
            $answers['shopee_username'] = trim((string) ($validated['shopee_username'] ?? ''));
        }

        $previousHandle = (string) ($submission->tiktok_username ?? '');

        $submission->update([
            'full_name' => trim($validated['full_name']),
            'age' => $validated['age'] ?? null,
            'whatsapp' => isset($validated['whatsapp']) && trim((string) $validated['whatsapp']) !== '' ? trim((string) $validated['whatsapp']) : null,
            'whatsapp_normalized' => $service->normalizeWhatsapp($validated['whatsapp'] ?? null),
            'tiktok_username' => isset($validated['tiktok_username']) && trim((string) $validated['tiktok_username']) !== '' ? trim((string) $validated['tiktok_username']) : null,
            'shopee_username' => isset($validated['shopee_username']) && trim((string) $validated['shopee_username']) !== '' ? trim((string) $validated['shopee_username']) : null,
            'status' => $validated['status'],
            'internal_notes' => isset($validated['internal_notes']) && trim((string) $validated['internal_notes']) !== '' ? trim((string) $validated['internal_notes']) : null,
            'answers' => $answers,
            'tiktok_screenshots' => $shots !== [] ? $shots : null,
            'updated_by' => $request->user()?->id,
        ]);

        // Tautkan ulang performa TikTok Affiliate secara otomatis jika username TikTok diperbarui.
        $tiktokSync->relinkSubmission($submission);

        if (strtolower(trim($previousHandle)) !== strtolower(trim((string) ($submission->tiktok_username ?? '')))) {
            $submission->update(['tiktok_verify_status' => 'pending', 'tiktok_verified_at' => null]);
            if (! app()->runningUnitTests() && ! $tiktokSync->statusSummary()['marketplace_scope_missing']) {
                try {
                    $tiktokSync->verifySubmissionCreator($submission, true);
                } catch (\Throwable) {
                    // Abaikan gangguan sementara.
                }
            }
        }

        return back()->with('success', "Data affiliate \"{$submission->full_name}\" berhasil diperbarui.");
    }

    /** Tampilkan SS profil TikTok. Hanya untuk pengguna CRM yang sudah login. */
    public function showScreenshot(AffiliateSubmission $submission, string $shot): BinaryFileResponse
    {
        $found = collect(is_array($submission->tiktok_screenshots) ? $submission->tiktok_screenshots : [])
            ->first(fn ($s): bool => is_array($s) && ($s['id'] ?? null) === $shot);
        $path = is_array($found) ? (string) ($found['path'] ?? '') : '';
        if ($path === '' || ! str_starts_with($path, "affiliate-screenshots/{$submission->id}/") || ! Storage::disk('local')->exists($path)) {
            abort(404);
        }

        return response()->file(Storage::disk('local')->path($path), [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function destroySubmission(AffiliateSubmission $submission): RedirectResponse
    {
        $name = $submission->full_name;
        $submissionId = $submission->id;
        $submission->delete();
        Storage::disk('local')->deleteDirectory("affiliate-screenshots/{$submissionId}");

        return back()->with('success', "Data affiliate \"{$name}\" telah dihapus.");
    }

    public function exportCsv(Request $request, TikTokAffiliateSyncService $tiktokSync): BinaryFileResponse
    {
        $canViewFinancials = $request->user()?->userRole()?->canViewFinancialReports() ?? false;
        $formId = $request->integer('form_id');
        $stamp = now('Asia/Jakarta')->format('Ymd-His');
        $filename = "data-affiliate-junso-{$stamp}.xlsx";

        $perf = $tiktokSync->performanceSnapshot($canViewFinancials)['per_submission'];

        $rows = AffiliateSubmission::query()
            ->with('form:id,title,fields')
            ->when($formId > 0, fn ($q) => $q->where('affiliate_form_id', $formId))
            ->latest('submitted_at')
            ->get();

        $headers = [
            'No. Pendaftaran',
            'Waktu Daftar (WIB)',
            'Formulir',
            'Nama Lengkap',
            'Umur',
            'No. WhatsApp',
            'Username TikTok',
            'Verifikasi TikTok',
            'Followers TikTok',
            'Avg Views Video',
            'Avg Views LIVE',
            'Username Shopee',
            'Order TikTok Affiliate',
            'Pcs Terjual (TikTok)',
        ];
        if ($canViewFinancials) {
            $headers[] = 'GMV Affiliate (Rp)';
            $headers[] = 'Komisi Affiliate (Rp)';
            $headers[] = 'Est. GMV Kreator 30h (Rp)';
        }
        $headers = array_merge($headers, [
            'Persetujuan Data',
            'Status',
            'Catatan Tim',
            'Jawaban Tambahan',
        ]);
        $sheet = (new XlsxWriter('Data Affiliate'))->header($headers);

        foreach ($rows as $row) {
            $extra = collect(is_array($row->answers) ? $row->answers : [])
                ->except(['full_name', 'age', 'whatsapp', 'tiktok_username', 'shopee_username', 'consent'])
                ->map(fn ($v, $k): string => "{$k}: ".(is_bool($v) ? ($v ? 'Ya' : 'Tidak') : (string) $v))
                ->implode(' | ');

            $p = $perf[$row->id] ?? null;
            $line = [
                $row->reference_code ?? '',
                $row->submitted_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i') ?? '',
                $row->form?->title ?? '-',
                $row->full_name,
                $row->age !== null ? (int) $row->age : null,
                (string) ($row->whatsapp ?? ''),
                (string) ($row->tiktok_username ?? ''),
                $row->verifyStatusLabel(),
                $row->tiktok_followers !== null ? (int) $row->tiktok_followers : null,
                $row->tiktok_avg_video_views !== null ? (int) $row->tiktok_avg_video_views : null,
                $row->tiktok_avg_live_views !== null ? (int) $row->tiktok_avg_live_views : null,
                (string) ($row->shopee_username ?? ''),
                (int) ($p['orders_count'] ?? 0),
                (int) ($p['units_sold'] ?? 0),
            ];
            if ($canViewFinancials) {
                $line[] = (int) ($p['gmv'] ?? 0);
                $line[] = (int) ($p['commission'] ?? 0);
                $line[] = $row->tiktok_creator_gmv !== null ? (int) $row->tiktok_creator_gmv : null;
            }
            $line = array_merge($line, [
                $row->consent_agreed ? 'Setuju' : 'Belum',
                AffiliateSubmission::STATUSES[$row->status] ?? $row->status,
                $row->internal_notes ?? '',
                $extra,
            ]);
            $sheet->row($line);
        }

        return $sheet->download($filename);
    }

    /**
     * @return array<string, mixed>
     */
    private const MAX_SCREENSHOTS = AffiliateFormService::MAX_SCREENSHOTS;

    private const SCREENSHOT_MAX_KB = AffiliateFormService::SCREENSHOT_MAX_KB;

    /** Owner, Administrator, dan semua Karyawan boleh mengubah data dan formulir affiliate. */
    private static function canEdit(?User $user): bool
    {
        return in_array($user?->userRole(), [UserRole::Owner, UserRole::Administrator, UserRole::Karyawan], true);
    }

    /**
     * Hapus SS yang dipilih lalu simpan SS baru. Hasilnya daftar SS terbaru,
     * atau null bila jumlahnya melebihi batas.
     *
     * @param  list<string>  $removeIds
     * @param  list<UploadedFile>  $files
     * @return list<array<string, mixed>>|null
     */
    private function syncScreenshots(AffiliateSubmission $submission, ?User $user, array $removeIds, array $files): ?array
    {
        $current = collect(is_array($submission->tiktok_screenshots) ? $submission->tiktok_screenshots : [])
            ->filter(fn ($s): bool => is_array($s) && isset($s['id']));
        $keep = $current->reject(fn (array $s): bool => in_array($s['id'], $removeIds, true))->values();
        if ($keep->count() + count($files) > self::MAX_SCREENSHOTS) {
            return null;
        }

        foreach ($current->filter(fn (array $s): bool => in_array($s['id'], $removeIds, true)) as $old) {
            $oldPath = (string) ($old['path'] ?? '');
            if (str_starts_with($oldPath, "affiliate-screenshots/{$submission->id}/")) {
                Storage::disk('local')->delete($oldPath);
            }
        }

        $service = app(AffiliateFormService::class);
        foreach ($files as $file) {
            $entry = $service->storeScreenshot($submission, $file, $user?->id, (string) ($user?->name ?? 'Tim JUNSO'), 'crm');
            if ($entry !== null) {
                $keep->push($entry);
            }
        }

        return $keep->values()->all();
    }

    private function buildLivePayload(
        Request $request,
        AffiliateFormService $service,
        TikTokAffiliateSyncService $tiktokSync,
    ): array {
        $user = $request->user();
        $canManage = in_array($user?->userRole(), [UserRole::Owner, UserRole::Administrator], true);
        $canEdit = self::canEdit($user);
        $canViewFinancials = $user?->userRole()?->canViewFinancialReports() ?? false;

        $selectedFormId = $request->integer('form_id');
        $status = (string) $request->query('status', 'all');
        $verify = (string) $request->query('verify', 'all');
        $search = trim((string) $request->query('search', ''));

        $forms = AffiliateForm::query()
            ->withCount('submissions')
            ->orderBy('id')
            ->get();

        $tiktokPerf = $tiktokSync->performanceSnapshot($canViewFinancials);
        $perSubPerf = $tiktokPerf['per_submission'];

        $trackingPayload = $this->buildTrackingLinksPayload($canManage);
        $perSubLinks = $trackingPayload['per_submission'];

        $submissions = AffiliateSubmission::query()
            ->with(['form:id,slug,title', 'editor:id,name'])
            ->when($selectedFormId > 0, fn ($q) => $q->where('affiliate_form_id', $selectedFormId))
            ->when($status !== 'all' && array_key_exists($status, AffiliateSubmission::STATUSES), fn ($q) => $q->where('status', $status))
            ->when($verify === 'verified', fn ($q) => $q->where('tiktok_verify_status', 'verified'))
            ->when($verify === 'unverified', fn ($q) => $q->where('tiktok_verify_status', '!=', 'verified'))
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->where('full_name', 'like', "%{$search}%")
                        ->orWhere('reference_code', 'like', '%'.strtoupper($search).'%')
                        ->orWhere('whatsapp', 'like', "%{$search}%")
                        ->orWhere('whatsapp_normalized', 'like', "%{$search}%")
                        ->orWhere('tiktok_username', 'like', "%{$search}%")
                        ->orWhere('tiktok_nickname', 'like', "%{$search}%")
                        ->orWhere('shopee_username', 'like', "%{$search}%")
                        ->orWhere('internal_notes', 'like', "%{$search}%");
                });
            })
            ->latest('submitted_at')
            ->latest('id')
            ->paginate(20)
            ->withQueryString()
            ->through(function (AffiliateSubmission $s) use ($service, $perSubPerf, $perSubLinks, $canViewFinancials): array {
                $formatted = $service->formatSubmission($s, $canViewFinancials);
                $formatted['tiktok_perf'] = $perSubPerf[$s->id] ?? null;
                $formatted['tracking_links_count'] = $perSubLinks[$s->id]['links_count'] ?? 0;
                $formatted['tracking_clicks'] = $perSubLinks[$s->id]['clicks_total'] ?? 0;

                return $formatted;
            });

        $statusCounts = AffiliateSubmission::query()
            ->when($selectedFormId > 0, fn ($q) => $q->where('affiliate_form_id', $selectedFormId))
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $verifiedCount = AffiliateSubmission::query()
            ->when($selectedFormId > 0, fn ($q) => $q->where('affiliate_form_id', $selectedFormId))
            ->where('tiktok_verify_status', 'verified')
            ->count();

        $avgAge = AffiliateSubmission::query()
            ->when($selectedFormId > 0, fn ($q) => $q->where('affiliate_form_id', $selectedFormId))
            ->whereNotNull('age')
            ->avg('age');

        return [
            'canManage' => $canManage,
            'canEdit' => $canEdit,
            'canViewFinancials' => $canViewFinancials,
            'forms' => $this->mapForms($forms, $canManage),
            'submissions' => $submissions,
            'summary' => [
                'total_affiliates' => array_sum($statusCounts),
                'baru' => (int) ($statusCounts['baru'] ?? 0),
                'join_whatsapp' => (int) ($statusCounts['join_whatsapp'] ?? 0),
                'aktif' => (int) ($statusCounts['aktif'] ?? 0),
                'vip' => (int) ($statusCounts['vip'] ?? 0),
                'nonaktif' => (int) ($statusCounts['nonaktif'] ?? 0),
                'verified_tiktok' => $verifiedCount,
                'unverified_tiktok' => max(0, array_sum($statusCounts) - $verifiedCount),
                'avg_age' => $avgAge !== null ? round((float) $avgAge, 1) : null,
                'active_forms' => $forms->where('is_active', true)->count(),
            ],
            'statuses' => collect(AffiliateSubmission::STATUSES)->map(fn (string $label, string $val): array => [
                'value' => $val,
                'label' => $label,
                'count' => (int) ($statusCounts[$val] ?? 0),
            ])->values()->all(),
            'filters' => [
                'form_id' => $selectedFormId > 0 ? $selectedFormId : null,
                'status' => $status,
                'verify' => $verify,
                'search' => $search,
            ],
            'publicFormHostConfigured' => trim((string) config('services.public_forms.host', '')) !== '',
            'tiktokStatus' => $tiktokSync->statusSummary(),
            'tiktokPerformance' => [
                'totals' => $tiktokPerf['totals'],
                'unregistered_creators' => $tiktokPerf['unregistered_creators'],
                'recent_orders' => $tiktokPerf['recent_orders'],
                'analytics_creators' => $tiktokPerf['analytics_creators'] ?? [],
            ],
            'trackingLinks' => [
                'summary' => $trackingPayload['summary'],
                'links' => $trackingPayload['links'],
                'channels' => collect(AffiliateTrackingLink::CHANNELS)->map(fn (string $label, string $val): array => [
                    'value' => $val,
                    'label' => $label,
                ])->values()->all(),
                'memberOptions' => $trackingPayload['memberOptions'],
                'skuOptions' => $trackingPayload['skuOptions'],
            ],
            'serverTime' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array{
     *   summary: array<string, mixed>,
     *   links: list<array<string, mixed>>,
     *   memberOptions: list<array<string, mixed>>,
     *   skuOptions: list<array<string, mixed>>,
     *   per_submission: array<int, array{links_count: int, clicks_total: int}>
     * }
     */
    private function buildTrackingLinksPayload(bool $canManage): array
    {
        if (! Schema::hasTable('affiliate_tracking_links')) {
            return [
                'summary' => [
                    'total_links' => 0,
                    'active_links' => 0,
                    'total_clicks' => 0,
                    'unique_clicks' => 0,
                    'tiktok_synced_links' => 0,
                ],
                'links' => [],
                'memberOptions' => [],
                'skuOptions' => [],
                'per_submission' => [],
            ];
        }

        $links = AffiliateTrackingLink::query()
            ->with([
                'submission:id,full_name,tiktok_username,whatsapp_normalized',
                'sku:id,sku,name',
                'creator:id,name',
            ])
            ->latest('id')
            ->limit(120)
            ->get();

        $perSub = [];
        foreach ($links as $l) {
            if ($l->affiliate_submission_id !== null) {
                $sid = (int) $l->affiliate_submission_id;
                $perSub[$sid] = [
                    'links_count' => ($perSub[$sid]['links_count'] ?? 0) + 1,
                    'clicks_total' => ($perSub[$sid]['clicks_total'] ?? 0) + (int) $l->clicks_total,
                ];
            }
        }

        $memberOptions = $canManage
            ? AffiliateSubmission::query()
                ->orderBy('full_name')
                ->limit(200)
                ->get(['id', 'full_name', 'tiktok_username', 'status'])
                ->map(fn (AffiliateSubmission $m): array => [
                    'id' => $m->id,
                    'full_name' => $m->full_name,
                    'tiktok_username' => $m->tiktok_username,
                    'status' => $m->status,
                ])->all()
            : [];

        $skuOptions = [];
        if ($canManage) {
            $webBase = rtrim((string) app(CrmSettingsService::class)->get('junso_web_base_url'), '/') ?: 'https://junso.id';
            $tiktokBySku = ChannelListing::query()
                ->whereNotNull('master_sku_id')
                ->whereHas('channel', fn ($q) => $q->where('code', ChannelCode::TikTok->value))
                ->get(['master_sku_id', 'external_product_id'])
                ->keyBy('master_sku_id');

            $skuOptions = MasterSku::query()
                ->where('is_active', true)
                ->where('is_sellable', true)
                ->orderBy('name')
                ->limit(120)
                ->get(['id', 'sku', 'name'])
                ->map(function (MasterSku $s) use ($tiktokBySku, $webBase): array {
                    $ttProdId = $tiktokBySku->get($s->id)?->external_product_id;

                    return [
                        'id' => $s->id,
                        'sku' => $s->sku,
                        'name' => $s->name,
                        'tiktok_product_id' => $ttProdId ? (string) $ttProdId : null,
                        'tiktok_url' => $ttProdId ? 'https://shop.tiktok.com/view/product/'.$ttProdId : null,
                        'web_url' => $webBase.'/products?q='.rawurlencode($s->sku),
                    ];
                })->all();
        }

        return [
            'summary' => [
                'total_links' => $links->count(),
                'active_links' => $links->where('is_active', true)->count(),
                'total_clicks' => (int) $links->sum('clicks_total'),
                'unique_clicks' => (int) $links->sum('unique_clicks'),
                'tiktok_synced_links' => $links->whereNotNull('tiktok_share_link')->count(),
            ],
            'links' => $links->map(fn (AffiliateTrackingLink $l): array => [
                'id' => $l->id,
                'code' => $l->code,
                'tracking_url' => $l->trackingUrl(),
                'title' => $l->title,
                'channel' => $l->channel,
                'channel_label' => $l->channelLabel(),
                'destination_url' => $l->destination_url,
                'tiktok_share_link' => $l->tiktok_share_link,
                'tiktok_material_id' => $l->tiktok_material_id,
                'tiktok_link_status' => $l->tiktok_link_status,
                'tiktok_link_note' => $l->tiktok_link_note,
                'creator_username' => $l->creator_username,
                'affiliate_submission_id' => $l->affiliate_submission_id,
                'affiliate_name' => $l->submission?->full_name,
                'wa_share_url' => $l->whatsappShareUrl(),
                'sku' => $l->sku?->sku,
                'sku_name' => $l->sku?->name,
                'utm_campaign' => $l->utm_campaign,
                'clicks_total' => (int) $l->clicks_total,
                'unique_clicks' => (int) $l->unique_clicks,
                'last_clicked_at' => $l->last_clicked_at?->toIso8601String(),
                'is_active' => (bool) $l->is_active,
                'created_by_name' => $l->creator?->name,
                'created_at' => $l->created_at?->toIso8601String(),
            ])->values()->all(),
            'memberOptions' => $memberOptions,
            'skuOptions' => $skuOptions,
            'per_submission' => $perSub,
        ];
    }

    /**
     * @param  Collection<int, AffiliateForm>  $forms
     * @return list<array<string, mixed>>
     */
    private function mapForms($forms, bool $canManage): array
    {
        return $forms->map(fn (AffiliateForm $f): array => [
            'id' => $f->id,
            'slug' => $f->slug,
            'public_url' => $f->publicUrl(),
            'title' => $f->title,
            'description' => $f->description,
            'thank_you_message' => $f->thank_you_message,
            'is_active' => $f->is_active,
            'require_access_code' => $f->require_access_code,
            'access_code' => $canManage ? $f->access_code : null,
            'fields' => is_array($f->fields) ? $f->fields : [],
            'submissions_count' => (int) ($f->submissions_count ?? 0),
            'updated_at' => $f->updated_at?->toIso8601String(),
        ])->values()->all();
    }
}
