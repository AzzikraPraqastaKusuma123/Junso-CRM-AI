<?php

namespace App\Services\Agents;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AiScheduleSlot;
use App\Models\SocialBroadcast;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\ActivityService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lonceng posting: tayang dan gagal untuk video Content Planner, postingan foto dan teks,
 * dan pengumuman LIVE. Satu kejadian hanya dibunyikan sekali, ditandai di tabel posting_bells.
 */
class PostingBellService
{
    public const MODULE = 'Posting Konten';

    public const TZ = 'Asia/Jakarta';

    public function __construct(private readonly ActivityService $activity) {}

    /** Periksa posting yang baru tayang atau gagal dalam 2 hari terakhir. */
    public function scan(): int
    {
        $sent = 0;
        $since = now()->subDays(2);

        $posts = SocialPost::query()->with('item:id,title')
            ->whereIn('status', [SocialPost::PUBLISHED, SocialPost::FAILED])
            ->where('updated_at', '>=', $since)
            ->limit(100)
            ->get();
        foreach ($posts as $post) {
            $event = $post->status === SocialPost::PUBLISHED ? 'tayang' : 'gagal';
            if (! $this->mark('video', $post->id, $event)) {
                continue;
            }
            $fromPlan = AiScheduleSlot::query()->where('social_post_id', $post->id)->exists();
            $this->ring(
                $this->postMessage($event, $post->label(), $post->item?->title ?? 'Konten', $post->scheduled_at, $post->last_error, 'Video'),
                $fromPlan ? '/agen/jadwal' : '/tasks',
                $post->created_by,
                $event,
            );
            $sent++;
        }

        $broadcasts = SocialBroadcast::query()->with('notice.schedule')
            ->whereIn('status', [SocialBroadcast::PUBLISHED, SocialBroadcast::FAILED])
            ->where('updated_at', '>=', $since)
            ->limit(100)
            ->get();
        foreach ($broadcasts as $b) {
            $event = $b->status === SocialBroadcast::PUBLISHED ? 'tayang' : 'gagal';
            if (! $this->mark('siaran', $b->id, $event)) {
                continue;
            }
            $isLive = $b->live_notice_id !== null;
            $title = $isLive
                ? (SocialBroadcast::KIND_LABELS[$b->kind] ?? 'Pengumuman LIVE').' '.($b->notice?->schedule?->host_name ?? '')
                : ($b->title ?: 'Postingan');
            $this->ring(
                $this->postMessage($event, $b->label(), trim($title), $b->published_at ?? $b->scheduled_at, $b->last_error, $isLive ? null : ucfirst($b->format)),
                '/agen/jadwal',
                $b->created_by,
                $event,
                $isLive ? 'LIVE' : self::MODULE,
            );
            $sent++;
        }

        return $sent;
    }

    /** Lonceng ke pembuat draf bahwa Gemini selesai menonton video dan draf siap disetujui. */
    public function draftReady(int $planId, ?int $userId, string $title, bool $watched = true): void
    {
        if (! $this->mark('rencana', $planId, 'siap')) {
            return;
        }
        $user = $userId ? User::query()->find($userId) : null;
        $message = "Draf Jadwal AI siap disetujui: {$title}.".($watched ? ' AI sudah menonton videonya.' : ' Caption memakai templat, mohon dicek.');
        if ($user !== null) {
            $this->activity->record(null, self::MODULE, $message, null, '/agen/jadwal', $user, null, 'posting.draft_ready');
        } else {
            $this->activity->record(null, self::MODULE, $message, null, '/agen/jadwal', null, UserRole::Owner, 'posting.draft_ready');
        }
    }

    /** Lonceng ke penyetuju bahwa pengumuman LIVE siap disetujui. */
    public function liveNoticeReady(int $noticeId, string $message): void
    {
        if (! $this->mark('live', $noticeId, 'draf')) {
            return;
        }
        $this->activity->record(null, 'LIVE', $message, null, '/agen/jadwal#live', null, UserRole::Owner, 'live.notice_ready');
        foreach ($this->editors() as $user) {
            $this->activity->record(null, 'LIVE', $message, null, '/agen/jadwal#live', $user, null, 'live.notice_ready');
        }
    }

    /** Lonceng ke Owner dan karyawan berizin bahwa karyawan mengunggah konten yang menunggu persetujuan. */
    public function uploadSubmitted(int $planId, User $uploader, string $title, int $platforms): void
    {
        if (! $this->mark('upload', $planId, 'diajukan')) {
            return;
        }
        $message = "{$uploader->name} mengunggah konten untuk {$platforms} platform: {$title}. Periksa dan setujui di Upload Konten.";
        $this->activity->record(null, self::MODULE, $message, null, '/tasks?mode=upload', null, UserRole::Owner, 'posting.upload_submitted');
        foreach ($this->editors() as $user) {
            if ($user->id !== $uploader->id) {
                $this->activity->record(null, self::MODULE, $message, null, '/tasks?mode=upload', $user, null, 'posting.upload_submitted');
            }
        }
    }

    private function postMessage(string $event, string $platform, string $title, mixed $at, ?string $error, ?string $format): string
    {
        $what = $format ? "{$format} \"{$title}\"" : $title;
        if ($event === 'tayang') {
            $time = $at ? ' pukul '.$at->copy()->timezone(self::TZ)->format('H.i').' WIB' : '';

            return "Tayang di {$platform}{$time}: {$what}.";
        }

        return "Gagal posting ke {$platform}: {$what}. ".mb_substr((string) $error, 0, 200).' Buka untuk mencoba lagi.';
    }

    private function ring(string $message, string $link, ?int $creatorId, string $event, string $module = self::MODULE): void
    {
        $action = 'posting.'.$event;
        $this->activity->record(null, $module, $message, null, $link, null, UserRole::Owner, $action);

        $creator = $creatorId ? User::query()->where('is_active', true)->find($creatorId) : null;
        if ($creator !== null && $creator->userRole() !== UserRole::Owner) {
            $this->activity->record(null, $module, $message, null, $link, $creator, null, $action);
        }
    }

    /** Karyawan berizin Buat jadwal konten. */
    private function editors(): Collection
    {
        return User::query()->where('is_active', true)->where('role', UserRole::Karyawan->value)->get()
            ->filter(fn (User $u): bool => $u->hasPermission(Permission::ContentPlannerManage))
            ->values();
    }

    /** True bila kejadian ini belum pernah dibunyikan. */
    private function mark(string $source, int $refId, string $event): bool
    {
        return DB::table('posting_bells')->insertOrIgnore([
            'source' => $source,
            'ref_id' => $refId,
            'event' => $event,
            'created_at' => now(),
        ]) === 1;
    }
}
