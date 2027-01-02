<?php

namespace App\Http\Controllers\Agents;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AiSchedulePlan;
use App\Models\AiScheduleSlot;
use App\Models\ContentBrief;
use App\Models\ContentPlannerItem;
use App\Models\ContentPlannerVideo;
use App\Models\LiveNotice;
use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Agents\AiScheduleService;
use App\Services\Social\Broadcast\BroadcastMedia;
use App\Services\Social\PostingTimeAdvisor;
use App\Services\Social\SocialErrorHint;
use App\Services\Social\SocialPublishService;
use App\Services\Social\ThreadsConnectionService;
use App\Services\Social\TikTokPublisher;
use App\Services\Social\UploadRules;
use App\Support\LocalConnectGuard;
use App\Support\MetaApiBreaker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Jadwal AI: video, foto, carousel, atau teks. AI membuat caption dan jam tayang per platform,
 * tim menyetujui, mesin posting yang memposting. Di halaman yang sama ada pengumuman LIVE.
 * Melihat: semua staf. Mengubah: Owner atau Karyawan berizin "Buat jadwal konten".
 */
class ScheduleAgentController extends Controller
{
    private const STATE_KEY = 'threads_oauth_state';

    public function __construct(private readonly AiScheduleService $service) {}

    public function index(Request $request, ThreadsConnectionService $threads): Response
    {
        $this->service->syncOpen();
        $user = $request->user();

        return Inertia::render('agents/schedule', [
            'canEdit' => $this->canEdit($user),
            'isAdmin' => $user?->userRole() === UserRole::Administrator,
            'today' => now(AiScheduleService::TZ)->toDateString(),
            'platforms' => collect(AiScheduleService::ORDER)->map(fn (string $p): array => [
                'key' => $p,
                'label' => SocialPost::PLATFORM_LABELS[$p],
                'caption_max' => AiScheduleService::CAPTION_MAX[$p],
            ])->values(),
            'kinds' => collect(AiScheduleService::KIND_LABELS)->map(fn (string $label, string $key): array => [
                'key' => $key,
                'label' => $label,
                'platforms' => AiScheduleService::KIND_PLATFORMS[$key],
            ])->values(),
            'liveStages' => collect(LiveNotice::STAGES)->map(fn (?int $minutes, string $key): array => [
                'key' => $key,
                'label' => SocialBroadcast::KIND_LABELS[$key],
            ])->values(),
            'liveChannels' => collect(LiveNotice::CHANNELS)->map(fn (string $c): array => [
                'key' => $c,
                'label' => $c === 'wa' ? 'Grup WA' : SocialPost::PLATFORM_LABELS[$c],
            ])->values(),
            'lives' => fn () => LiveNoticeController::present(),
            'connections' => fn () => $this->service->connections(),
            'threads' => fn () => $threads->status(),
            'publishHere' => SocialPublishService::enabledHere(),
            'items' => function (): array {
                $rows = ContentPlannerItem::query()
                    ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'POSTED'))
                    ->latest('id')
                    ->limit(60)
                    ->get(['id', 'title', 'approval_status', 'post_date', 'platforms', 'status']);
                $videoByItem = $rows->isEmpty()
                    ? []
                    : ContentPlannerVideo::query()
                        ->whereIn('content_planner_item_id', $rows->pluck('id')->all())
                        ->pluck('original_name', 'content_planner_item_id')
                        ->all();

                return $rows->map(fn (ContentPlannerItem $i): array => [
                    'id' => $i->id,
                    'title' => $i->title,
                    'approved' => $i->approval_status === 'APPROVED',
                    'post_date' => $i->post_date?->format('Y-m-d'),
                    'status' => $i->status,
                    'video' => $videoByItem[$i->id] ?? null,
                ])->all();
            },
            'briefs' => fn () => ContentBrief::query()
                ->whereIn('status', ['disetujui', 'terjadwal'])
                ->latest()
                ->limit(40)
                ->get(['id', 'title', 'status'])
                ->map(fn (ContentBrief $b): array => ['id' => $b->id, 'title' => $b->title, 'status' => $b->status]),
            'plans' => fn () => AiSchedulePlan::query()
                ->with(['item:id,title,approval_status', 'brief:id,title,status', 'creator:id,name', 'slots.post', 'slots.broadcast'])
                ->where('status', '!=', AiSchedulePlan::CANCELLED)
                ->latest('id')
                ->limit(30)
                ->get()
                ->map(fn (AiSchedulePlan $p): array => $this->presentPlan($p)),
        ]);
    }

    public function draft(Request $request, BroadcastMedia $media): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        $data = $request->validate([
            'media_kind' => ['nullable', Rule::in(AiScheduleService::KINDS)],
            'item_id' => ['nullable', 'required_if:media_kind,video', 'required_without:media_kind', 'integer', 'exists:content_planner_items,id'],
            'title' => ['nullable', 'string', 'max:200'],
            'images' => ['nullable', 'array', 'max:'.BroadcastMedia::MAX_IMAGES],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:'.BroadcastMedia::MAX_KB],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => [Rule::in(SocialPost::PLATFORMS)],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'brief_id' => ['nullable', 'integer', 'exists:content_briefs,id'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'item_id.required_if' => 'Pilih konten Content Planner untuk postingan video.',
            'images.max' => 'Paling banyak '.BroadcastMedia::MAX_IMAGES.' foto.',
            'images.*.mimes' => 'Foto harus JPG, PNG, atau WebP.',
        ]);
        $kind = (string) ($data['media_kind'] ?? 'video');

        $images = [];
        try {
            if ($kind === SocialBroadcast::FOTO || $kind === SocialBroadcast::CAROUSEL) {
                $folder = 'social-broadcasts/plans/'.now()->format('Ym').'/'.Str::random(12);
                foreach ((array) $request->file('images', []) as $file) {
                    $images[] = $media->store($file, $folder);
                }
            }
            $plan = $this->service->draft(
                isset($data['item_id']) ? ContentPlannerItem::query()->findOrFail($data['item_id']) : null,
                $data['platforms'],
                $data['start_date'],
                $request->user(),
                $data['brief_id'] ?? null,
                (string) ($data['notes'] ?? ''),
                $kind,
                $images,
                (string) ($data['title'] ?? ''),
            );
        } catch (RuntimeException $e) {
            Storage::disk('local')->delete($images);

            return back()->with('error', $e->getMessage());
        }

        if ($plan->status === AiSchedulePlan::COMPOSING) {
            return back()->with('success', 'AI sedang menonton video lalu menulis caption untuk '.$plan->slots->count().' platform. Lonceng berbunyi saat draf siap, biasanya 1 sampai 3 menit.');
        }

        return back()->with('success', 'Draf Jadwal AI siap untuk '.$plan->slots->count().' platform'.($plan->ai_engine === 'template' ? ' memakai templat karena AI belum aktif.' : '.').' Periksa lalu setujui per platform.');
    }

    public function updateSlot(Request $request, AiScheduleSlot $slot): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        $data = $request->validate([
            'caption' => ['nullable', 'string', 'max:5000'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
        ]);

        try {
            $this->service->updateSlot($slot, trim((string) ($data['caption'] ?? '')), $data['date'], $data['time']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Draf '.SocialPost::PLATFORM_LABELS[$slot->platform].' disimpan.');
    }

    public function approve(Request $request, AiScheduleSlot $slot): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        $tiktok = [];
        // Draf TikTok tidak butuh pilihan privasi: host memilihnya sendiri di aplikasi TikTok.
        if ($slot->platform === SocialPost::TIKTOK && $slot->format !== SocialBroadcast::DRAF) {
            $tiktok = (array) $request->validate([
                'tiktok.privacy_level' => ['required', 'string', 'max:40'],
                'tiktok.allow_comment' => ['boolean'],
                'tiktok.allow_duet' => ['boolean'],
                'tiktok.allow_stitch' => ['boolean'],
                'tiktok.brand_organic' => ['boolean'],
                'tiktok.brand_content' => ['boolean'],
                'tiktok.consent' => ['accepted'],
            ], [
                'tiktok.privacy_level.required' => 'Pilih siapa yang boleh menonton video di TikTok.',
                'tiktok.consent.accepted' => 'Centang persetujuan Music Usage Confirmation TikTok.',
            ])['tiktok'];
        }

        try {
            $post = $this->service->approve($slot, $request->user(), $tiktok);
        } catch (ValidationException $e) {
            return back()->with('error', SocialPost::PLATFORM_LABELS[$slot->platform].': '.AiScheduleService::firstError($e));
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $post->label().' dijadwalkan '.$post->scheduled_at->timezone(AiScheduleService::TZ)->translatedFormat('l, d F Y H:i').' WIB.');
    }

    public function reject(Request $request, AiScheduleSlot $slot): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        try {
            $this->service->reject($slot);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Draf '.SocialPost::PLATFORM_LABELS[$slot->platform].' ditolak.');
    }

    public function stats(Request $request, AiSchedulePlan $plan): RedirectResponse
    {
        $this->service->sync($plan);
        $count = $this->service->refreshStats($plan);

        return back()->with('success', $count > 0 ? "Views {$count} posting diperbarui." : 'Belum ada posting tayang yang bisa dibaca views-nya.');
    }

    /** Saran jam dari data views, dipakai saat tim mengganti tanggal. */
    public function suggest(Request $request, PostingTimeAdvisor $advisor): JsonResponse
    {
        $data = $request->validate([
            'item_id' => ['nullable', 'integer', 'exists:content_planner_items,id'],
            'platform' => ['required', Rule::in(SocialPost::PLATFORMS)],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        return response()->json($advisor->suggest($data['date'], [$data['platform']], isset($data['item_id']) ? (int) $data['item_id'] : null)[$data['platform']] ?? null);
    }

    /** Pilihan privasi akun TikTok, untuk postingan foto yang tidak terhubung ke konten Content Planner. */
    public function tiktokCreator(TikTokPublisher $tiktok): JsonResponse
    {
        if (! $tiktok->ready()) {
            return response()->json(['message' => 'Akun TikTok belum tersambung dengan izin posting. Administrator perlu mengaktifkan posting TikTok di Setelan API lalu menyambungkan ulang akun.'], 422);
        }

        try {
            return response()->json(['creator' => $tiktok->creatorInfo()]);
        } catch (Throwable $e) {
            return response()->json(['message' => 'TikTok: '.$e->getMessage()], 422);
        }
    }

    public function connectThreads(Request $request, ThreadsConnectionService $threads): RedirectResponse
    {
        if (! $threads->isConfigured()) {
            return redirect()->route('agents.schedule')->with('error', 'Isi THREADS_APP_ID dan THREADS_APP_SECRET di file .env server terlebih dahulu.');
        }
        if (LocalConnectGuard::blocks($request)) {
            return redirect()->route('settings.index')->with('error', LocalConnectGuard::message('Threads'));
        }

        $state = Str::random(40);
        $request->session()->put(self::STATE_KEY, $state);

        return redirect()->away($threads->authorizeUrl($state));
    }

    public function threadsCallback(Request $request, ThreadsConnectionService $threads): RedirectResponse
    {
        $expected = (string) $request->session()->pull(self::STATE_KEY, '');
        if ($expected === '' || ! hash_equals($expected, (string) $request->query('state', ''))) {
            return redirect()->route('agents.schedule')->with('error', 'Sesi login Threads tidak valid atau kedaluwarsa. Klik Sambungkan Threads lagi.');
        }
        if ($request->query('error')) {
            return redirect()->route('agents.schedule')->with('error', 'Threads membatalkan login: '.mb_substr((string) ($request->query('error_description') ?: $request->query('error')), 0, 200));
        }

        try {
            $code = trim((string) $request->query('code', ''));
            if ($code === '') {
                return redirect()->route('agents.schedule')->with('error', 'Threads tidak mengirimkan kode otorisasi. Coba sambungkan ulang.');
            }
            // Login ulang sengaja diminta, jadi tetap dikirim walau panggilan otomatis ke Threads sedang dijeda.
            MetaApiBreaker::bypass(fn () => $threads->exchangeCode($code));
        } catch (Throwable $e) {
            return redirect()->route('agents.schedule')->with('error', 'Gagal menyambungkan Threads: '.$e->getMessage());
        }

        // Uji izin posting saat itu juga, supaya blokir atau izin yang kurang ketahuan sekarang.
        if (MetaApiBreaker::bypass(fn () => $threads->checkHealth()) === false) {
            return redirect()->route('agents.schedule')->with('error', 'Login Threads tersimpan, tetapi Threads menolak posting: '.($threads->problem() ?? 'izin belum lengkap.'));
        }

        $name = $threads->status()['username'];

        return redirect()->route('agents.schedule')->with('success', 'Threads tersambung'.($name ? ' ke @'.$name : '').'.');
    }

    public function disconnectThreads(ThreadsConnectionService $threads): RedirectResponse
    {
        $threads->disconnect();

        return back()->with('success', 'Sambungan Threads diputus. Jadwal Threads akan gagal sampai disambungkan lagi.');
    }

    /** Video untuk server Threads lewat tautan bertanda tangan, tanpa login. */
    public function threadsVideo(SocialPost $socialPost): BinaryFileResponse
    {
        abort_unless($socialPost->platform === SocialPost::THREADS, 404);
        $video = $this->service->videoFor($socialPost);

        return response()->file($video->fullPath(), ['Content-Type' => $video->mime]);
    }

    /** Foto rencana untuk pratinjau di halaman, hanya untuk staf yang login. */
    public function planImage(AiSchedulePlan $plan, int $index): StreamedResponse
    {
        $path = ((array) $plan->images)[$index] ?? null;
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=300']);
    }

    /** Gambar postingan untuk server platform lewat tautan bertanda tangan, tanpa login, hanya selama belum tayang. */
    public function broadcastImage(SocialBroadcast $socialBroadcast, int $index): BinaryFileResponse
    {
        $pending = [SocialBroadcast::SCHEDULED, SocialBroadcast::WAITING_LIVE, SocialBroadcast::PUBLISHING, SocialBroadcast::PROCESSING];
        abort_unless(in_array($socialBroadcast->status, $pending, true), 404);
        $path = $socialBroadcast->imagePaths()[$index] ?? null;
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'webm' => 'video/webm',
            default => 'image/jpeg',
        };

        // File dikirim apa adanya agar server platform bisa mengambil video bertahap.
        return response()->file(Storage::disk('local')->path($path), ['Content-Type' => $mime]);
    }

    /** @return array<string, mixed> */
    private function presentPlan(AiSchedulePlan $plan): array
    {
        $order = array_flip(AiScheduleService::ORDER);

        return [
            'id' => $plan->id,
            'status' => $plan->status,
            'status_message' => $plan->status_message,
            'title' => $plan->title ?: $plan->item?->title,
            'media_kind' => $plan->media_kind ?: 'video',
            'kind_label' => AiScheduleService::KIND_LABELS[$plan->media_kind ?: 'video'] ?? 'Video',
            'images' => collect((array) $plan->images)->keys()->map(fn (int $i): string => route('agents.schedule.plan.image', [$plan, $i]))->all(),
            'video_summary' => $plan->video_summary,
            'item' => $plan->item ? ['id' => $plan->item->id, 'title' => $plan->item->title, 'approved' => $plan->item->approval_status === 'APPROVED'] : null,
            'brief' => $plan->brief ? ['id' => $plan->brief->id, 'title' => $plan->brief->title, 'status' => $plan->brief->status] : null,
            'has_video' => $plan->content_planner_item_id !== null && ContentPlannerVideo::query()->where('content_planner_item_id', $plan->content_planner_item_id)->exists(),
            'ai_engine' => $plan->ai_engine,
            'notes' => $plan->notes,
            'creator' => $plan->creator?->name,
            'created_at' => $plan->created_at?->toIso8601String(),
            'slots' => $plan->slots
                ->sortBy(fn (AiScheduleSlot $s): int => $order[$s->platform] ?? 9)
                ->map(function (AiScheduleSlot $s) use ($plan): array {
                    $local = $s->scheduled_at?->copy()->timezone(AiScheduleService::TZ);
                    $target = AiScheduleService::target($s);

                    return [
                        'id' => $s->id,
                        'platform' => $s->platform,
                        'label' => SocialPost::PLATFORM_LABELS[$s->platform] ?? $s->platform,
                        'format' => $s->format,
                        'format_label' => UploadRules::formatLabel($s->format ?? UploadRules::defaultFormat((string) $plan->media_kind, $s->platform), $s->platform),
                        'caption' => $s->caption,
                        'date' => $local?->format('Y-m-d'),
                        'time' => $local?->format('H:i'),
                        'when' => $local?->translatedFormat('l, d F Y H:i'),
                        'reason' => $s->reason,
                        'status' => $s->status,
                        'post' => $target ? [
                            'status' => $target->status,
                            'url' => $target->post_url,
                            'error' => SocialErrorHint::display($target->last_error),
                            'broadcast_id' => $target instanceof SocialBroadcast ? $target->id : null,
                        ] : null,
                        'views' => $s->views,
                        'likes' => $s->likes,
                        'comments' => $s->comments,
                        'stats_checked_at' => $s->stats_checked_at?->toIso8601String(),
                        'stats_error' => $s->stats_error,
                    ];
                })->values()->all(),
        ];
    }

    private function canEdit(?User $user): bool
    {
        return $user !== null && ($user->userRole() === UserRole::Owner || $user->hasPermission(Permission::ContentPlannerManage));
    }

    private function authorizeEdit(?User $user): void
    {
        abort_unless($this->canEdit($user), 403, 'Hanya Owner atau Karyawan berizin Buat jadwal konten yang bisa mengubah Jadwal AI.');
    }
}
