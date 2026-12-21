<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use App\Services\WaGateway\WaGatewayFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Bot konsultasi untuk grup komunitas WhatsApp lewat gerbang tidak resmi
 * (Fonnte / Wablas). Menjawab dengan mesin AI yang sama dengan Chat Website,
 * lalu menampilkan percakapannya di dasbor Owner dan Admin.
 *
 * Pengaman:
 * - Grup baru menunggu persetujuan sebelum bot boleh menjawab.
 * - Pesan yang dikirim ulang gerbang hanya diproses sekali.
 * - Jeda balasan per grup dan per pengirim, plus batas balasan per jam,
 *   supaya grup tidak dibanjiri bot dan nomor bot tidak mudah diblokir.
 */
class WhatsAppGroupBotService
{
    /** Awal kalimat yang hampir pasti pertanyaan. */
    private const QUESTION_STARTS = [
        'apa', 'apakah', 'bagaimana', 'gimana', 'gmn', 'kenapa', 'mengapa', 'knp',
        'berapa', 'brp', 'kapan', 'dimana', 'di mana', 'bisakah', 'rekomendasi',
        'ada yang tau', 'ada yg tau', 'mau tanya', 'mau nanya', 'izin tanya', 'ijin tanya',
    ];

    /** Sapaan pembuka yang boleh mendahului kata tanya. */
    private const GREETINGS = 'kak|kakak|min|mimin|admin|halo|hallo|hai|hi|permisi|maaf|pagi|siang|sore|malam';

    /** Jeda minimal antar balasan bot di satu grup, dalam detik. */
    public const GROUP_COOLDOWN_SECONDS = 20;

    /** Jeda minimal antar balasan bot untuk pengirim yang sama, dalam detik. */
    public const SENDER_COOLDOWN_SECONDS = 60;

    /** Batas balasan bot per grup per jam. */
    public const HOURLY_LIMIT = 30;

    public function __construct(
        private readonly WebChatBotService $bot,
        private readonly WaGatewayFactory $gateways,
        private readonly CrmSettingsService $settings,
        private readonly ActivityService $activity,
        private readonly WaGroupCommunityService $community,
    ) {}

    /** Bot grup aktif secara global? */
    public function isEnabled(): bool
    {
        return filter_var($this->settings->get('wa_group_enabled'), FILTER_VALIDATE_BOOL);
    }

    /**
     * Proses satu pesan masuk dari grup secara langsung, termasuk balasannya.
     *
     * @param  array{group_jid: string, group_name: string, sender_name: string, sender_phone: string, body: string, mentioned_bot: bool, message_id?: string, from_me?: bool}  $in
     */
    public function processInbound(array $in, string $provider): ?WaGroupMessage
    {
        $received = $this->receive($in, $provider);
        if ($received === null || ! $received['reply']) {
            return null;
        }

        return $this->reply($received['session'], $received['message']);
    }

    /**
     * Langkah cepat saat webhook masuk: cegah dobel, simpan pesan, dan tentukan
     * perlu dibalas atau tidak. Jawaban AI dibuat terpisah lewat reply().
     *
     * @param  array{group_jid: string, group_name: string, sender_name: string, sender_phone: string, body: string, mentioned_bot: bool, message_id?: string, from_me?: bool}  $in
     * @return array{session: WaGroupSession, message: WaGroupMessage, reply: bool}|null
     */
    public function receive(array $in, string $provider): ?array
    {
        if (! $this->firstDelivery($in)) {
            return null;
        }

        $session = WaGroupSession::query()->firstOrNew(['group_jid' => $in['group_jid']]);
        $isNewGroup = ! $session->exists;
        if ($isNewGroup) {
            $session->provider = $provider;
            $session->mode = WaGroupSession::MODE_BOT;
            // Grup baru menunggu persetujuan Owner atau Admin dulu.
            $session->is_allowed = false;
        }
        if (trim((string) $in['group_name']) !== '' && $in['group_name'] !== $in['group_jid']) {
            $session->group_name = $in['group_name'];
        }
        $session->last_message_preview = Str::limit($in['body'], 200);
        $session->last_message_at = now();
        $fromMe = (bool) ($in['from_me'] ?? false);
        if (! $fromMe) {
            $session->unread_for_admin = min(65000, (int) $session->unread_for_admin + 1);
        }
        $session->save();

        $message = $session->messages()->create([
            'sender_type' => $fromMe ? WaGroupMessage::SENDER_ADMIN : WaGroupMessage::SENDER_MEMBER,
            'sender_name' => $fromMe ? 'Admin lewat HP' : $in['sender_name'],
            'sender_phone' => $in['sender_phone'],
            'body' => $in['body'],
            'meta' => null,
        ]);

        if ($isNewGroup) {
            $this->notifyStaff(
                "Grup WA baru terdeteksi: {$session->displayGroupName()}. Bot belum menjawab di grup ini sampai disetujui.",
                $session,
                'wa-group.new',
            );
        }

        // Pesan dari nomor bot sendiri tidak pernah dibalas, supaya bot tidak menjawab dirinya.
        if ($fromMe) {
            return ['session' => $session, 'message' => $message, 'reply' => false];
        }

        // Penjaga spam: pesan bertautan di grup yang disetujui ditandai, tidak dibalas bot,
        // dan Admin diberi tahu paling sering sekali tiap 10 menit per grup.
        if ($session->is_allowed && $this->community->containsLink($in['body'])) {
            $message->update(['meta' => ['skipped' => 'link_flagged', 'link' => true]]);
            if (Cache::add("wa-group:link:{$session->id}", 1, now()->addMinutes(10))) {
                $who = trim((string) $in['sender_name']) ?: (string) $in['sender_phone'];
                $this->notifyStaff(
                    "Pesan bertautan di grup {$session->displayGroupName()} dari {$who}. Cek apakah ini spam: ".Str::limit($in['body'], 120),
                    $session,
                    'wa-group.link',
                );
            }

            return ['session' => $session, 'message' => $message, 'reply' => false];
        }

        $skip = $this->skipReason($session, $in['body'], (bool) $in['mentioned_bot'], (string) $in['sender_phone']);
        if ($skip !== null) {
            if ($skip !== 'not_question') {
                $message->update(['meta' => ['skipped' => $skip]]);
            }

            return ['session' => $session, 'message' => $message, 'reply' => false];
        }

        return ['session' => $session, 'message' => $message, 'reply' => true];
    }

    /** Buat jawaban AI untuk satu pesan anggota lalu kirim ke grup. */
    public function reply(WaGroupSession $session, WaGroupMessage $question): ?WaGroupMessage
    {
        $session->refresh();
        if (! $this->isEnabled() || ! $session->is_allowed || $session->mode !== WaGroupSession::MODE_BOT) {
            return null;
        }

        // #cekpesanan: data pesanan hanya lewat chat pribadi, grup cukup diberi tahu.
        $private = null;
        if ($this->community->isOrderCheck($question->body)) {
            $check = $this->community->orderCheck((string) $question->sender_phone, (string) $question->sender_name);
            $private = $check['private'];
        }

        // Perintah singkat seperti #promo dijawab langsung dari data CRM, tanpa AI.
        $command = isset($check) ? $check['group'] : $this->community->commandReply($question->body);
        $answer = $command !== null
            ? ['reply' => $command, 'engine' => 'perintah', 'suggest_admin' => false]
            : $this->bot->answerQuestion($question->body, $this->recentHistory($session, $question->id));
        $reply = trim((string) ($answer['reply'] ?? ''));
        if ($reply === '') {
            return null;
        }

        $sent = ['ok' => false, 'message' => 'Gerbang belum dikonfigurasi.'];
        $privateSent = null;
        $gateway = $this->gateways->make();
        if ($gateway !== null) {
            if ($private !== null) {
                $privateSent = $gateway->sendPrivateMessage((string) $question->sender_phone, $private);
                if (! $privateSent['ok']) {
                    $reply = 'Maaf kak, info pesanan belum bisa dikirim lewat chat pribadi. Admin JUNSO akan membantu ya.';
                }
            }
            $sent = $gateway->sendGroupMessage($session->group_jid, $reply);
        }

        $botMsg = $session->messages()->create([
            'sender_type' => WaGroupMessage::SENDER_BOT,
            'sender_name' => 'Bot JUNSO',
            'body' => $reply,
            'meta' => [
                'engine' => $answer['engine'] ?? null,
                'delivered' => $sent['ok'],
                'delivery_message' => $sent['message'],
                'suggest_admin' => (bool) ($answer['suggest_admin'] ?? false),
                'reply_to' => $question->id,
                'private_sent' => $privateSent['ok'] ?? null,
            ],
        ]);

        $session->last_message_preview = Str::limit($reply, 200);
        $session->last_message_at = now();
        $session->save();

        if (! empty($answer['suggest_admin']) && Cache::add("wa-group:need-admin:{$session->id}", 1, now()->addMinutes(10))) {
            $who = trim((string) $question->sender_name) ?: 'Anggota';
            $this->notifyStaff(
                "Bot grup WA butuh bantuan Admin di {$session->displayGroupName()}. {$who} bertanya: ".Str::limit($question->body, 160),
                $session,
                'wa-group.needs-admin',
            );
        }

        if (! $sent['ok'] && Cache::add('wa-group:send-failed', 1, now()->addMinutes(30))) {
            $this->notifyStaff(
                "Balasan bot gagal terkirim ke grup {$session->displayGroupName()}: {$sent['message']}",
                $session,
                'wa-group.send-failed',
            );
        }

        return $botMsg;
    }

    /** Balasan manual dari Owner atau Admin yang dikirim ke grup. */
    public function sendAdminReply(WaGroupSession $session, User $admin, string $body): WaGroupMessage
    {
        $clean = trim($body);

        $sent = ['ok' => false, 'message' => 'Gerbang belum dikonfigurasi.'];
        $gateway = $this->gateways->make();
        if ($gateway !== null) {
            $sent = $gateway->sendGroupMessage($session->group_jid, $clean);
        }

        $msg = $session->messages()->create([
            'sender_type' => WaGroupMessage::SENDER_ADMIN,
            'sender_user_id' => $admin->id,
            'sender_name' => $admin->name,
            'body' => $clean,
            'meta' => ['delivered' => $sent['ok'], 'delivery_message' => $sent['message']],
        ]);

        $session->mode = WaGroupSession::MODE_ADMIN;
        $session->assigned_user_id = $admin->id;
        $session->unread_for_admin = 0;
        $session->last_message_preview = Str::limit($clean, 200);
        $session->last_message_at = now();
        $session->save();

        return $msg;
    }

    /**
     * Gerbang kadang mengirim ulang pesan yang sama. Pakai ID pesan bila ada,
     * kalau tidak ada pakai isi pesan dalam rentang 2 menit.
     *
     * @param  array<string, mixed>  $in
     */
    private function firstDelivery(array $in): bool
    {
        $id = trim((string) ($in['message_id'] ?? ''));
        if ($id !== '') {
            return Cache::add('wa-group:in:'.sha1($in['group_jid'].'|'.$id), 1, now()->addDay());
        }

        return Cache::add(
            'wa-group:in:'.sha1($in['group_jid'].'|'.$in['sender_phone'].'|'.$in['body']),
            1,
            now()->addMinutes(2),
        );
    }

    /** Alasan bot tidak membalas, atau null bila boleh membalas. */
    private function skipReason(WaGroupSession $session, string $body, bool $mentioned, string $senderPhone): ?string
    {
        if (! $this->isEnabled()) {
            return 'bot_off';
        }
        if (! $session->is_allowed) {
            return 'group_not_approved';
        }
        if ($session->mode !== WaGroupSession::MODE_BOT) {
            return 'admin_mode';
        }

        $mode = strtolower(trim((string) $this->settings->get('wa_group_reply_mode'))) ?: 'mention_or_question';
        $wanted = $mode === 'all' || $this->community->isCommand($body) || $mentioned || $this->mentionsTrigger($body) || $this->looksLikeQuestion($body);
        if (! $wanted) {
            return 'not_question';
        }

        $hourKey = "wa-group:hour:{$session->id}";
        if (RateLimiter::tooManyAttempts($hourKey, self::HOURLY_LIMIT)) {
            return 'hourly_limit';
        }
        $sender = preg_replace('/\D+/', '', $senderPhone) ?: 'anon';
        if (Cache::has("wa-group:cd:{$session->id}:{$sender}")) {
            return 'sender_cooldown';
        }
        if (! Cache::add("wa-group:cd:{$session->id}", 1, self::GROUP_COOLDOWN_SECONDS)) {
            return 'group_cooldown';
        }

        Cache::put("wa-group:cd:{$session->id}:{$sender}", 1, self::SENDER_COOLDOWN_SECONDS);
        RateLimiter::hit($hourKey, 3600);

        return null;
    }

    private function mentionsTrigger(string $body): bool
    {
        $trigger = mb_strtolower(trim((string) $this->settings->get('wa_group_trigger_word')));
        if ($trigger === '') {
            return false;
        }

        return str_contains(mb_strtolower($body), $trigger);
    }

    /**
     * Pertanyaan bila ada tanda tanya, atau kalimat dibuka kata tanya.
     * Kata umum seperti "bisa" atau "minta" di tengah kalimat tidak lagi dihitung,
     * supaya bot tidak menyela obrolan santai.
     */
    public function looksLikeQuestion(string $body): bool
    {
        $lower = mb_strtolower(trim($body));
        if (mb_strlen($lower) < 8 || ! preg_match('/\p{L}{3,}/u', $lower)) {
            return false;
        }
        if (str_contains($lower, '?')) {
            return true;
        }

        $starts = implode('|', array_map(fn (string $w): string => preg_quote($w, '/'), self::QUESTION_STARTS));

        return preg_match('/^(?:(?:'.self::GREETINGS.')[\s,!.]+)*(?:'.$starts.')\b/u', $lower) === 1;
    }

    private function recentHistory(WaGroupSession $session, int $upToId): string
    {
        return $session->messages()
            ->reorder()
            ->where('id', '<', $upToId)
            ->latest('id')
            ->limit(6)
            ->get()
            ->reverse()
            ->map(fn (WaGroupMessage $m): string => strtoupper($m->sender_type).': '.mb_substr($m->body, 0, 240))
            ->implode("\n");
    }

    private function notifyStaff(string $message, WaGroupSession $session, string $action): void
    {
        $link = '/admin/wa-groups?session='.$session->id;
        foreach ([UserRole::Owner, UserRole::Administrator] as $role) {
            $this->activity->record(null, 'Grup WA', $message, null, $link, null, $role, $action);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeSession(WaGroupSession $session): array
    {
        return [
            'id' => $session->id,
            'provider' => $session->provider,
            'group_name' => $session->displayGroupName(),
            'group_jid' => $session->group_jid,
            'mode' => $session->mode,
            'is_allowed' => $session->is_allowed,
            'unread_for_admin' => (int) $session->unread_for_admin,
            'last_message_preview' => $session->last_message_preview,
            'last_message_at' => $session->last_message_at?->toIso8601String(),
            'assigned_user' => $session->assignedUser?->name,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeMessage(WaGroupMessage $msg): array
    {
        return [
            'id' => $msg->id,
            'sender_type' => $msg->sender_type,
            'sender_name' => $msg->sender_name,
            'sender_phone' => $msg->sender_phone,
            'body' => $msg->body,
            'delivered' => (bool) ($msg->meta['delivered'] ?? true),
            'skipped' => $msg->meta['skipped'] ?? null,
            'link' => (bool) ($msg->meta['link'] ?? false),
            'created_at' => $msg->created_at?->toIso8601String(),
        ];
    }
}
