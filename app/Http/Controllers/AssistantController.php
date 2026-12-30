<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\AssistantAction;
use App\Models\AssistantFile;
use App\Models\AssistantReport;
use App\Models\User;
use App\Services\Assistant\ActionService;
use App\Services\Assistant\BriefingService;
use App\Services\Assistant\FileService;
use App\Services\Assistant\GeminiAssistant;
use App\Services\Assistant\TopicGuard;
use App\Services\AssistantService;
use App\Services\CrmSettingsService;
use App\Services\Not\NotReportService;
use App\Support\CleanText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class AssistantController extends Controller
{
    /** Batas panjang pesan ke asisten, cukup untuk menempel brief, brand guideline, atau skrip panjang. */
    public const MAX_MESSAGE = 8000;

    /**
     * Satu pertanyaan → satu jawaban terstruktur. Bila Gemini diatur di
     * Setelan API, jawaban disusun model AI lewat alat data yang dibatasi
     * peran; bila tidak (atau gagal), mesin aturan bawaan yang menjawab.
     */
    public function ask(Request $request, AssistantService $rules, GeminiAssistant $ai): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:'.self::MAX_MESSAGE],
            'page' => ['nullable', 'string', 'max:300'],
            'context' => ['nullable', 'array'],
            'context.intent' => ['nullable', 'string', 'max:40'],
            'context.product_id' => ['nullable', 'integer'],
            'history' => ['nullable', 'array', 'max:12'],
            'history.*.role' => ['required', 'in:user,assistant'],
            'history.*.text' => ['required', 'string', 'max:'.self::MAX_MESSAGE],
            'context.file_ids' => ['nullable', 'array', 'max:5'],
            'context.file_ids.*' => ['uuid'],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => ['uuid'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $page = $validated['page'] ?? null;
        $context = $validated['context'] ?? [];
        $history = $validated['history'] ?? [];
        $fileIds = $validated['attachments'] ?? [];

        // Pertanyaan yang jelas di luar dasbor langsung ditolak, tanpa memanggil AI dan tanpa memakai token.
        if ($fileIds === [] && TopicGuard::isOffTopic($validated['message'])) {
            return response()->json(TopicGuard::refusal($user->userRole()));
        }

        if ($ai->isConfigured()) {
            try {
                $answer = $ai->answer($user, $validated['message'], $history, $page, $fileIds, $context);
                if (is_string($answer['reply'] ?? null)) {
                    $answer['reply'] = CleanText::polish($answer['reply']);
                }

                return response()->json($answer);
            } catch (Throwable $e) {
                Log::warning('Asisten: Gemini gagal, memakai mesin aturan', ['error' => $e->getMessage()]);
                $res = $rules->answer($user, $validated['message'], $context, $page, $fileIds, $history);
                $res['notice'] = str_starts_with($e->getMessage(), 'Kuota AI asisten Anda')
                    ? $e->getMessage().' Jawaban ini dari mesin data bawaan.'
                    : 'Model AI sedang tidak bisa dihubungi, jadi jawaban ini dari mesin data bawaan. Bila berulang, laporkan ke Admin.';

                return response()->json($res);
            }
        }

        return response()->json($rules->answer($user, $validated['message'], $context, $page, $fileIds, $history));
    }

    /** Unggah foto/dokumen ke chat (untuk diteruskan lewat NOT atau dibaca AI). */
    public function upload(Request $request, FileService $files): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:'.FileService::UPLOAD_MIMES, 'max:'.FileService::UPLOAD_MAX_KB],
        ], [
            'file.mimes' => 'Format file harus JPG, PNG, WEBP, PDF, Word, Excel, CSV, atau TXT.',
            'file.max' => 'Ukuran file maksimal 10 MB.',
        ]);

        /** @var User $user */
        $user = $request->user();
        $file = $files->storeUpload($user, $request->file('file'));

        return response()->json($files->present($file));
    }

    /** Unduh file chat: hanya pemiliknya. */
    public function file(Request $request, AssistantFile $assistantFile): BinaryFileResponse
    {
        abort_if($assistantFile->user_id !== $request->user()->id, 403);
        abort_unless(Storage::disk('local')->exists($assistantFile->path), 404);

        $path = Storage::disk('local')->path($assistantFile->path);

        return $assistantFile->isImage() && ! $request->boolean('download')
            ? response()->file($path, ['Content-Type' => $assistantFile->mime])
            : response()->download($path, $assistantFile->name);
    }

    public function approveAction(Request $request, AssistantAction $assistantAction, ActionService $actions): JsonResponse
    {
        $block = $actions->approve($request->user(), $assistantAction);

        // Notifikasi perubahan untuk aksi yang mengubah data (NOT, ACC tugas, PO restock, push stok, target bisnis).
        if ($block['status'] === 'approved' && in_array($assistantAction->type, ['send_note', 'review_task', 'create_restock_po', 'push_marketplace_stock', 'save_business_targets'], true)) {
            $request->attributes->set('activity_message', ($block['result']['message'] ?? 'Menjalankan usulan asisten.').' (lewat asisten)');
        } else {
            $request->attributes->set('activity_skip', true);
        }

        return response()->json(['action' => $block]);
    }

    public function cancelAction(Request $request, AssistantAction $assistantAction, ActionService $actions): JsonResponse
    {
        return response()->json(['action' => $actions->cancel($request->user(), $assistantAction)]);
    }

    /** Laporan langsung dari tombol "Hubungi Admin" (tanpa melalui asisten). */
    public function report(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'page' => ['nullable', 'string', 'max:300'],
            'transcript' => ['nullable', 'array', 'max:12'],
            'transcript.*.role' => ['required', 'in:user,assistant'],
            'transcript.*.text' => ['required', 'string', 'max:4000'],
        ]);

        AssistantReport::query()->create([
            'user_id' => $request->user()->id,
            'message' => $validated['message'],
            'page' => $validated['page'] ?? null,
            'transcript' => $validated['transcript'] ?? [],
        ]);

        return response()->json(['ok' => true, 'message' => 'Laporan terkirim ke Administrator. Balasannya akan muncul di chat ini.']);
    }

    public function suggestions(Request $request, AssistantService $assistant): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $role = $user->userRole();
        $page = (string) $request->query('page', '/');

        return response()->json([
            'page_label' => $assistant->pageLabel($page),
            'suggestions' => $role === UserRole::Administrator
                ? $assistant->adminPageSuggestions($page)
                : $assistant->pageSuggestions($page, $role === UserRole::Owner),
        ]);
    }

    /** Update harian untuk peran pengguna (dibuat otomatis bila belum ada) + arsip 7 hari terakhir. */
    public function briefing(Request $request, BriefingService $briefings): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $b = $briefings->forUser($user);

        // Balasan Admin atas laporan pengguna yang belum dilihat.
        $replies = AssistantReport::query()
            ->where('user_id', $user->id)
            ->where('status', 'resolved')
            ->whereNull('user_seen_at')
            ->get();
        AssistantReport::query()->whereIn('id', $replies->pluck('id'))->update(['user_seen_at' => now()]);

        $liveContentFeed = $user->hasAnyRole(UserRole::Owner, UserRole::Karyawan)
            ? app(NotReportService::class)->recentLiveContentFeed(6)
            : [];

        return response()->json([
            'briefing' => $b ? $briefings->present($b) : null,
            'history' => $briefings->historyForUser($user, 7),
            'live_content_feed' => $liveContentFeed,
            'admin_replies' => $replies->map(fn (AssistantReport $r) => [
                'id' => $r->id,
                'message' => $r->message,
                'reply' => $r->admin_note ?: 'Masalah Anda sudah ditangani Administrator.',
                'resolved_at' => $r->resolved_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    /** Perbarui laporan & strategi hari ini sekarang juga dengan data terbaru. */
    public function refreshBriefing(Request $request, BriefingService $briefings): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $b = $briefings->refreshForUser($user);

        return response()->json([
            'briefing' => $b ? $briefings->present($b) : null,
            'history' => $briefings->historyForUser($user, 7),
        ]);
    }

    // ---- Administrator: laporan masalah asisten ---------------------------

    public function reports(Request $request): Response
    {
        $status = $request->query('status') === 'resolved' ? 'resolved' : 'open';

        return Inertia::render('admin/assistant-reports', [
            'status' => $status,
            'counts' => [
                'open' => AssistantReport::query()->where('status', 'open')->count(),
                'resolved' => AssistantReport::query()->where('status', 'resolved')->count(),
            ],
            'reports' => AssistantReport::query()
                ->with(['user:id,name,role', 'resolver:id,name'])
                ->where('status', $status)
                ->latest()
                ->limit(100)
                ->get()
                ->map(fn (AssistantReport $r) => [
                    'id' => $r->id,
                    'user' => $r->user?->name,
                    'role' => $r->user?->userRole()->label(),
                    'message' => $r->message,
                    'page' => $r->page,
                    'transcript' => $r->transcript ?? [],
                    'admin_note' => $r->admin_note,
                    'resolver' => $r->resolver?->name,
                    'created_at' => $r->created_at?->toIso8601String(),
                    'resolved_at' => $r->resolved_at?->toIso8601String(),
                ]),
        ]);
    }

    public function resolveReport(Request $request, AssistantReport $assistantReport): RedirectResponse
    {
        $validated = $request->validate(['admin_note' => ['nullable', 'string', 'max:2000']]);

        $assistantReport->update([
            'status' => 'resolved',
            'admin_note' => $validated['admin_note'] ?? null,
            'resolved_by' => $request->user()->id,
            'resolved_at' => now(),
            'user_seen_at' => null,
        ]);

        return back()->with('success', 'Laporan ditandai selesai. Balasan Anda akan muncul di chat pelapor.');
    }

    public function avatar(CrmSettingsService $settings): BinaryFileResponse
    {
        $path = (string) $settings->get('assistant_avatar_path');
        abort_if($path === '' || ! Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    // ---- Administrator ------------------------------------------------------

    public function uploadAvatar(Request $request, CrmSettingsService $settings): RedirectResponse
    {
        $request->validate([
            'avatar' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], [
            'avatar.image' => 'Avatar harus berupa gambar JPG, PNG, atau WEBP.',
            'avatar.mimes' => 'Format avatar harus JPG, PNG, atau WEBP.',
            'avatar.max' => 'Ukuran avatar maksimal 2 MB.',
        ]);

        $old = (string) $settings->get('assistant_avatar_path');
        $file = $request->file('avatar');
        $stored = $file->storeAs('assistant', Str::uuid()->toString().'.'.strtolower($file->getClientOriginalExtension() ?: 'png'), 'local');

        if ($stored !== false) {
            if ($old !== '') {
                Storage::disk('local')->delete($old);
            }
            $settings->update(['assistant_avatar_path' => $stored]);
        }

        return back()->with('success', 'Avatar asisten diperbarui.');
    }

    public function removeAvatar(CrmSettingsService $settings): RedirectResponse
    {
        $old = (string) $settings->get('assistant_avatar_path');
        if ($old !== '') {
            Storage::disk('local')->delete($old);
        }
        $settings->update(['assistant_avatar_path' => null]);

        return back()->with('success', 'Avatar asisten kembali ke ikon bawaan.');
    }

    public function test(GeminiAssistant $ai): JsonResponse
    {
        return response()->json($ai->ping());
    }

    public function regenerateBriefing(BriefingService $briefings): JsonResponse
    {
        $date = $briefings->currentDate();
        foreach (UserRole::cases() as $role) {
            $b = $briefings->generate($role, $date, true);
            $briefings->notifyRole($b, 'manual-'.now('Asia/Jakarta')->format('Hi'));
        }

        return response()->json(['ok' => true, 'message' => 'Update harian dibuat ulang dan notifikasi dikirim ke semua peran.']);
    }
}
