<?php

namespace App\Services;

use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tindak lanjut bot grup WA, dijalankan penjadwal tiap menit:
 * 1. menjawab pertanyaan di antrean setelah jedanya selesai;
 * 2. mengingatkan tim bila pertanyaan Butuh Admin belum dibalas 10 dan 30 menit;
 * 3. mengembalikan grup ke mode bot bila Admin yang tadi membalas sudah diam 30 menit.
 */
class WaGroupFollowUpService
{
    /** Pengingat pertama dan kedua untuk pertanyaan Butuh Admin, dalam menit. */
    public const REMIND_AFTER = [1 => 10, 2 => 30];

    public function __construct(
        private readonly WhatsAppGroupBotService $bot,
        private readonly WaGroupStaff $staff,
    ) {}

    /** @return array{answered: int, escalated: int, reminded: int, returned: int} */
    public function run(): array
    {
        $queue = $this->processQueue();

        return [
            'answered' => $queue['answered'],
            'escalated' => $queue['escalated'],
            'reminded' => $this->remindOpen(),
            'returned' => $this->returnIdleGroupsToBot(),
        ];
    }

    /** @return array{answered: int, escalated: int} */
    public function processQueue(): array
    {
        $answered = 0;
        $escalated = 0;

        $due = WaGroupMessage::query()
            ->with('session')
            ->whereNotNull('reply_due_at')
            ->where('reply_due_at', '<=', now())
            ->orderBy('id')
            ->limit(20)
            ->get();

        foreach ($due as $msg) {
            // Kunci dulu supaya tidak dijawab dua kali bila penjadwal berjalan bersamaan.
            $locked = WaGroupMessage::query()->whereKey($msg->id)->whereNotNull('reply_due_at')->update(['reply_due_at' => null]);
            if ($locked === 0) {
                continue;
            }
            $msg->reply_due_at = null;

            if ($msg->created_at !== null && $msg->created_at->lt(now()->subMinutes(WhatsAppGroupBotService::QUEUE_MAX_AGE_MINUTES))) {
                $this->bot->markNeedsAdmin($msg, 'queue_expired');
                $escalated++;

                continue;
            }

            try {
                $result = $this->bot->replyQueued($msg);
            } catch (Throwable) {
                $result = 'dropped';
            }

            if ($result === 'later') {
                // Grup baru saja dibalas: coba lagi setelah jeda grup selesai.
                $msg->update(['reply_due_at' => now()->addSeconds(WhatsAppGroupBotService::GROUP_COOLDOWN_SECONDS)]);
            } elseif ($result === 'sent') {
                $msg->update(['meta' => [...($msg->meta ?? []), 'skipped' => null, 'queued_answered' => true]]);
                $answered++;
            }
        }

        return ['answered' => $answered, 'escalated' => $escalated];
    }

    public function remindOpen(): int
    {
        $count = 0;
        foreach (self::REMIND_AFTER as $level => $minutes) {
            $items = WaGroupMessage::query()
                ->with('session')
                ->where('needs_admin_status', WaGroupMessage::NEEDS_ADMIN_OPEN)
                ->where('needs_admin_reminded', $level - 1)
                ->where('needs_admin_at', '<=', now()->subMinutes($minutes))
                ->orderBy('id')
                ->limit(30)
                ->get();

            foreach ($items as $msg) {
                $msg->update(['needs_admin_reminded' => $level]);
                $session = $msg->session;
                if ($session === null) {
                    continue;
                }
                $who = trim((string) $msg->sender_name) ?: 'Anggota';
                $prefix = $level === 1
                    ? "Pengingat: pertanyaan di grup {$session->displayGroupName()} belum dibalas {$minutes} menit."
                    : "Mendesak: pertanyaan di grup {$session->displayGroupName()} sudah {$minutes} menit belum dibalas.";
                $this->staff->notify($prefix." {$who}: ".Str::limit((string) $msg->body, 140), $session, 'wa-group.needs-admin-reminder');
                $count++;
            }
        }

        return $count;
    }

    public function returnIdleGroupsToBot(): int
    {
        $sessions = WaGroupSession::query()
            ->where('mode', WaGroupSession::MODE_ADMIN)
            ->where('auto_admin', true)
            ->where('admin_replied_at', '<=', now()->subMinutes(WhatsAppGroupBotService::ADMIN_IDLE_MINUTES))
            ->limit(50)
            ->get();

        foreach ($sessions as $session) {
            $session->update(['mode' => WaGroupSession::MODE_BOT, 'auto_admin' => false]);
            $session->messages()->create([
                'sender_type' => WaGroupMessage::SENDER_SYSTEM,
                'sender_name' => 'Sistem',
                'body' => 'Grup kembali ke mode bot otomatis karena Admin tidak membalas lagi selama '.WhatsAppGroupBotService::ADMIN_IDLE_MINUTES.' menit.',
                'meta' => ['auto_return' => true],
            ]);
        }

        return $sessions->count();
    }
}
