<?php

namespace App\Http\Controllers\Agents;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\LiveNotice;
use App\Models\LiveSchedule;
use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Models\User;
use App\Models\WaGroupAnnouncement;
use App\Services\Agents\AiScheduleService;
use App\Services\Agents\LiveNoticeService;
use App\Services\Social\Broadcast\BroadcastMedia;
use App\Services\Social\Broadcast\BroadcastPublishService;
use App\Services\Social\SocialErrorHint;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pengumuman LIVE ke pengikut di halaman Jadwal AI, plus coba lagi atau batalkan postingan umum.
 * Melihat: semua staf. Mengubah: Owner atau Karyawan berizin "Buat jadwal konten".
 */
class LiveNoticeController extends Controller
{
    public function __construct(private readonly LiveNoticeService $service) {}

    /**
     * Jadwal LIVE yang akan datang atau sedang berjalan beserta paket pengumumannya.
     *
     * @return list<array<string, mixed>>
     */
    public static function present(): array
    {
        $schedules = LiveSchedule::query()
            ->whereIn('status', ['scheduled', 'started'])
            ->where('scheduled_at', '>=', now()->subHours(6))
            ->where('scheduled_at', '<=', now()->addDays(14))
            ->orderBy('scheduled_at')
            ->limit(12)
            ->get();
        $notices = LiveNotice::query()
            ->with(['broadcasts', 'approver:id,name'])
            ->whereIn('live_schedule_id', $schedules->pluck('id'))
            ->get()
            ->keyBy('live_schedule_id');

        return $schedules->map(function (LiveSchedule $s) use ($notices): array {
            $local = $s->scheduled_at->copy()->timezone(AiScheduleService::TZ);
            $notice = $notices->get($s->id);

            return [
                'schedule_id' => $s->id,
                'host' => $s->host_name,
                'title' => $s->title,
                'platform' => $s->platform,
                'status' => $s->status,
                'when' => $local->translatedFormat('l, d F Y').' pukul '.$local->format('H.i').' WIB',
                'notice' => $notice ? self::presentNotice($notice) : null,
            ];
        })->values()->all();
    }

    /** @return array<string, mixed> */
    private static function presentNotice(LiveNotice $n): array
    {
        $wa = WaGroupAnnouncement::query()->whereIn('id', (array) ($n->wa_announcement_ids ?? []))->get(['id', 'status', 'send_at']);

        return [
            'id' => $n->id,
            'status' => $n->status,
            'drafts' => $n->drafts,
            'channels' => (array) $n->platforms,
            'poster_url' => $n->poster_path ? route('agents.live.poster', $n) : null,
            'ai_engine' => $n->ai_engine,
            'approved_by' => $n->approver?->name,
            'started_at' => $n->started_at?->toIso8601String(),
            'broadcasts' => $n->broadcasts->sortBy('id')->map(fn (SocialBroadcast $b): array => [
                'id' => $b->id,
                'kind' => SocialBroadcast::KIND_LABELS[$b->kind] ?? $b->kind,
                'platform' => SocialPost::PLATFORM_LABELS[$b->platform] ?? $b->platform,
                'format' => $b->format,
                'status' => $b->status,
                'status_label' => SocialBroadcast::STATUS_LABELS[$b->status] ?? $b->status,
                'when' => $b->scheduled_at?->copy()->timezone(AiScheduleService::TZ)->translatedFormat('d M H.i'),
                'url' => $b->post_url,
                'error' => SocialErrorHint::display($b->last_error),
            ])->values()->all(),
            'wa' => $wa->map(fn (WaGroupAnnouncement $a): array => [
                'status' => $a->status,
                'when' => $a->send_at?->copy()->timezone(AiScheduleService::TZ)->translatedFormat('d M H.i'),
            ])->values()->all(),
        ];
    }

    /** Buat draf pengumuman untuk jadwal LIVE yang belum punya. */
    public function draft(Request $request, LiveSchedule $schedule): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        if (! in_array($schedule->status, ['scheduled', 'started'], true)) {
            return back()->with('error', 'Jadwal LIVE ini sudah dibatalkan atau terlewat.');
        }
        $this->service->draftFor($schedule);

        return back()->with('success', 'Draf pengumuman LIVE dibuat. Periksa teksnya lalu setujui.');
    }

    /** Simpan teks dan kanal sebelum disetujui. */
    public function update(Request $request, LiveNotice $notice): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        $data = $this->validated($request);
        if ($notice->status !== LiveNotice::DRAFT) {
            return back()->with('error', 'Pengumuman yang sudah disetujui tidak bisa diubah. Batalkan lalu buat ulang.');
        }

        $notice->forceFill([
            'drafts' => $this->merge($notice, $data['drafts']),
            'platforms' => array_values(array_intersect(LiveNotice::CHANNELS, $data['channels'])),
        ])->save();

        return back()->with('success', 'Draf pengumuman LIVE disimpan.');
    }

    public function poster(Request $request, LiveNotice $notice, BroadcastMedia $media): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        $request->validate([
            'poster' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.BroadcastMedia::MAX_KB],
        ], ['poster.mimes' => 'Poster harus JPG, PNG, atau WebP.']);
        if ($notice->status !== LiveNotice::DRAFT) {
            return back()->with('error', 'Poster hanya bisa diganti sebelum pengumuman disetujui.');
        }

        try {
            $path = $media->store($request->file('poster'), 'social-broadcasts/live/'.$notice->id);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        if ($notice->poster_path) {
            Storage::disk('local')->delete($notice->poster_path);
        }
        $notice->forceFill(['poster_path' => $path])->save();

        return back()->with('success', 'Poster LIVE tersimpan. Instagram sekarang bisa ikut diumumkan.');
    }

    public function posterImage(LiveNotice $notice): StreamedResponse
    {
        abort_unless($notice->poster_path && Storage::disk('local')->exists($notice->poster_path), 404);

        return Storage::disk('local')->response($notice->poster_path, null, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=300']);
    }

    public function approve(Request $request, LiveNotice $notice): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        $data = $this->validated($request);

        try {
            $this->service->approve($notice, $request->user(), $data['channels'], $data['drafts']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pengumuman LIVE disetujui. Dikirim otomatis 3 jam sebelum, 30 menit sebelum, dan saat LIVE dimulai.');
    }

    /** Untuk LIVE di Shopee, Instagram, atau Facebook yang mulainya tidak terdeteksi otomatis. */
    public function announce(Request $request, LiveNotice $notice): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        if ($notice->status !== LiveNotice::APPROVED) {
            return back()->with('error', 'Setujui pengumuman LIVE dulu.');
        }
        if ($notice->started_at !== null) {
            return back()->with('error', 'Pengumuman LIVE mulai sudah dikirim.');
        }
        $count = $this->service->announceStarted($notice, $request->user());

        return back()->with('success', $count > 0 ? "Pengumuman LIVE mulai dikirim ke {$count} kanal dalam 1 menit." : 'Tidak ada kanal yang perlu dikirimi.');
    }

    public function cancel(Request $request, LiveNotice $notice): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        $this->service->cancel($notice);

        return back()->with('success', 'Pengumuman LIVE dibatalkan. Yang sudah tayang tidak ikut terhapus.');
    }

    public function retryBroadcast(Request $request, SocialBroadcast $broadcast, BroadcastPublishService $publisher): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        try {
            $publisher->retry($broadcast);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Postingan '.$broadcast->label().' dicoba lagi dalam 1 menit.');
    }

    public function cancelBroadcast(Request $request, SocialBroadcast $broadcast, BroadcastPublishService $publisher): RedirectResponse
    {
        $this->authorizeEdit($request->user());
        try {
            $publisher->cancel($broadcast);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        if ($broadcast->slot) {
            app(AiScheduleService::class)->sync($broadcast->slot->plan);
        }

        return back()->with('success', 'Postingan '.$broadcast->label().' dibatalkan.');
    }

    /** @return array{channels: list<string>, drafts: array<string, array<string, string>>} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'channels' => ['present', 'array'],
            'channels.*' => [Rule::in(LiveNotice::CHANNELS)],
            'drafts' => ['present', 'array'],
            'drafts.*' => ['array'],
            'drafts.*.*' => ['nullable', 'string', 'max:1000'],
        ]);

        return ['channels' => array_values((array) $data['channels']), 'drafts' => (array) $data['drafts']];
    }

    /**
     * @param  array<string, mixed>  $drafts
     * @return array<string, array<string, string>>
     */
    private function merge(LiveNotice $notice, array $drafts): array
    {
        $merged = (array) $notice->drafts;
        foreach ($drafts as $stage => $texts) {
            foreach ((array) $texts as $channel => $text) {
                if (isset($merged[$stage][$channel])) {
                    $merged[$stage][$channel] = mb_substr(trim((string) $text), 0, 1000);
                }
            }
        }

        return $merged;
    }

    private function authorizeEdit(?User $user): void
    {
        abort_unless(
            $user !== null && ($user->userRole() === UserRole::Owner || $user->hasPermission(Permission::ContentPlannerManage)),
            403,
            'Hanya Owner atau Karyawan berizin Buat jadwal konten yang bisa mengubah pengumuman LIVE.',
        );
    }
}
