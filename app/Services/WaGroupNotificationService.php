<?php

namespace App\Services;

use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use Illuminate\Support\Str;

/**
 * Notifikasi Bot Grup WA untuk aplikasi Android CRM Junso, khusus Owner dan Administrator.
 * Setiap kabar membawa nama grup, pengirim, isi pertanyaan, dan alasan admin perlu turun tangan,
 * supaya terbaca jelas dari notifikasi HP tanpa membuka aplikasi.
 * Tanpa titik awal, hanya titik awal yang dikembalikan agar pesan lama tidak dikabarkan ulang.
 */
class WaGroupNotificationService
{
    /**
     * @return array{after_msg: int, after_session: int, items: list<array<string, mixed>>}
     */
    public function pending(?int $afterMessageId, ?int $afterSessionId): array
    {
        $latestMessageId = (int) WaGroupMessage::query()->max('id');
        $latestSessionId = (int) WaGroupSession::query()->max('id');
        if ($afterMessageId === null || $afterSessionId === null) {
            return ['after_msg' => $latestMessageId, 'after_session' => $latestSessionId, 'items' => []];
        }

        $items = [];

        $newGroups = WaGroupSession::query()->where('id', '>', $afterSessionId)->orderBy('id')->limit(20)->get();
        foreach ($newGroups as $session) {
            $items[] = $this->item('new_group', $session, null, [
                'title' => 'Grup baru terdeteksi',
                'body' => "Bot masuk ke grup {$session->displayGroupName()}. Bot belum menjawab di grup ini sampai Anda setujui.",
            ]);
        }

        $messages = WaGroupMessage::query()
            ->with('session')
            ->where('id', '>', $afterMessageId)
            ->orderBy('id')
            ->limit(300)
            ->get();
        $questions = WaGroupMessage::query()
            ->whereIn('id', $messages->map(fn (WaGroupMessage $m): int => (int) ($m->meta['reply_to'] ?? 0))->filter()->unique())
            ->get()
            ->keyBy('id');

        foreach ($messages as $msg) {
            $session = $msg->session;
            if ($session === null) {
                continue;
            }
            $meta = $msg->meta ?? [];

            if ($msg->sender_type === WaGroupMessage::SENDER_MEMBER) {
                if (($meta['skipped'] ?? null) === 'link_flagged') {
                    $items[] = $this->item('link', $session, $msg, [
                        'title' => 'Kemungkinan spam',
                        'body' => $this->clean($msg->body),
                    ]);
                } elseif ($session->mode === WaGroupSession::MODE_ADMIN && $session->is_allowed) {
                    $items[] = $this->item('admin_chat', $session, $msg, [
                        'title' => 'Pesan baru, grup ditangani Admin',
                        'body' => $this->clean($msg->body),
                    ]);
                }

                continue;
            }

            if ($msg->sender_type === WaGroupMessage::SENDER_BOT && ! empty($meta['suggest_admin'])) {
                $question = $questions->get((int) ($meta['reply_to'] ?? 0));
                $items[] = $this->item('needs_admin', $session, $question ?? $msg, [
                    'title' => 'Bot butuh bantuan Admin',
                    'body' => $this->clean($question?->body ?? $msg->body),
                    'bot_reply' => $this->clean($msg->body),
                ]);

                continue;
            }

            if (in_array($msg->sender_type, [WaGroupMessage::SENDER_BOT, WaGroupMessage::SENDER_ADMIN], true)
                && array_key_exists('delivered', $meta) && $meta['delivered'] === false && empty($meta['test'])) {
                $items[] = $this->item('send_failed', $session, $msg, [
                    'title' => 'Pesan gagal terkirim ke grup',
                    'body' => $this->clean($msg->body),
                    'reason' => Str::limit((string) ($meta['delivery_message'] ?? ''), 160),
                ]);
            }
        }

        return [
            'after_msg' => max($latestMessageId, $afterMessageId),
            'after_session' => max($latestSessionId, $afterSessionId),
            'items' => array_slice($items, -20),
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function item(string $kind, WaGroupSession $session, ?WaGroupMessage $msg, array $extra): array
    {
        return $extra + [
            'kind' => $kind,
            'session_id' => $session->id,
            'group' => $session->displayGroupName(),
            'approved' => (bool) $session->is_allowed,
            'sender' => $msg !== null && $msg->sender_type === WaGroupMessage::SENDER_MEMBER
                ? (trim((string) $msg->sender_name) ?: 'Anggota')
                : null,
            'at' => ($msg?->created_at ?? $session->created_at)?->toIso8601String(),
            'url' => '/admin/wa-groups?session='.$session->id,
        ];
    }

    private function clean(?string $text): string
    {
        return Str::limit(trim((string) $text), 300);
    }
}
