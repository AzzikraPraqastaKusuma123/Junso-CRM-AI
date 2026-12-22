<?php

namespace App\Services\Social;

use App\Models\AiScheduleSlot;
use App\Models\SocialPost;
use App\Services\Agents\AiScheduleService;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Komentar pertama Instagram dan Facebook, misalnya link produk, dikirim sekali setelah postingan tayang.
 * Isinya sudah ditulis dan disetujui tim bersama postingannya. AI tidak menulis atau mengirim komentar sendiri.
 */
class FirstCommentService
{
    /** Komentar tidak dikirim lagi untuk postingan yang sudah lebih lama dari ini. */
    private const MAX_AGE_HOURS = 48;

    public function __construct(private readonly MetaConnectionService $meta) {}

    public function run(): int
    {
        $sent = 0;
        AiScheduleSlot::query()
            ->whereNotNull('first_comment')
            ->where('first_comment', '!=', '')
            ->whereNull('first_comment_status')
            ->where('status', AiScheduleSlot::SCHEDULED)
            ->whereIn('platform', [SocialPost::INSTAGRAM, SocialPost::FACEBOOK])
            ->with(['post', 'broadcast'])
            ->limit(20)
            ->get()
            ->each(function (AiScheduleSlot $slot) use (&$sent): void {
                $sent += $this->sendOne($slot) ? 1 : 0;
            });

        return $sent;
    }

    private function sendOne(AiScheduleSlot $slot): bool
    {
        $target = AiScheduleService::target($slot);
        if ($target === null || in_array($target->status, ['failed', 'cancelled'], true)) {
            $this->mark($slot, AiScheduleSlot::COMMENT_SKIPPED, 'Postingan tidak tayang, komentar tidak dikirim.');

            return false;
        }
        if ($target->status !== 'published') {
            return false;
        }
        if ($target->published_at !== null && $target->published_at->lt(now()->subHours(self::MAX_AGE_HOURS))) {
            $this->mark($slot, AiScheduleSlot::COMMENT_SKIPPED, 'Postingan sudah lebih dari 2 hari, komentar tidak dikirim.');

            return false;
        }
        $objectId = (string) ($target->remote_post_id ?? '');
        $page = $this->meta->page();
        if ($objectId === '' || $page === null) {
            $this->mark($slot, AiScheduleSlot::COMMENT_FAILED, $objectId === '' ? 'ID postingan dari platform belum ada.' : 'Meta belum tersambung.');

            return false;
        }

        try {
            $res = $this->meta->json(Http::timeout(30)->asForm()->post($this->meta->graphUrl($objectId.'/comments'), [
                'message' => (string) $slot->first_comment,
                'access_token' => $page['token'],
            ]));
        } catch (Throwable $e) {
            $message = $e->getMessage();
            $hint = str_contains($message, '(#10)') || str_contains($message, '(#200)') || str_contains(strtolower($message), 'permission')
                ? ' Sambungkan ulang Meta di Setelan API dan izinkan pengelolaan komentar.'
                : '';
            $this->mark($slot, AiScheduleSlot::COMMENT_FAILED, mb_substr($message, 0, 220).$hint);

            return false;
        }

        $slot->forceFill([
            'first_comment_status' => AiScheduleSlot::COMMENT_SENT,
            'first_comment_error' => null,
            'first_comment_id' => isset($res['id']) ? mb_substr((string) $res['id'], 0, 100) : null,
        ])->save();

        return true;
    }

    private function mark(AiScheduleSlot $slot, string $status, string $error): void
    {
        $slot->forceFill(['first_comment_status' => $status, 'first_comment_error' => mb_substr($error, 0, 300)])->save();
    }
}
