<?php

namespace App\Services;

use App\Models\User;
use App\Models\WaGroupMessage;
use App\Models\WaGroupSession;
use App\Services\WaGateway\WaGatewayFactory;
use App\Services\WaGateway\WaGatewayInterface;
use Illuminate\Support\Str;

/**
 * Bot konsultasi untuk grup komunitas WhatsApp lewat gerbang tidak resmi
 * (Fonnte / Wablas). Menjawab dengan mesin AI yang sama dengan Chat Website,
 * lalu menampilkan percakapannya di dasbor Admin.
 */
class WhatsAppGroupBotService
{
    /** Kata tanya umum bahasa Indonesia untuk mendeteksi pertanyaan. */
    private const QUESTION_WORDS = [
        'apa', 'apakah', 'bagaimana', 'gimana', 'kenapa', 'mengapa', 'berapa',
        'kapan', 'dimana', 'di mana', 'bisakah', 'bisa', 'boleh', 'rekomendasi',
        'saran', 'cocok', 'gmn', 'tanya', 'nanya', 'minta', 'tolong',
    ];

    public function __construct(
        private readonly WebChatBotService $bot,
        private readonly WaGatewayFactory $gateways,
        private readonly CrmSettingsService $settings,
    ) {}

    /** Bot grup aktif secara global? */
    public function isEnabled(): bool
    {
        return filter_var($this->settings->get('wa_group_enabled'), FILTER_VALIDATE_BOOL);
    }

    /**
     * Proses satu pesan masuk dari grup. Mengembalikan balasan yang dikirim bot, atau null.
     *
     * @param  array{group_jid: string, group_name: string, sender_name: string, sender_phone: string, body: string, mentioned_bot: bool}  $in
     */
    public function processInbound(array $in, string $provider): ?WaGroupMessage
    {
        $session = WaGroupSession::query()->firstOrNew(['group_jid' => $in['group_jid']]);
        if (! $session->exists) {
            $session->provider = $provider;
            $session->mode = WaGroupSession::MODE_BOT;
            $session->is_allowed = true;
        }
        if (trim((string) $in['group_name']) !== '') {
            $session->group_name = $in['group_name'];
        }
        $session->last_message_preview = Str::limit($in['body'], 200);
        $session->last_message_at = now();
        $session->unread_for_admin = (int) $session->unread_for_admin + 1;
        $session->save();

        $session->messages()->create([
            'sender_type' => WaGroupMessage::SENDER_MEMBER,
            'sender_name' => $in['sender_name'],
            'sender_phone' => $in['sender_phone'],
            'body' => $in['body'],
            'meta' => null,
        ]);

        if (! $this->shouldReply($session, $in['body'], $in['mentioned_bot'])) {
            return null;
        }

        $answer = $this->bot->answerQuestion($in['body'], $this->recentHistory($session));
        $reply = trim((string) $answer['reply']);
        if ($reply === '') {
            return null;
        }

        $sent = ['ok' => false, 'message' => 'Gerbang belum dikonfigurasi.'];
        $gateway = $this->gateways->make();
        if ($gateway !== null) {
            $sent = $gateway->sendGroupMessage($session->group_jid, $reply);
        }

        $botMsg = $session->messages()->create([
            'sender_type' => WaGroupMessage::SENDER_BOT,
            'sender_name' => 'Bot JUNSO',
            'body' => $reply,
            'meta' => [
                'engine' => $answer['engine'],
                'delivered' => $sent['ok'],
                'delivery_message' => $sent['message'],
                'suggest_admin' => $answer['suggest_admin'],
            ],
        ]);

        $session->last_message_preview = Str::limit($reply, 200);
        $session->last_message_at = now();
        $session->save();

        return $botMsg;
    }

    /** Balasan manual dari Admin yang dikirim ke grup. */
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

    private function shouldReply(WaGroupSession $session, string $body, bool $mentioned): bool
    {
        if (! $this->isEnabled() || ! $session->is_allowed || $session->mode !== WaGroupSession::MODE_BOT) {
            return false;
        }

        $mode = strtolower(trim((string) $this->settings->get('wa_group_reply_mode'))) ?: 'mention_or_question';
        if ($mode === 'all') {
            return true;
        }

        if ($mentioned || $this->mentionsTrigger($body)) {
            return true;
        }

        return $this->looksLikeQuestion($body);
    }

    private function mentionsTrigger(string $body): bool
    {
        $trigger = mb_strtolower(trim((string) $this->settings->get('wa_group_trigger_word')));
        if ($trigger === '') {
            return false;
        }

        return str_contains(mb_strtolower($body), $trigger);
    }

    private function looksLikeQuestion(string $body): bool
    {
        $lower = mb_strtolower(trim($body));
        if ($lower === '') {
            return false;
        }
        if (str_contains($lower, '?')) {
            return true;
        }

        foreach (self::QUESTION_WORDS as $w) {
            if (str_starts_with($lower, $w.' ') || str_contains($lower, ' '.$w.' ')) {
                return true;
            }
        }

        return false;
    }

    private function recentHistory(WaGroupSession $session): string
    {
        return $session->messages()
            ->latest('id')
            ->limit(6)
            ->get()
            ->reverse()
            ->map(fn (WaGroupMessage $m): string => strtoupper($m->sender_type).': '.mb_substr($m->body, 0, 240))
            ->implode("\n");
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
            'created_at' => $msg->created_at?->toIso8601String(),
        ];
    }
}
