<?php

namespace App\Services;

use App\Models\CrmSetting;
use App\Models\User;
use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use App\Services\WaGateway\WaGatewayFactory;
use App\Services\WaGateway\WaMedia;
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
 * - Pertanyaan yang kena jeda diantre, bukan dibuang. Yang tidak bisa dijawab bot
 *   masuk daftar Butuh Admin dengan pengingat bertingkat.
 * - Mode uji: bot hanya merekam pesan grup tanpa membalas.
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

    /** Pertanyaan di antrean yang lebih tua dari ini dioper ke Admin, karena jawabannya sudah basi. */
    public const QUEUE_MAX_AGE_MINUTES = 15;

    /** Grup yang pindah ke mode Admin karena Admin membalas kembali ke mode bot setelah Admin diam selama ini. */
    public const ADMIN_IDLE_MINUTES = 30;

    /** Mode uji: bot merekam pesan grup tanpa membalas, untuk mencocokkan format gerbang. */
    public const LISTEN_ONLY_SETTING = 'wa_group_listen_only';

    /** Kata yang menandai pertanyaan belanja walau tanpa tanda tanya, misalnya "harga serum kak". */
    private const SHOPPING_WORDS = 'harga|hrg|hrga|berapaan|brpan|pricelist|price list|ready|redy|stok|stock|restock|promo|diskon|ongkir|cod|cara order|cara beli|cara pesan|link beli|link order|masih ada|ada ga|ada gak|ada nggak|ada tidak';

    public function __construct(
        private readonly WebChatBotService $bot,
        private readonly WaGatewayFactory $gateways,
        private readonly CrmSettingsService $settings,
        private readonly WaGroupCommunityService $community,
        private readonly WaGroupStaff $staff,
        private readonly WaGroupSendGuard $sendGuard,
    ) {}

    public static function listenOnly(): bool
    {
        return filter_var(CrmSetting::get(self::LISTEN_ONLY_SETTING), FILTER_VALIDATE_BOOL);
    }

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
            'media_type' => $in['media_type'] ?? null,
        ]);

        if ($isNewGroup) {
            $this->notifyStaff(
                "Grup WA baru terdeteksi: {$session->displayGroupName()}. Bot belum menjawab di grup ini sampai disetujui.",
                $session,
                'wa-group.new',
            );
        }

        // Pesan dari nomor bot sendiri tidak pernah dibalas, supaya bot tidak menjawab dirinya.
        // Admin yang mengetik langsung dari HP bot dihitung sudah menangani pertanyaan di grup itu.
        if ($fromMe) {
            $this->closeNeedsAdmin($session, null);
            if ($session->mode === WaGroupSession::MODE_ADMIN) {
                $session->update(['admin_replied_at' => now()]);
            }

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

        $skip = $this->skipReason($session, $in['body'], (bool) $in['mentioned_bot'], (string) $in['sender_phone'], $in['media_type'] ?? null);
        if ($skip !== null) {
            $this->handleSkip($session, $message, $skip);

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

        // Anti blokir: kiriman otomatis berhenti saat batas harian tercapai, pertanyaannya dioper ke Admin.
        if (! $this->sendGuard->canAutoSend()) {
            $this->markNeedsAdmin($question, 'daily_limit');

            return null;
        }

        // Foto, voice note, video, dan dokumen tidak bisa dibaca bot: balas sopan lalu oper ke Admin.
        // Perintah singkat seperti #promo dijawab langsung dari data CRM, tanpa AI.
        $command = isset($check) ? $check['group'] : $this->community->commandReply($question->body);
        $answer = match (true) {
            $question->media_type !== null && $question->media_type !== WaMedia::STICKER => [
                'reply' => $this->mediaAck((string) $question->sender_name, (string) $question->media_type),
                'engine' => 'lampiran',
                'suggest_admin' => true,
            ],
            $command !== null => ['reply' => $command, 'engine' => 'perintah', 'suggest_admin' => false],
            default => $this->bot->answerQuestion($question->body, $this->recentHistory($session, $question->id)),
        };
        $reply = trim((string) ($answer['reply'] ?? ''));
        if ($reply === '') {
            return null;
        }
        // Di grup yang ramai, jawaban AI menyapa nama penanya supaya jelas untuk siapa.
        if (! in_array($answer['engine'] ?? null, ['perintah', 'lampiran'], true)) {
            $reply = $this->greet((string) $question->sender_name, $reply);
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
        if ($sent['ok']) {
            $this->sendGuard->afterSend();
        }

        if (! empty($answer['suggest_admin'])) {
            $this->markNeedsAdmin($question, ($answer['engine'] ?? null) === 'lampiran' ? 'media' : 'bot_asked');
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

        // Grup yang tadinya dijawab bot kembali otomatis ke mode bot bila Admin diam 30 menit.
        if ($session->mode === WaGroupSession::MODE_BOT) {
            $session->auto_admin = true;
        }
        $session->mode = WaGroupSession::MODE_ADMIN;
        $session->admin_replied_at = now();
        $session->assigned_user_id = $admin->id;
        $session->unread_for_admin = 0;
        $session->last_message_preview = Str::limit($clean, 200);
        $session->last_message_at = now();
        $session->save();

        $this->closeNeedsAdmin($session, $admin);

        return $msg;
    }

    /**
     * Jawab pertanyaan dari antrean setelah jedanya selesai.
     *
     * @return 'sent'|'later'|'dropped'
     */
    public function replyQueued(WaGroupMessage $question): string
    {
        $session = $question->session;
        if ($session === null || ! $this->isEnabled() || self::listenOnly() || ! $session->is_allowed || $session->mode !== WaGroupSession::MODE_BOT) {
            return 'dropped';
        }

        $hourKey = "wa-group:hour:{$session->id}";
        if (RateLimiter::tooManyAttempts($hourKey, self::HOURLY_LIMIT)) {
            $this->markNeedsAdmin($question, 'hourly_limit');

            return 'dropped';
        }
        if (! Cache::add("wa-group:cd:{$session->id}", 1, self::GROUP_COOLDOWN_SECONDS)) {
            return 'later';
        }
        $sender = preg_replace('/\D+/', '', (string) $question->sender_phone) ?: 'anon';
        Cache::put("wa-group:cd:{$session->id}:{$sender}", 1, self::SENDER_COOLDOWN_SECONDS);
        RateLimiter::hit($hourKey, 3600);

        return $this->reply($session, $question) !== null ? 'sent' : 'dropped';
    }

    /**
     * Chat pribadi ke nomor bot. Saat ini hanya untuk cek pesanan dengan kata CEK,
     * karena di chat pribadi nomor anggota terbaca walau di grup tersembunyi.
     * Isi chat pribadi tidak disimpan.
     *
     * @param  array{sender_phone: string, sender_name: string, body: string, message_id: string, from_me: bool}  $in
     * @return 'sent'|'failed'|'ignored'|'duplicate'|'limited'
     */
    public function handlePrivate(array $in): string
    {
        if ($in['from_me'] || ! $this->isEnabled() || self::listenOnly() || ! $this->community->isPrivateCheck($in['body'])) {
            return 'ignored';
        }

        $phone = preg_replace('/\D+/', '', $in['sender_phone']) ?? '';
        $key = $in['message_id'] !== '' ? $in['message_id'] : $phone.'|'.$in['body'];
        if (! Cache::add('wa-group:pm:'.sha1($key), 1, now()->addMinutes(10))) {
            return 'duplicate';
        }
        if ($phone === '' || ! Cache::add("wa-group:pm-cd:{$phone}", 1, 60) || ! $this->sendGuard->canAutoSend()) {
            return 'limited';
        }

        $gateway = $this->gateways->make();
        if ($gateway === null) {
            return 'failed';
        }
        $check = $this->community->orderCheck($in['sender_phone'], $in['sender_name']);
        $sent = $gateway->sendPrivateMessage($in['sender_phone'], $check['private'] ?? $check['group']);

        return $sent['ok'] ? 'sent' : 'failed';
    }

    /** Tandai pertanyaan anggota sebagai Butuh Admin, lalu kabari tim paling sering sekali tiap 10 menit per grup. */
    public function markNeedsAdmin(WaGroupMessage $question, string $reason): void
    {
        if ($question->needs_admin_status === WaGroupMessage::NEEDS_ADMIN_OPEN) {
            return;
        }
        $question->update([
            'needs_admin_status' => WaGroupMessage::NEEDS_ADMIN_OPEN,
            'needs_admin_reason' => $reason,
            'needs_admin_at' => now(),
            'needs_admin_reminded' => 0,
            'reply_due_at' => null,
        ]);

        $session = $question->session;
        if ($session !== null && Cache::add("wa-group:need-admin:{$session->id}", 1, now()->addMinutes(10))) {
            $who = trim((string) $question->sender_name) ?: 'Anggota';
            $this->staff->notify(
                "Bot grup WA butuh bantuan Admin di {$session->displayGroupName()}. {$who}: ".Str::limit($question->body, 160),
                $session,
                'wa-group.needs-admin',
            );
        }
    }

    /** Pertanyaan Butuh Admin ditandai selesai oleh Admin atau CS. */
    public function markHandled(WaGroupMessage $question, User $user): void
    {
        if ($question->needs_admin_status !== WaGroupMessage::NEEDS_ADMIN_OPEN) {
            return;
        }
        $question->update([
            'needs_admin_status' => WaGroupMessage::NEEDS_ADMIN_HANDLED,
            'handled_by' => $user->id,
            'handled_at' => now(),
        ]);
    }

    /** Semua pertanyaan terbuka di grup itu dianggap sudah ditangani saat Admin membalas. */
    private function closeNeedsAdmin(WaGroupSession $session, ?User $admin): void
    {
        $session->messages()
            ->reorder()
            ->where('needs_admin_status', WaGroupMessage::NEEDS_ADMIN_OPEN)
            ->update([
                'needs_admin_status' => WaGroupMessage::NEEDS_ADMIN_HANDLED,
                'handled_by' => $admin?->id,
                'handled_at' => now(),
            ]);
        // Pertanyaan yang masih antre tidak perlu dijawab bot lagi setelah Admin turun tangan.
        $session->messages()->reorder()->whereNotNull('reply_due_at')->update(['reply_due_at' => null]);
    }

    /**
     * Pesan yang tidak dibalas langsung: kena jeda masuk antrean, kena batas per jam dioper ke Admin.
     */
    private function handleSkip(WaGroupSession $session, WaGroupMessage $message, string $skip): void
    {
        if (in_array($skip, ['not_question', 'sticker'], true)) {
            return;
        }

        if (in_array($skip, ['group_cooldown', 'sender_cooldown'], true)) {
            $wait = $skip === 'group_cooldown' ? self::GROUP_COOLDOWN_SECONDS : self::SENDER_COOLDOWN_SECONDS;
            $message->update(['meta' => ['skipped' => 'queued'], 'reply_due_at' => now()->addSeconds($wait)]);

            return;
        }

        $message->update(['meta' => ['skipped' => $skip]]);
        if ($skip === 'hourly_limit') {
            $this->markNeedsAdmin($message, 'hourly_limit');
        }
    }

    private function mediaAck(string $senderName, string $media): string
    {
        $who = $this->firstName($senderName);
        $what = mb_strtolower(WaMedia::label($media));

        return 'Terima kasih '.($who !== null ? "Kak {$who}" : 'kak').", {$what} sudah kami terima. Admin JUNSO akan cek dan membalas di sini ya.";
    }

    private function greet(string $senderName, string $reply): string
    {
        $who = $this->firstName($senderName);
        if ($who === null || mb_stripos($reply, $who) !== false) {
            return $reply;
        }

        return "Kak {$who}, ".$reply;
    }

    /** Nama depan penanya yang aman disapa, atau null bila tidak jelas. */
    private function firstName(string $senderName): ?string
    {
        $first = trim((string) preg_replace('/[^\p{L}\s]/u', ' ', $senderName));
        $first = (string) (preg_split('/\s+/u', $first)[0] ?? '');
        if (mb_strlen($first) < 2 || mb_strlen($first) > 20 || in_array(mb_strtolower($first), ['anggota', 'admin', 'kak', 'kakak'], true)) {
            return null;
        }

        return mb_convert_case($first, MB_CASE_TITLE);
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
    private function skipReason(WaGroupSession $session, string $body, bool $mentioned, string $senderPhone, ?string $media = null): ?string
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
        if (self::listenOnly()) {
            return 'listen_only';
        }
        if ($media === WaMedia::STICKER) {
            return 'sticker';
        }
        // Foto atau voice note dari pengirim yang sama cukup dibalas sekali tiap 10 menit.
        if ($media !== null) {
            $sender = preg_replace('/\D+/', '', $senderPhone) ?: 'anon';
            if (! Cache::add("wa-group:media:{$session->id}:{$sender}", 1, now()->addMinutes(10))) {
                return 'media_repeat';
            }
        }

        $mode = strtolower(trim((string) $this->settings->get('wa_group_reply_mode'))) ?: 'mention_or_question';
        $wanted = $media !== null || $mode === 'all' || $this->community->isCommand($body) || $mentioned || $this->mentionsTrigger($body) || $this->looksLikeQuestion($body);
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
        if (! preg_match('/\p{L}{3,}/u', $lower)) {
            return false;
        }
        // Pertanyaan belanja singkat seperti "harga serum kak", "ready?", atau "berapaan kak".
        if (mb_strlen($lower) <= 120 && preg_match('/(?<![\p{L}])(?:'.self::SHOPPING_WORDS.')(?![\p{L}])/u', $lower) === 1) {
            return mb_strlen($lower) >= 5;
        }
        if (mb_strlen($lower) < 8) {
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
        $this->staff->notify($message, $session, $action);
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
            'media_type' => $msg->media_type,
            'hidden_number' => $msg->sender_type === WaGroupMessage::SENDER_MEMBER && WaGroupCommunityService::isHiddenNumber($msg->sender_phone),
            'queued' => $msg->reply_due_at !== null,
            'needs_admin' => $msg->needs_admin_status,
            'needs_admin_reason' => $msg->needs_admin_reason,
            'created_at' => $msg->created_at?->toIso8601String(),
        ];
    }
}
